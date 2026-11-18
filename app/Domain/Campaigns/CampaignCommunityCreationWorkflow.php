<?php

declare(strict_types=1);

namespace App\Domain\Campaigns;

use App\Domain\Campaigns\Support\CampaignDb;
use App\Domain\Media\ManagedMedia;
use App\Domain\Security\AuditLogger;
use App\Domain\WhatsApp\WhatsAppConnector;
use Closure;
use DomainException;
use Illuminate\Support\Facades\Log;
use PDO;
use PDOException;
use RuntimeException;
use Throwable;

/** Durable coordinator for the panel's complete WhatsApp Community creation flow. */
final class CampaignCommunityCreationWorkflow
{
    public function __construct(
        private readonly CampaignCommunityCreationService $remote,
        private readonly Closure $invite,
        private readonly Closure $activate,
        private readonly Closure $provision,
        private readonly Closure $secondaryStatus,
        private readonly Closure $welcome,
        private readonly Closure $welcomeStatus
    ) {
    }

    public static function production(): self
    {
        return new self(
            CampaignCommunityCreationService::production(),
            static fn (string $connectionId, string $communityId): ?array =>
                app(WhatsAppConnector::class)->communityInvite($connectionId, $communityId),
            static function (array $row, int $userId): void {
                $campaignId = (int) $row['campaign_id'];
                $communityId = (string) $row['external_community_jid'];
                $invite = (string) $row['invite_url'];
                if ($row['operation_kind'] === 'additional') {
                    app(CampaignRepository::class)->activateReservedCommunity(
                        (int) $row['instance_id'],
                        $campaignId,
                        $userId,
                        $communityId,
                        $invite
                    );
                    return;
                }
                $campaign = app(CampaignRepository::class)->forUser($campaignId, $userId);
                if (!is_array($campaign)) {
                    throw new DomainException('Campanha não autorizada.');
                }
                if ($campaign['status'] === 'active' && $campaign['community_jid'] === $communityId) {
                    $query = CampaignDb::connection()->prepare('SELECT invite_url FROM campaign_community_instances '
                        . 'WHERE campaign_id = :campaign_id AND community_sequence = 1 AND community_jid = :jid');
                    $query->execute(['campaign_id' => $campaignId, 'jid' => $communityId]);
                    if ($query->fetchColumn() === $invite) {
                        return;
                    }
                }
                app(CampaignRepository::class)->activateCommunity($campaignId, $userId, $communityId, $invite);
            },
            static fn (array $row): array => app(CampaignWhatsAppAccountRepository::class)->provisionActiveSecondariesForTarget(
                (int) $row['campaign_id'],
                rtrim((string) $row['connection_id']),
                'community',
                (string) $row['external_community_jid'],
                (string) $row['invite_url']
            ),
            static fn (array $row): array => app(CampaignWhatsAppAccountRepository::class)->secondaryProvisioningStatusForTarget(
                (int) $row['campaign_id'],
                rtrim((string) $row['connection_id']),
                'community',
                (string) $row['external_community_jid']
            ),
            static function (array $row): void {
                CampaignWelcomeService::production()->synchronizeConnection(rtrim((string) $row['connection_id']));
            },
            static fn (array $row): bool => CampaignWelcomeService::production()
                ->isConnectionSynchronized(rtrim((string) $row['connection_id']))
        );
    }

    /**
     * @param array<string,mixed> $reserved
     * @param array<mixed> $payload
     */
    public function begin(int $campaignId, int $userId, string $kind, array $reserved, array $payload): int
    {
        if (!in_array($kind, ['initial', 'additional'], true)
            || !is_array(app(CampaignRepository::class)->forUser($campaignId, $userId))
            || !is_string($reserved['creation_key'] ?? null)
            || preg_match('/^[a-f0-9]{32}$/D', $reserved['creation_key']) !== 1
            || !is_string($reserved['connection_id'] ?? null)
            || preg_match('/^[A-Za-z0-9_-]{1,64}$/D', $reserved['connection_id']) !== 1) {
            throw new DomainException('Reserva de criação inválida ou não autorizada.');
        }
        $key = $reserved['creation_key'];
        $connectionId = $reserved['connection_id'];
        $instanceId = $kind === 'additional' ? (int) ($reserved['instance_id'] ?? 0) : null;
        if ($kind === 'additional' && $instanceId < 1) {
            throw new DomainException('Instância da Comunidade inválida.');
        }
        $payload['creationKey'] = $key;
        $encoded = json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
        $pdo = CampaignDb::connection();
        $pdo->beginTransaction();
        try {
            if ($kind === 'initial') {
                $check = $pdo->prepare('SELECT creation_key,creation_connection_id,status FROM campaigns WHERE id = :id');
                $check->execute(['id' => $campaignId]);
            } else {
                $check = $pdo->prepare('SELECT creation_key,reservation_connection_id AS creation_connection_id,status '
                    . 'FROM campaign_community_instances WHERE id = :id AND campaign_id = :campaign_id');
                $check->execute(['id' => $instanceId, 'campaign_id' => $campaignId]);
            }
            $source = $check->fetch();
            if (!is_array($source) || !hash_equals(rtrim((string) ($source['creation_key'] ?? '')), $key)
                || !hash_equals(rtrim((string) ($source['creation_connection_id'] ?? '')), $connectionId)) {
                throw new DomainException('Reserva não corresponde à conexão e identidade persistidas.');
            }
            $priorPayload = $pdo->prepare('SELECT payload_json FROM campaign_community_creation_operations WHERE creation_key = :key');
            $priorPayload->execute(['key' => $key]);
            $savedPayload = $priorPayload->fetchColumn();
            if (is_string($savedPayload) && hash_equals($savedPayload, $encoded)) {
                $prior = self::matchingPrior($pdo, $key, $campaignId, $instanceId, $kind, $connectionId, $encoded);
                $pdo->commit();
                return $prior;
            }
            // Resolve only a NEW intent. Historical exact replays must retain
            // their identity even if media is no longer available locally.
            if (($payload['picturePath'] ?? null) !== null && $payload['picturePath'] !== '') {
                $picture = is_string($payload['picturePath'])
                    ? app(ManagedMedia::class)->resolveStoredPath($payload['picturePath'], 'campaign-community-uploads') : null;
                if ($picture === null) {
                    throw new DomainException('A imagem do modelo não está disponível no armazenamento privado. Envie a imagem novamente antes de criar a comunidade.');
                }
                $payload['picturePath'] = $picture;
                $encoded = json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
            }
            $prior = self::matchingPrior($pdo, $key, $campaignId, $instanceId, $kind, $connectionId, $encoded);
            if ($prior !== null) {
                $pdo->commit();
                return $prior;
            }
            if (($source['status'] ?? null) !== 'creating') {
                throw new DomainException('Somente uma reserva em criação pode iniciar nova operação externa.');
            }
            $insert = $pdo->prepare('INSERT INTO campaign_community_creation_operations '
                . '(campaign_id,instance_id,operation_kind,creation_key,connection_id,payload_json) '
                . 'VALUES (:campaign_id,:instance_id,:kind,:key,:connection_id,:payload)');
            $insert->execute(['campaign_id' => $campaignId, 'instance_id' => $instanceId, 'kind' => $kind,
                'key' => $key, 'connection_id' => $connectionId, 'payload' => $encoded]);
            $id = (int) CampaignDb::lastInsertId($pdo);
            $pdo->commit();
            return $id;
        } catch (Throwable $error) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            if ($error instanceof PDOException && in_array((string) $error->getCode(), ['23505', '23000'], true)) {
                $prior = self::matchingPrior($pdo, $key, $campaignId, $instanceId, $kind, $connectionId, $encoded);
                if ($prior !== null) {
                    return $prior;
                }
            }
            throw $error;
        }
    }

    private static function matchingPrior(
        PDO $pdo,
        string $key,
        int $campaignId,
        ?int $instanceId,
        string $kind,
        string $connectionId,
        string $encoded
    ): ?int {
        $select = $pdo->prepare('SELECT id,campaign_id,instance_id,operation_kind,connection_id,payload_json '
            . 'FROM campaign_community_creation_operations WHERE creation_key = :key');
        $select->execute(['key' => $key]);
        $prior = $select->fetch();
        if (!is_array($prior)) {
            return null;
        }
        if ((int) $prior['campaign_id'] !== $campaignId || (int) ($prior['instance_id'] ?? 0) !== (int) $instanceId
            || $prior['operation_kind'] !== $kind || rtrim((string) $prior['connection_id']) !== $connectionId
            || !hash_equals(hash('sha256', (string) $prior['payload_json']), hash('sha256', $encoded))) {
            throw new DomainException('A criação pendente possui parâmetros diferentes.');
        }
        return (int) $prior['id'];
    }

    /** @return array{status:string,operation_id:int,community_id:?string} */
    public function execute(int $operationId, int $campaignId, int $userId): array
    {
        $welcomeClaimed = false;
        for ($attempt = 0; $attempt < 12; $attempt++) {
            $row = self::row($operationId, $campaignId, $userId);
            $stage = (string) $row['progress'];
            if (in_array($stage, ['completed', 'retired_uncertain'], true)) {
                return self::result($row);
            }
            if ($stage === 'reserved') {
                if (!self::transition($row, 'reserved', 'external_in_flight')) {
                    continue;
                }
                $payload = json_decode((string) $row['payload_json'], true, 32, JSON_THROW_ON_ERROR);
                try {
                    $created = $this->remote->createAndConfirm(rtrim((string) $row['connection_id']), $payload);
                    if (($created['status'] ?? null) === 'created' && self::validJid($created['communityId'] ?? null)) {
                        self::transition($row, 'external_in_flight', 'external_confirmed', $created['communityId']);
                    }
                } catch (Throwable $error) {
                    Log::warning('Criação remota pendente de reconciliação: ' . $error::class);
                }
                continue;
            }
            if ($stage === 'external_in_flight') {
                try {
                    $created = $this->remote->inspectCreation(rtrim((string) $row['connection_id']), rtrim((string) $row['creation_key']));
                } catch (Throwable $error) {
                    Log::warning('Consulta da criação remota indisponível: ' . $error::class);
                    return self::result($row);
                }
                if (($created['status'] ?? null) !== 'created' || !self::validJid($created['communityId'] ?? null)) {
                    return self::result($row);
                }
                self::transition($row, 'external_in_flight', 'external_confirmed', $created['communityId']);
                continue;
            }
            if ($stage === 'external_confirmed') {
                $invite = ($this->invite)(rtrim((string) $row['connection_id']), (string) $row['external_community_jid']);
                $url = is_array($invite) ? ($invite['inviteUrl'] ?? null) : null;
                if (!is_string($url) || preg_match('#^https://chat\.whatsapp\.com/[A-Za-z0-9_-]{8,64}$#D', $url) !== 1) {
                    return self::result($row);
                }
                self::transition($row, 'external_confirmed', 'linking', null, $url);
                continue;
            }
            if ($stage === 'linking') {
                ($this->activate)($row, $userId);
                self::transition($row, 'linking', 'linked');
                continue;
            }
            if (in_array($stage, ['linked', 'provisioning_in_flight', 'provisioning_uncertain'], true)) {
                $status = ($this->secondaryStatus)($row);
                if (self::allConfirmed($status)) {
                    self::transition($row, $stage, 'provisioned');
                    continue;
                }
                if ($stage !== 'linked') {
                    return self::result($row);
                }
                if (!self::transition($row, 'linked', 'provisioning_in_flight')) {
                    continue;
                }
                try {
                    $result = ($this->provision)($row);
                    self::transition($row, 'provisioning_in_flight', self::allConfirmed($result)
                        ? 'provisioned' : 'provisioning_uncertain');
                } catch (Throwable $error) {
                    Log::warning('Provisionamento da criação pendente: ' . $error::class);
                    self::transition($row, 'provisioning_in_flight', 'provisioning_uncertain');
                    return self::result($row);
                }
                continue;
            }
            if ($stage === 'provisioned') {
                $welcomeClaimed = self::transition($row, 'provisioned', 'welcome_in_flight');
                continue;
            }
            if ($stage === 'welcome_in_flight') {
                try {
                    if (($this->welcomeStatus)($row) === true) {
                        self::complete($row, $userId);
                        continue;
                    }
                } catch (Throwable $error) {
                    Log::warning('Consulta de boas-vindas indisponível: ' . $error::class);
                }
                if (!$welcomeClaimed) {
                    return self::result($row);
                }
                $welcomeClaimed = false;
                try {
                    ($this->welcome)($row);
                    self::complete($row, $userId);
                } catch (Throwable $error) {
                    Log::warning('Boas-vindas da criação pendentes: ' . $error::class);
                    return self::result($row);
                }
                continue;
            }
            throw new RuntimeException('Estado de criação de Comunidade desconhecido.');
        }
        return $this->status($operationId, $campaignId, $userId);
    }

    /**
     * DB-only status.
     * @return array<mixed>
     */
    public function status(int $operationId, int $campaignId, int $userId): array
    {
        return self::result(self::row($operationId, $campaignId, $userId));
    }

    /**
     * Inspect only an already-started remote creation; never initiate another external step.
     * @return array<mixed>
     */
    public function reconcileExternalOnly(int $operationId, int $campaignId, int $userId): array
    {
        $row = self::row($operationId, $campaignId, $userId);
        if ($row['progress'] !== 'external_in_flight') {
            return self::result($row);
        }
        try {
            $created = $this->remote->inspectCreation(
                rtrim((string) $row['connection_id']),
                rtrim((string) $row['creation_key'])
            );
            if (($created['status'] ?? null) === 'created' && self::validJid($created['communityId'] ?? null)) {
                self::transition($row, 'external_in_flight', 'external_confirmed', $created['communityId']);
            }
        } catch (Throwable $error) {
            Log::warning('Consulta da criação remota indisponível: ' . $error::class);
        }
        return $this->status($operationId, $campaignId, $userId);
    }

    /**
     * Read-only listing for an explicit recovery action; opening the campaign never resumes WhatsApp work.
     * @return array<mixed>
     */
    public static function pendingForCampaign(int $campaignId, int $userId): array
    {
        if (!is_array(app(CampaignRepository::class)->forUser($campaignId, $userId))) {
            return [];
        }
        $query = CampaignDb::connection()->prepare('SELECT id,operation_kind,progress,external_community_jid '
            . "FROM campaign_community_creation_operations WHERE campaign_id = :campaign_id AND progress NOT IN ('completed','retired_uncertain') "
            . 'ORDER BY id ASC');
        $query->execute(['campaign_id' => $campaignId]);
        return $query->fetchAll();
    }

    /** @return array<string,mixed> */
    private static function row(int $operationId, int $campaignId, int $userId): array
    {
        if (!is_array(app(CampaignRepository::class)->forUser($campaignId, $userId))) {
            throw new DomainException('Campanha não autorizada.');
        }
        $query = CampaignDb::connection()->prepare('SELECT * FROM campaign_community_creation_operations '
            . 'WHERE id = :id AND campaign_id = :campaign_id');
        $query->execute(['id' => $operationId, 'campaign_id' => $campaignId]);
        $row = $query->fetch();
        if (!is_array($row)) {
            throw new DomainException('Criação de Comunidade não encontrada.');
        }
        return $row;
    }

    /** @param array<string,mixed> $row */
    private static function transition(array $row, string $from, string $to, ?string $jid = null, ?string $invite = null): bool
    {
        $sql = 'UPDATE campaign_community_creation_operations SET progress = :to, updated_at = CURRENT_TIMESTAMP'
            . ($jid !== null ? ', external_community_jid = :jid' : '')
            . ($invite !== null ? ', invite_url = :invite' : '')
            . ' WHERE id = :id AND campaign_id = :campaign_id AND creation_key = :key AND progress = :from';
        $params = ['to' => $to, 'id' => $row['id'], 'campaign_id' => $row['campaign_id'],
            'key' => $row['creation_key'], 'from' => $from];
        if ($jid !== null) {
            $params['jid'] = $jid;
        }
        if ($invite !== null) {
            $params['invite'] = $invite;
        }
        $query = CampaignDb::connection()->prepare($sql);
        $query->execute($params);
        return $query->rowCount() === 1;
    }

    /** @param array<string,mixed> $row */
    private static function complete(array $row, int $userId): void
    {
        $pdo = CampaignDb::connection();
        $pdo->beginTransaction();
        try {
            $query = $pdo->prepare("UPDATE campaign_community_creation_operations SET progress = 'completed', "
                . "updated_at = CURRENT_TIMESTAMP WHERE id = :id AND progress = 'welcome_in_flight'");
            $query->execute(['id' => $row['id']]);
            if ($query->rowCount() === 1) {
                app(AuditLogger::class)->recordStrict($row['operation_kind'] === 'initial'
                    ? 'campaign_community_created' : 'campaign_additional_community_created', $userId, [
                    'campaign_id' => (int) $row['campaign_id'], 'resource_type' => 'community',
                    'resource_id' => $row['instance_id'] === null ? (int) $row['campaign_id'] : (int) $row['instance_id'],
                ]);
            }
            $pdo->commit();
        } catch (Throwable $error) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $error;
        }
    }

    private static function validJid(mixed $jid): bool
    {
        return is_string($jid) && preg_match('/^[0-9-]{8,96}@g\.us$/D', $jid) === 1;
    }

    /** @param array<string,mixed> $status */
    private static function allConfirmed(array $status): bool
    {
        return (int) ($status['target_count'] ?? -1) >= 0
            && (int) ($status['confirmed'] ?? -1) === (int) $status['target_count']
            && (int) ($status['failed'] ?? $status['unknown'] ?? 0) === 0;
    }

    /**
     * @param array<string,mixed> $row
     * @return array<mixed>
     */
    private static function result(array $row): array
    {
        if ($row['progress'] === 'retired_uncertain') {
            return ['status' => 'administratively_closed',
                'operation_id' => (int)$row['id'], 'community_id' => $row['external_community_jid'],
                'original_result' => 'uncertain', 'automatic_retry_allowed' => false, 'external_actions' => 0];
        }
        return ['status' => $row['progress'] === 'completed' ? 'completed' : 'pending_confirmation',
            'operation_id' => (int) $row['id'],
            'community_id' => is_string($row['external_community_jid'] ?? null)
                ? $row['external_community_jid'] : null];
    }

    /**
     * Operator-only disposition explicitly authorized by the owner. Never an MCP approval tool.
     * @return array<mixed>
     */
    public static function retireUncertain(
        int $operationId,
        int $campaignId,
        int $userId,
        string $expectedKey,
        string $expectedPayloadHash,
        string $decisionReference
    ): array {
        if (PHP_SAPI !== 'cli' || preg_match('/^[a-f0-9]{32}$/D', $expectedKey) !== 1
            || preg_match('/^[a-f0-9]{64}$/D', $expectedPayloadHash) !== 1
            || preg_match('/^[A-Za-z0-9._:-]{8,120}$/D', $decisionReference) !== 1) {
            throw new DomainException('Encerramento administrativo exige decisão identificada do proprietário.');
        }
        $pdo = CampaignDb::connection();
        $pdo->beginTransaction();
        try {
            $campaign = app(CampaignOperationalState::class)->requireOperational($pdo, $campaignId);
            $owner = $pdo->prepare('SELECT user_id FROM clients WHERE id=?');
            $owner->execute([$campaign['client_id']]);
            if ((int)$owner->fetchColumn() !== $userId) {
                throw new DomainException('Somente o proprietário pode aceitar o resultado incerto.');
            }
            $q = $pdo->prepare('SELECT * FROM campaign_community_creation_operations WHERE id=? AND campaign_id=?'
                .(CampaignDb::supportsForUpdate() ? ' FOR UPDATE' : ''));
            $q->execute([$operationId,$campaignId]);
            $row = $q->fetch();
            if (!is_array($row) || !hash_equals(rtrim($row['creation_key']), $expectedKey)
                || !hash_equals(hash('sha256', $row['payload_json']), $expectedPayloadHash)) {
                throw new DomainException('Identidade ou parâmetros da operação divergentes.');
            }
            if ($row['progress'] === 'retired_uncertain') {
                $pdo->commit();
                return self::result($row);
            }
            if ($row['progress'] !== 'external_in_flight' || $row['external_community_jid'] !== null
                || $row['operation_kind'] !== 'additional') {
                throw new DomainException('Operação não admite este encerramento conservador.');
            }
            $instance = $pdo->prepare('SELECT status,community_jid FROM campaign_community_instances WHERE id=? AND campaign_id=?'
                .(CampaignDb::supportsForUpdate() ? ' FOR UPDATE' : ''));
            $instance->execute([$row['instance_id'],$campaignId]);
            $source = $instance->fetch();
            if (!is_array($source) || $source['status'] !== 'creating' || $source['community_jid'] !== null) {
                throw new DomainException('A reserva mudou ou já possui identidade externa.');
            }
            if (!self::transition($row, 'external_in_flight', 'retired_uncertain')) {
                throw new DomainException('Operação alterada simultaneamente.');
            }
            app(CampaignRepository::class)->markReservedCommunityFailed((int)$row['instance_id'], $campaignId, $userId);
            $pdo->prepare("UPDATE mcp_community_provision_requests SET status='rejected',active_campaign_id=NULL,updated_at=CURRENT_TIMESTAMP WHERE workflow_operation_id=? AND campaign_id=? AND user_id=? AND status IN ('queued','running','pending_confirmation')")
                ->execute([$operationId,$campaignId,$userId]);
            app(AuditLogger::class)->recordStrict('campaign_community_creation_retired_uncertain', $userId, [
                'resource_type' => 'campaign','resource_id' => $campaignId,'operation_id' => $operationId,
                'decision_reference' => $decisionReference,'original_progress' => 'external_in_flight',
                'original_result' => 'uncertain','payload_sha256' => $expectedPayloadHash,
                'policy' => 'owner_acceptance_preserve_uncertainty_no_retry','external_actions' => 0]);
            $pdo->commit();
            $row['progress'] = 'retired_uncertain';
            return self::result($row);
        } catch (Throwable $error) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }throw $error;
        }
    }
}
