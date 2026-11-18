<?php

declare(strict_types=1);

namespace App\Domain\Campaigns;

use App\Domain\Campaigns\Support\CampaignDb;
use App\Domain\Media\ManagedMedia;
use App\Domain\Security\AuditLogger;
use Closure;
use DomainException;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;

/** Durable panel workflow for importing an existing WhatsApp Community. */
final class CampaignCommunityImportWorkflow
{
    public function __construct(
        private readonly CampaignCommunityImportService $remote,
        private readonly Closure $activate,
        private readonly Closure $provision,
        private readonly Closure $secondaryStatus,
        private readonly Closure $welcome,
        private readonly ?Closure $welcomeStatus = null
    ) {
    }

    public static function production(): self
    {
        return new self(
            CampaignCommunityImportService::production(),
            static function (array $reserved, int $campaignId, int $userId, string $invite): void {
                app(CampaignRepository::class)->activateReservedCommunity(
                    (int) $reserved['instance_id'],
                    $campaignId,
                    $userId,
                    (string) $reserved['community_id'],
                    $invite
                );
            },
            static fn (array $reserved, int $campaignId, string $invite): array =>
                app(CampaignWhatsAppAccountRepository::class)->provisionActiveSecondariesForTarget(
                    $campaignId,
                    (string) $reserved['connection_id'],
                    'community',
                    (string) $reserved['community_id'],
                    $invite
                ),
            static fn (array $reserved, int $campaignId): array =>
                app(CampaignWhatsAppAccountRepository::class)->secondaryProvisioningStatusForTarget(
                    $campaignId,
                    (string) $reserved['connection_id'],
                    'community',
                    (string) $reserved['community_id']
                ),
            static function (array $reserved): void {
                CampaignWelcomeService::production()->synchronizeConnection((string) $reserved['connection_id']);
            },
            static fn (array $reserved): bool => CampaignWelcomeService::production()
                ->isConnectionSynchronized((string) $reserved['connection_id'])
        );
    }

    /**
     * @param array<string,mixed> $reserved
     * @return array<mixed>
     */
    public function execute(array $reserved, int $campaignId, int $userId): array
    {
        $welcomeClaimed = false;
        $reconcileOnly = false;
        for ($attempt = 0; $attempt < 9; $attempt++) {
            $row = self::row($reserved, $campaignId, $userId);
            $stage = (string) $row['import_progress'];
            if ($stage === 'completed') {
                return self::result($row);
            }
            if ($stage === 'reserved') {
                if (($reserved['community_image_path'] ?? null) !== null && $reserved['community_image_path'] !== '') {
                    $picture = is_string($reserved['community_image_path'])
                        ? app(ManagedMedia::class)->resolveStoredPath($reserved['community_image_path'], 'campaign-community-uploads') : null;
                    if ($picture === null) {
                        throw new DomainException('A imagem do modelo não está disponível no armazenamento privado. Envie a imagem novamente antes de importar a comunidade.');
                    }
                    $reserved['community_image_path'] = $picture;
                }
                if (!self::transition($row, 'reserved', 'remote_in_flight')) {
                    continue;
                }
                try {
                    $confirmed = $this->remote->confirmRemoteSteps($reserved);
                    self::transition($row, 'remote_in_flight', 'external_confirmed', $confirmed['inviteUrl']);
                } catch (Throwable $error) {
                    Log::warning('Importação remota pendente de reconciliação: ' . $error::class);
                    return ['status' => 'pending_confirmation', 'instance_id' => (int) $row['id']];
                }
                continue;
            }
            if ($stage === 'remote_in_flight') {
                try {
                    $confirmed = $this->remote->inspectRemoteSteps($reserved);
                } catch (Throwable $error) {
                    Log::warning('Consulta da importação remota indisponível: ' . $error::class);
                    return ['status' => 'pending_confirmation', 'instance_id' => (int) $row['id']];
                }
                if ($confirmed['status'] === 'not_started') {
                    if ($reconcileOnly) {
                        return ['status' => 'pending_confirmation', 'instance_id' => (int) $row['id']];
                    }
                    $reconcileOnly = true; // re-send at most once per call
                    self::transition($row, 'remote_in_flight', 'reserved');
                    continue;
                }
                if ($confirmed['status'] !== 'confirmed') {
                    return ['status' => 'pending_confirmation', 'instance_id' => (int) $row['id']];
                }
                self::transition($row, 'remote_in_flight', 'external_confirmed', $confirmed['inviteUrl']);
                continue;
            }
            if ($stage === 'external_confirmed') {
                self::transition($row, 'external_confirmed', 'linking');
                continue;
            }
            if ($stage === 'linking') {
                $invite = (string) ($row['invite_url'] ?? '');
                if (preg_match('#^https://chat\.whatsapp\.com/[A-Za-z0-9_-]{8,64}$#D', $invite) !== 1) {
                    throw new RuntimeException('Convite da importação não foi persistido.');
                }
                ($this->activate)($reserved, $campaignId, $userId, $invite);
                self::transition($row, 'linking', 'linked');
                continue;
            }
            if (in_array($stage, ['linked', 'provisioning_in_flight', 'provisioning_uncertain'], true)) {
                $status = ($this->secondaryStatus)($reserved, $campaignId);
                if (self::allConfirmed($status)) {
                    self::transition($row, $stage, 'provisioned');
                    continue;
                }
                if ($stage !== 'linked') {
                    return ['status' => 'pending_confirmation', 'instance_id' => (int) $row['id']];
                }
                if (!self::transition($row, 'linked', 'provisioning_in_flight')) {
                    continue;
                }
                try {
                    $result = ($this->provision)($reserved, $campaignId, (string) $row['invite_url']);
                    self::transition($row, 'provisioning_in_flight', self::allConfirmed($result)
                        ? 'provisioned' : 'provisioning_uncertain');
                } catch (Throwable $error) {
                    Log::warning('Provisionamento secundário pendente de reconciliação: ' . $error::class);
                    self::transition($row, 'provisioning_in_flight', 'provisioning_uncertain');
                    return ['status' => 'pending_confirmation', 'instance_id' => (int) $row['id']];
                }
                continue;
            }
            if ($stage === 'provisioned') {
                $welcomeClaimed = self::transition($row, 'provisioned', 'welcome_in_flight');
                continue;
            }
            if ($stage === 'welcome_in_flight') {
                if ($this->welcomeStatus !== null) {
                    try {
                        if (($this->welcomeStatus)($reserved) === true) {
                            self::complete($row, $userId);
                            continue;
                        }
                    } catch (Throwable $error) {
                        Log::warning('Consulta de boas-vindas indisponível: ' . $error::class);
                    }
                }
                if (!$welcomeClaimed) {
                    return ['status' => 'pending_confirmation', 'instance_id' => (int) $row['id']];
                }
                $welcomeClaimed = false;
                try {
                    ($this->welcome)($reserved);
                    self::complete($row, $userId);
                } catch (Throwable $error) {
                    Log::warning('Sincronização de boas-vindas pendente: ' . $error::class);
                    return ['status' => 'pending_confirmation', 'instance_id' => (int) $row['id']];
                }
                continue;
            }
            throw new RuntimeException('Estado de importação desconhecido.');
        }
        return $this->status($reserved, $campaignId, $userId);
    }

    /**
     * DB-only status; no connector mutation or read is initiated.
     * @param array<mixed> $reserved
     * @return array<mixed>
     */
    public function status(array $reserved, int $campaignId, int $userId): array
    {
        return self::result(self::row($reserved, $campaignId, $userId));
    }

    /**
     * Inspect only an already-started remote import; never initiate another external step.
     * @param array<mixed> $reserved
     * @return array<mixed>
     */
    public function reconcileExternalOnly(array $reserved, int $campaignId, int $userId): array
    {
        $row = self::row($reserved, $campaignId, $userId);
        if ($row['import_progress'] !== 'remote_in_flight') {
            return self::result($row);
        }
        try {
            $confirmed = $this->remote->inspectRemoteSteps($reserved);
            if (($confirmed['status'] ?? null) === 'confirmed') {
                self::transition($row, 'remote_in_flight', 'external_confirmed', $confirmed['inviteUrl']);
            }
        } catch (Throwable $error) {
            Log::warning('Consulta da importação remota indisponível: ' . $error::class);
        }
        return $this->status($reserved, $campaignId, $userId);
    }

    /**
     * Imports left unfinished (rate limit, lost response) that the owner can resume.
     * @return array<mixed>
     */
    public static function pendingForCampaign(int $campaignId, int $userId): array
    {
        if (!is_array(app(CampaignRepository::class)->forUser($campaignId, $userId))) {
            return [];
        }
        $query = CampaignDb::connection()->prepare('SELECT id,community_jid,community_sequence,import_progress '
            . "FROM campaign_community_instances WHERE campaign_id = :campaign_id AND import_progress IS NOT NULL "
            . "AND import_progress NOT IN ('completed','') AND status IN ('creating','active') "
            . 'AND reservation_connection_id IS NOT NULL AND community_jid IS NOT NULL ORDER BY community_sequence ASC');
        $query->execute(['campaign_id' => $campaignId]);
        return $query->fetchAll();
    }

    /**
     * @param array<string,mixed> $reserved
     * @return array<mixed>
     */
    private static function row(array $reserved, int $campaignId, int $userId): array
    {
        $campaign = app(CampaignRepository::class)->forUser($campaignId, $userId);
        if (!is_array($campaign)) {
            throw new DomainException('Campanha não autorizada.');
        }
        $query = CampaignDb::connection()->prepare('SELECT id,campaign_id,community_sequence,community_jid,creation_key,reservation_connection_id,'
            . 'import_progress,import_progress_updated_at,invite_url,status FROM campaign_community_instances '
            . 'WHERE id = :id AND campaign_id = :campaign_id');
        $query->execute(['id' => $reserved['instance_id'], 'campaign_id' => $campaignId]);
        $row = $query->fetch();
        if (!is_array($row) || !hash_equals((string) ($row['creation_key'] ?? ''), (string) ($reserved['creation_key'] ?? ''))
            || !hash_equals((string) ($row['community_jid'] ?? ''), (string) ($reserved['community_id'] ?? ''))
            || !hash_equals(
                rtrim((string) ($row['reservation_connection_id'] ?? '')),
                (string) ($reserved['connection_id'] ?? '')
            ) || !is_string($row['import_progress'] ?? null)) {
            throw new DomainException('Reserva de importação não corresponde à campanha.');
        }
        return $row;
    }

    /** @param array<string,mixed> $row */
    private static function transition(array $row, string $from, string $to, ?string $invite = null): bool
    {
        $query = CampaignDb::connection()->prepare('UPDATE campaign_community_instances SET import_progress = :to,'
            . 'import_progress_updated_at = CURRENT_TIMESTAMP' . ($invite !== null ? ', invite_url = :invite' : '')
            . ' WHERE id = :id AND campaign_id = :campaign_id AND creation_key = :key AND import_progress = :from');
        $params = ['to' => $to, 'id' => $row['id'], 'campaign_id' => $row['campaign_id'],
            'key' => $row['creation_key'], 'from' => $from];
        if ($invite !== null) {
            $params['invite'] = $invite;
        }
        $query->execute($params);
        return $query->rowCount() === 1;
    }

    /** @param array<string,mixed> $row */
    private static function complete(array $row, int $userId): void
    {
        $pdo = CampaignDb::connection();
        $pdo->beginTransaction();
        try {
            $query = $pdo->prepare('UPDATE campaign_community_instances SET import_progress = :completed,'
                . 'import_progress_updated_at = CURRENT_TIMESTAMP WHERE id = :id AND campaign_id = :campaign_id '
                . 'AND creation_key = :key AND import_progress = :pending');
            $query->execute(['completed' => 'completed', 'id' => $row['id'],
                'campaign_id' => $row['campaign_id'], 'key' => $row['creation_key'],
                'pending' => 'welcome_in_flight']);
            if ($query->rowCount() === 1) {
                app(AuditLogger::class)->recordStrict('campaign_existing_community_added', $userId, [
                    'campaign_id' => (int) $row['campaign_id'],
                    'resource_type' => 'community', 'resource_id' => (int) $row['id'],
                    'community_sequence' => (int) ($row['community_sequence'] ?? 0),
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
        return ['status' => (string) $row['import_progress'] === 'completed' ? 'completed' : 'pending_confirmation',
            'instance_id' => (int) $row['id']];
    }
}
