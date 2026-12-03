<?php

declare(strict_types=1);

namespace App\Domain\Mcp;

use App\Domain\Campaigns\CampaignOperationalState;
use App\Domain\Campaigns\CampaignRepository;
use App\Domain\Campaigns\CampaignWhatsAppAccountRepository;
use App\Domain\Campaigns\PanelCommunityQueue;
use App\Domain\Security\AuditLogger;
use App\Domain\WhatsApp\WhatsAppConnector;
use App\Domain\Workers\WorkerRuntime;
use App\Support\LegacyDb;
use Closure;
use DomainException;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;
use LogicException;
use PDO;
use Throwable;

/** Durable per-destination adapter for the panel's secondary sender provisioning. */
final class McpCampaignNumberAdditionTools
{
    public function __construct(private McpTokenContext $context)
    {
    }

    /**
     * Authenticated panel adapter: same ledger, same worker, no transport in HTTP.
     * @return array<mixed>
     */
    public static function requestFromPanel(int $campaignId, int $accountId, int $userId): array
    {
        $pdo = LegacyDb::connection();
        LegacyDb::begin();
        try {
            $campaign = app(CampaignRepository::class)->forUser($campaignId, $userId);
            if (!is_array($campaign)) {
                throw new DomainException('Campanha não autorizada.');
            }
            app(CampaignOperationalState::class)->requireOperational($pdo, $campaignId);
            $lock = $pdo->prepare('SELECT id FROM campaigns WHERE id=:id' . (LegacyDb::supportsForUpdate() ? ' FOR UPDATE' : ''));
            $lock->execute(['id' => $campaignId]);
            $prior = $pdo->prepare('SELECT * FROM mcp_campaign_number_additions WHERE active_campaign_id=:campaign AND active_account_id=:account');
            $prior->execute(['campaign' => $campaignId,'account' => $accountId]);
            $row = $prior->fetch();
            if (is_array($row)) {
                if (($row['origin'] ?? 'mcp') !== 'panel' || (int)$row['user_id'] !== $userId) {
                    throw new DomainException('Há outra operação de inclusão em andamento. Aguarde a reconciliação.');
                }
                LegacyDb::commit();
                return self::result($row);
            }
            $existing = $pdo->prepare('SELECT provisioning_status FROM campaign_whatsapp_accounts WHERE campaign_id=:campaign AND whatsapp_account_id=:account');
            $existing->execute(['campaign' => $campaignId,'account' => $accountId]);
            $legacy = $existing->fetchColumn();
            // A legacy attempt may still have external effects. Import it as observe-only.
            $id = bin2hex(random_bytes(24));
            $snapshot = self::normalizeReservation(app(CampaignWhatsAppAccountRepository::class)->beginAddition($campaignId, $accountId, $userId));
            $progress = array_fill(0, count($snapshot['targets']), $legacy === false ? 'pending' : 'uncertain');
            $insert = $pdo->prepare('INSERT INTO mcp_campaign_number_additions (approval_id,authorization_id,user_id,client_id,campaign_id,whatsapp_account_id,active_campaign_id,active_account_id,snapshot_json,params_sha256,targets_json,progress_json,status,origin) VALUES (:id,NULL,:user,:client,:campaign,:account,:active_campaign,:active_account,:snapshot,:hash,:targets,:progress,:status,\'panel\')');
            $insert->execute(['id' => $id,'user' => $userId,'client' => (int)$campaign['client_id'],'campaign' => $campaignId,'account' => $accountId,'active_campaign' => $campaignId,'active_account' => $accountId,'snapshot' => json_encode($snapshot, JSON_THROW_ON_ERROR),'hash' => self::hash(self::parameters($campaignId, $accountId, $snapshot)),'targets' => json_encode($snapshot['targets'], JSON_THROW_ON_ERROR),'progress' => json_encode($progress, JSON_THROW_ON_ERROR),'status' => $legacy === false ? 'running' : 'uncertain']);
            app(AuditLogger::class)->recordStrict('campaign_number_add_requested', $userId, ['campaign_id' => $campaignId,'whatsapp_account_id' => $accountId,'operation_id' => $id,'legacy_reconciliation' => $legacy !== false]);
            LegacyDb::commit();
        } catch (Throwable $error) {
            if ($pdo->inTransaction()) {
                LegacyDb::rollBack();
            } throw $error;
        }
        app(WorkerRuntime::class)->signal(PanelCommunityQueue::NAME, $id);
        return self::result(self::byApproval($id));
    }

    /** @return array<mixed> */
    public static function panelStatus(int $campaignId, string $id, int $userId): array
    {
        if (!is_array(app(CampaignRepository::class)->forUser($campaignId, $userId))) {
            throw new DomainException('Campanha não autorizada.');
        }
        $row = self::byApproval($id);
        if (!is_array($row) || (int)$row['campaign_id'] !== $campaignId || (int)$row['user_id'] !== $userId || ($row['origin'] ?? 'mcp') !== 'panel') {
            throw new DomainException('Operação não autorizada.');
        }
        return self::result($row);
    }

    /** @return array<string,mixed> */
    public function prepare(int $clientId, int $campaignId, int $whatsappAccountId, string $idempotencyKey): array
    {
        $this->context->requireClient($clientId, McpScopes::ADD_CAMPAIGN_NUMBER);
        $snapshot = $this->snapshot($clientId, $campaignId, $whatsappAccountId);
        $params = self::parameters($campaignId, $whatsappAccountId, $snapshot);
        return [...app(McpApprovals::class)->prepare(
            $this->context,
            $clientId,
            McpScopes::ADD_CAMPAIGN_NUMBER,
            'grupizo_campaign_numbers_assign',
            $params,
            ['action_key' => 'campaign_number_add',
                'resource' => 'Campanha #' . $campaignId . ' · número #' . $whatsappAccountId,
                'current_state' => 'Número fora da campanha',
                'new_state' => 'Ingressar e promover em ' . count($snapshot['targets'])
                    . ' destino(s) no WhatsApp antes de ativar a distribuição'],
            $idempotencyKey
        ),
            'expected_state' => $snapshot];
    }

    /**
     * @param array<string,mixed> $expectedState
     * @return array<mixed>
     */
    public function assign(
        int $clientId,
        int $campaignId,
        int $whatsappAccountId,
        array $expectedState,
        string $approvalId
    ): array {
        $this->context->requireClient($clientId, McpScopes::ADD_CAMPAIGN_NUMBER);
        $expected = self::validateSnapshot($expectedState);
        $params = self::parameters($campaignId, $whatsappAccountId, $expected);
        $hash = self::hash($params);
        $prior = self::byApproval($approvalId);
        if (is_array($prior)) {
            self::assertSameRequest($prior, $this->context, $clientId, $campaignId, $whatsappAccountId, $hash);
            return self::result($prior);
        }
        $pdo = LegacyDb::connection();
        LegacyDb::begin();
        try {
            app(McpApprovals::class)->consume(
                $this->context,
                $approvalId,
                $clientId,
                McpScopes::ADD_CAMPAIGN_NUMBER,
                'grupizo_campaign_numbers_assign',
                $params
            );
            $campaignLock = $pdo->prepare('SELECT id FROM campaigns WHERE id=:id'
                . (LegacyDb::supportsForUpdate() ? ' FOR UPDATE' : ''));
            $campaignLock->execute(['id' => $campaignId]);
            if ($this->snapshot($clientId, $campaignId, $whatsappAccountId) !== $expected) {
                throw new DomainException('Destinos, conexão ou números mudaram após a aprovação. Prepare novamente.');
            }
            $insert = $pdo->prepare('INSERT INTO mcp_campaign_number_additions '
                . '(approval_id,authorization_id,user_id,client_id,campaign_id,whatsapp_account_id,'
                . 'active_campaign_id,active_account_id,snapshot_json,params_sha256,targets_json) '
                . 'VALUES (:approval_id,:authorization_id,:user_id,:client_id,:campaign_id,:whatsapp_account_id,'
                . ':active_campaign_id,:active_account_id,:snapshot_json,:params_sha256,:targets_json)');
            $insert->execute(['approval_id' => $approvalId, 'authorization_id' => $this->context->authorizationId(),
                'user_id' => $this->context->userId(), 'client_id' => $clientId, 'campaign_id' => $campaignId,
                'whatsapp_account_id' => $whatsappAccountId, 'active_campaign_id' => $campaignId,
                'active_account_id' => $whatsappAccountId,
                'snapshot_json' => json_encode($expected, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
                'params_sha256' => $hash,
                'targets_json' => json_encode($expected['targets'], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)]);
            app(AuditLogger::class)->recordStrict('mcp_campaign_number_add_requested', $this->context->userId(), [
                'client_id' => $clientId, 'resource_type' => 'campaign', 'resource_id' => $campaignId,
                'mcp_tool' => 'grupizo_campaign_numbers_assign', 'mcp_grant_id' => $this->context->authorizationId(),
                'mcp_approval_hash' => hash('sha256', $approvalId), 'whatsapp_account_id' => $whatsappAccountId,
                'target_count' => count($expected['targets'])]);
            LegacyDb::commit();
        } catch (Throwable $error) {
            if ($pdo->inTransaction()) {
                LegacyDb::rollBack();
            }
            throw $error;
        }
        app(WorkerRuntime::class)->signal('mcp-write', $approvalId);
        return self::result(self::byApproval($approvalId));
    }

    /**
     * DB-only; never calls the connector.
     * @return array<mixed>
     */
    public function status(int $clientId, string $approvalId): array
    {
        $this->context->requireClient($clientId, McpScopes::ADD_CAMPAIGN_NUMBER);
        $row = self::byApproval($approvalId);
        if (!is_array($row) || (int)$row['client_id'] !== $clientId
            || (int)$row['authorization_id'] !== $this->context->authorizationId()
            || (int)$row['user_id'] !== $this->context->userId()) {
            throw new DomainException('Associação não autorizada.');
        }
        return self::result($row);
    }

    /** @return list<string> */
    public static function pending(int $limit = 20): array
    {
        $query = LegacyDb::connection()->prepare("SELECT approval_id FROM mcp_campaign_number_additions "
            . "WHERE status IN ('queued','reserved','running','uncertain') "
            . 'ORDER BY updated_at ASC LIMIT :limit');
        $query->bindValue('limit', max(1, min($limit, 100)), PDO::PARAM_INT);
        $query->execute();
        return array_map('strval', $query->fetchAll(PDO::FETCH_COLUMN));
    }

    /**
     * Only the worker may initiate an external POST. Status/reconciliation is GET-only.
     * @return array<mixed>
     */
    public static function processOne(string $approvalId, ?Closure $provision = null, ?Closure $statusReader = null): array
    {
        if (PHP_SAPI !== 'cli') {
            throw new LogicException('Provisionamento externo exige worker MCP.');
        }
        $row = self::byApproval($approvalId);
        if (!is_array($row)) {
            throw new DomainException('Associação não encontrada.');
        }
        if (in_array($row['status'], ['completed','rejected'], true)) {
            return self::result($row);
        }
        $panel = ($row['origin'] ?? 'mcp') === 'panel';
        $context = $panel ? null : new McpTokenContext(
            (int)$row['user_id'],
            (int)$row['authorization_id'],
            new McpAuthorizationRepository(LegacyDb::connection())
        );
        $authorize = static function () use ($panel, $context, $row): void {
            if (!$panel) {
                $context->requireClient((int)$row['client_id'], McpScopes::ADD_CAMPAIGN_NUMBER);
                return;
            }
            if (!is_array(app(CampaignRepository::class)->forUser((int)$row['campaign_id'], (int)$row['user_id']))) {
                throw new DomainException('Acesso revogado.');
            }
        };
        $mayStart = true;
        try {
            $authorize();
        } catch (DomainException) {
            $mayStart = false;
        }
        $provision ??= static fn (string $actor, string $participant, string $phone, array $targets): ?array =>
            app(WhatsAppConnector::class)->provisionCampaignNumber($actor, $participant, $phone, $targets);
        $statusReader ??= static fn (
            string $actor,
            string $participant,
            string $phone,
            string $type,
            string $id
        ): ?array => app(WhatsAppConnector::class)->campaignParticipantStatus(
            $actor,
            $participant,
            $phone,
            $type,
            $id
        );
        if ($row['status'] === 'queued') {
            if (!$mayStart) {
                return self::result($row);
            }
            self::reserve($row);
            $row = self::byApproval($approvalId);
        }
        if (!is_array($row) || $row['status'] === 'rejected') {
            return self::result($row);
        }
        $snapshot = json_decode((string)$row['snapshot_json'], true, 32, JSON_THROW_ON_ERROR);
        $targets = json_decode((string)$row['targets_json'], true, 32, JSON_THROW_ON_ERROR);
        $progress = json_decode((string)$row['progress_json'], true, 32, JSON_THROW_ON_ERROR);
        foreach ($targets as $index => $target) {
            $state = $progress[$index] ?? 'pending';
            if ($state === 'confirmed') {
                continue;
            }
            if ($state === 'pending' && !$mayStart) {
                break;
            }
            $actor = (string)$snapshot['actor']['connection_id'];
            $participant = (string)$snapshot['account']['connection_id'];
            $phone = (string)$snapshot['account']['phone_number'];
            $remote = null;
            try {
                $remote = $statusReader($actor, $participant, $phone, (string)$target['type'], (string)$target['id']);
            } catch (Throwable $error) {
                Log::warning('MCP number status unavailable: ' . $error::class);
            }
            if (is_array($remote) && ($remote['confirmed'] ?? false) === true) {
                self::setTargetState($approvalId, $index, $state, 'confirmed');
                $row = self::byApproval($approvalId);
                $progress = json_decode((string)$row['progress_json'], true, 32, JSON_THROW_ON_ERROR);
                continue;
            }
            if ($state !== 'pending') {
                if ($state === 'started') {
                    self::setTargetState($approvalId, $index, 'started', 'uncertain');
                }
                break;
            }
            // Recheck grant/kill switch immediately before claiming a new external step.
            try {
                $authorize();
            } catch (DomainException) {
                break;
            }
            // Do not initiate POST if even the baseline GET is unavailable.
            if (!is_array($remote) || !self::setTargetState($approvalId, $index, 'pending', 'started')) {
                break;
            }
            try {
                $response = $provision($actor, $participant, $phone, [$target]);
            } catch (Throwable $error) {
                $response = null;
                Log::warning('MCP number provision uncertain: ' . $error::class);
            }
            if (is_array($response) && (int)($response['confirmed'] ?? 0) === 1
                && (int)($response['failed'] ?? 0) === 0) {
                self::setTargetState($approvalId, $index, 'started', 'confirmed');
                $row = self::byApproval($approvalId);
                $progress = json_decode((string)$row['progress_json'], true, 32, JSON_THROW_ON_ERROR);
                continue;
            }
            self::setTargetState($approvalId, $index, 'started', 'uncertain');
            break;
        }
        $row = self::byApproval($approvalId);
        if (is_array($row) && $row['status'] !== 'completed') {
            self::finalizeIfConfirmed($row);
        }
        return self::result(self::byApproval($approvalId));
    }

    /** @param array<string,mixed> $row */
    private static function reserve(array $row): void
    {
        $pdo = LegacyDb::connection();
        LegacyDb::begin();
        try {
            $lock = $pdo->prepare('SELECT status FROM mcp_campaign_number_additions WHERE approval_id=:id'
                . (LegacyDb::supportsForUpdate() ? ' FOR UPDATE' : ''));
            $lock->execute(['id' => $row['approval_id']]);
            if ($lock->fetchColumn() !== 'queued') {
                LegacyDb::commit();
                return;
            }
            $actual = app(CampaignWhatsAppAccountRepository::class)->beginAddition(
                (int)$row['campaign_id'],
                (int)$row['whatsapp_account_id'],
                (int)$row['user_id'],
                (string)$row['approval_id']
            );
            $snapshot = json_decode((string)$row['snapshot_json'], true, 32, JSON_THROW_ON_ERROR);
            $normal = self::normalizeReservation($actual);
            if ($normal !== $snapshot) {
                throw new DomainException('Destinos ou conexão mudaram após a aprovação.');
            }
            $progress = array_fill(0, count($snapshot['targets']), 'pending');
            $pdo->prepare("UPDATE mcp_campaign_number_additions SET status='running', progress_json=:progress, "
                . 'updated_at=CURRENT_TIMESTAMP WHERE approval_id=:id')
                ->execute(['progress' => json_encode($progress, JSON_THROW_ON_ERROR), 'id' => $row['approval_id']]);
            LegacyDb::commit();
        } catch (Throwable $error) {
            if ($pdo->inTransaction()) {
                LegacyDb::rollBack();
            }
            if ($error instanceof DomainException || $error instanceof LogicException) {
                $pdo->prepare("UPDATE mcp_campaign_number_additions SET status='rejected', "
                    . 'active_campaign_id=NULL,active_account_id=NULL,updated_at=CURRENT_TIMESTAMP '
                    . "WHERE approval_id=:id AND status='queued'")->execute(['id' => $row['approval_id']]);
                return;
            }
            throw $error;
        }
    }

    private static function setTargetState(string $approvalId, int $index, string $from, string $to): bool
    {
        $pdo = LegacyDb::connection();
        LegacyDb::begin();
        try {
            $lock = $pdo->prepare('SELECT progress_json FROM mcp_campaign_number_additions WHERE approval_id=:id'
                . (LegacyDb::supportsForUpdate() ? ' FOR UPDATE' : ''));
            $lock->execute(['id' => $approvalId]);
            $progress = json_decode((string)$lock->fetchColumn(), true, 32, JSON_THROW_ON_ERROR);
            if (!is_array($progress) || ($progress[$index] ?? null) !== $from) {
                LegacyDb::commit();
                return false;
            }
            $progress[$index] = $to;
            $status = $to === 'uncertain' ? 'uncertain' : 'running';
            $pdo->prepare('UPDATE mcp_campaign_number_additions SET progress_json=:progress,status=:status,'
                . 'updated_at=CURRENT_TIMESTAMP WHERE approval_id=:id')
                ->execute(['progress' => json_encode($progress, JSON_THROW_ON_ERROR), 'status' => $status,
                    'id' => $approvalId]);
            LegacyDb::commit();
            return true;
        } catch (Throwable $error) {
            if ($pdo->inTransaction()) {
                LegacyDb::rollBack();
            }
            throw $error;
        }
    }

    /** @param array<string,mixed> $row */
    private static function finalizeIfConfirmed(array $row): void
    {
        $pdo = LegacyDb::connection();
        LegacyDb::begin();
        try {
            $lock = $pdo->prepare('SELECT status,progress_json,targets_json FROM mcp_campaign_number_additions '
                . 'WHERE approval_id=:id' . (LegacyDb::supportsForUpdate() ? ' FOR UPDATE' : ''));
            $lock->execute(['id' => $row['approval_id']]);
            $current = $lock->fetch();
            if (!is_array($current) || in_array($current['status'], ['completed','rejected'], true)) {
                LegacyDb::commit();
                return;
            }
            $targets = json_decode((string)$current['targets_json'], true, 32, JSON_THROW_ON_ERROR);
            $progress = json_decode((string)$current['progress_json'], true, 32, JSON_THROW_ON_ERROR);
            if (count($targets) !== count($progress) || array_filter(
                $progress,
                static fn (string $state): bool => $state !== 'confirmed'
            ) !== []) {
                LegacyDb::commit();
                return;
            }
            if (app(CampaignWhatsAppAccountRepository::class)->currentProvisioningTargets(
                (int)$row['campaign_id'],
                (int)$row['user_id']
            ) !== $targets) {
                $pdo->prepare("UPDATE mcp_campaign_number_additions SET status='uncertain',updated_at=CURRENT_TIMESTAMP "
                    . 'WHERE approval_id=:id')->execute(['id' => $row['approval_id']]);
                LegacyDb::commit();
                return;
            }
            app(CampaignWhatsAppAccountRepository::class)->markProvisioned(
                (int)$row['campaign_id'],
                (int)$row['whatsapp_account_id'],
                (int)$row['user_id']
            );
            $pdo->prepare("UPDATE mcp_campaign_number_additions SET status='completed',active_campaign_id=NULL,"
                . 'active_account_id=NULL,updated_at=CURRENT_TIMESTAMP WHERE approval_id=:id')
                ->execute(['id' => $row['approval_id']]);
            app(AuditLogger::class)->recordStrict('mcp_campaign_number_add_completed', (int)$row['user_id'], [
                'client_id' => (int)$row['client_id'], 'resource_type' => 'campaign',
                'resource_id' => (int)$row['campaign_id'], 'mcp_tool' => 'grupizo_campaign_numbers_assign',
                'mcp_grant_id' => (int)$row['authorization_id'],
                'mcp_approval_hash' => hash('sha256', (string)$row['approval_id']),
                'whatsapp_account_id' => (int)$row['whatsapp_account_id']]);
            LegacyDb::commit();
        } catch (Throwable $error) {
            if ($pdo->inTransaction()) {
                LegacyDb::rollBack();
            }
            throw $error;
        }
    }

    /** @return array<string,mixed> */
    private function snapshot(int $clientId, int $campaignId, int $whatsappAccountId): array
    {
        $campaign = app(CampaignRepository::class)->forUser($campaignId, $this->context->userId());
        if (!is_array($campaign) || (int)$campaign['client_id'] !== $clientId) {
            throw new DomainException('Campanha não autorizada.');
        }
        return self::normalizeReservation(app(CampaignWhatsAppAccountRepository::class)->previewAddition(
            $campaignId,
            $whatsappAccountId,
            $this->context->userId()
        ));
    }

    /**
     * @param array<string,mixed> $reservation
     * @return array<mixed>
     */
    private static function normalizeReservation(array $reservation): array
    {
        return ['actor' => ['id' => (int)($reservation['actor']['id'] ?? 0),
                'connection_id' => rtrim((string)($reservation['actor']['connection_id'] ?? ''))],
            'account' => ['id' => (int)($reservation['account']['id'] ?? 0),
                'connection_id' => rtrim((string)($reservation['account']['connection_id'] ?? '')),
                'phone_number' => (string)($reservation['account']['phone_number'] ?? '')],
            'targets' => array_values($reservation['targets'] ?? [])];
    }

    /**
     * @param array<string,mixed> $snapshot
     * @return array<mixed>
     */
    private static function validateSnapshot(array $snapshot): array
    {
        if (!isset($snapshot['actor']['id'], $snapshot['account']['id'])
            || !is_array($snapshot['targets'] ?? null) || count($snapshot['targets']) > 500) {
            throw new InvalidArgumentException('Estado de associação inválido.');
        }
        return self::normalizeReservation($snapshot);
    }

    /**
     * @param array<string,mixed> $snapshot
     * @return array<mixed>
     */
    private static function parameters(int $campaignId, int $whatsappAccountId, array $snapshot): array
    {
        return ['campaign_id' => $campaignId, 'whatsapp_account_id' => $whatsappAccountId,
            'expected_state' => $snapshot];
    }

    /** @param array<string,mixed> $params */
    private static function hash(array $params): string
    {
        return hash('sha256', json_encode($params, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
    }

    /** @return array<string,mixed>|false */
    private static function byApproval(string $approvalId): array|false
    {
        if (preg_match('/^[a-f0-9]{48}$/D', $approvalId) !== 1) {
            return false;
        }
        $query = LegacyDb::connection()->prepare('SELECT * FROM mcp_campaign_number_additions WHERE approval_id=:id');
        $query->execute(['id' => $approvalId]);
        return $query->fetch();
    }

    /** @param array<string,mixed> $row */
    private static function assertSameRequest(
        array $row,
        McpTokenContext $context,
        int $clientId,
        int $campaignId,
        int $whatsappAccountId,
        string $hash
    ): void {
        if ((int)$row['authorization_id'] !== $context->authorizationId()
            || (int)$row['user_id'] !== $context->userId() || (int)$row['client_id'] !== $clientId
            || (int)$row['campaign_id'] !== $campaignId
            || (int)$row['whatsapp_account_id'] !== $whatsappAccountId
            || !hash_equals((string)$row['params_sha256'], $hash)) {
            throw new DomainException('Operação diferente da aprovação utilizada.');
        }
    }

    /**
     * @param array<string,mixed>|false $row
     * @return array<mixed>
     */
    private static function result(array|false $row): array
    {
        if (!is_array($row)) {
            throw new DomainException('Associação não encontrada.');
        }
        $progress = json_decode((string)$row['progress_json'], true, 32, JSON_THROW_ON_ERROR);
        return ['approval_id' => (string)$row['approval_id'], 'campaign_id' => (int)$row['campaign_id'],
            'whatsapp_account_id' => (int)$row['whatsapp_account_id'], 'status' => (string)$row['status'],
            'target_count' => count(json_decode((string)$row['targets_json'], true, 32, JSON_THROW_ON_ERROR)),
            'confirmed_count' => count(array_filter($progress, static fn (string $state): bool => $state === 'confirmed'))];
    }
}
