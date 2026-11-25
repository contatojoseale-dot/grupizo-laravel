<?php

declare(strict_types=1);

namespace App\Domain\Mcp;

use App\Domain\Campaigns\CampaignRepository;
use App\Domain\Campaigns\CampaignScheduleDate;
use App\Domain\Security\AuditLogger;
use App\Domain\WhatsApp\WhatsAppConnector;
use App\Domain\Workers\WorkerRuntime;
use App\Support\LegacyConfig;
use App\Support\LegacyDb;
use Closure;
use DateTimeImmutable;
use DateTimeZone;
use DomainException;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;
use PDO;
use Throwable;

/** Durable conditional change of the existing timer; no transport inside SQL transactions. */
final class McpScheduleRescheduling
{
    /** @return array<mixed>|false */
    public function byApproval(string $id): array|false
    {
        $query = LegacyDb::connection()->prepare('SELECT * FROM mcp_schedule_reschedulings WHERE approval_id = ?');
        $query->execute([$id]);
        return $query->fetch();
    }

    public function hasBlockingIntent(string $connectionId, string $jobId): bool
    {
        $query = LegacyDb::connection()->prepare("SELECT 1 FROM mcp_schedule_reschedulings WHERE connection_id = ? "
            . "AND connector_job_id = ? AND status IN ('pending','dispatching','uncertain','connector_confirmed') LIMIT 1");
        $query->execute([$connectionId, $jobId]);
        return $query->fetchColumn() !== false;
    }

    /** @return array<mixed> */
    public function pending(int $limit = 20): array
    {
        return LegacyDb::connection()->query("SELECT approval_id FROM mcp_schedule_reschedulings "
            . "WHERE status IN ('pending','dispatching','uncertain','connector_confirmed') ORDER BY updated_at, approval_id LIMIT "
            . max(1, min(100, $limit)))->fetchAll(PDO::FETCH_COLUMN);
    }

    /** @return array<mixed> */
    public function enqueue(
        McpTokenContext $context,
        int $clientId,
        int $campaignId,
        int $scheduleId,
        string $scheduleType,
        string $expectedScheduledFor,
        string $scheduledAtLocal,
        string $timezone,
        string $approvalId
    ): array {
        $context->requireClient($clientId, McpScopes::RESCHEDULE_SCHEDULES);
        if ($timezone !== 'America/Sao_Paulo') {
            throw new InvalidArgumentException('Fuso não suportado.');
        }
        $date = app(CampaignScheduleDate::class)->parseBroadcastSchedule($scheduledAtLocal);
        $parameters = compact('campaignId', 'scheduleId', 'scheduleType', 'expectedScheduledFor', 'scheduledAtLocal', 'timezone');
        $hash = hash('sha256', json_encode($parameters, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
        if (is_array($row = $this->byApproval($approvalId))) {
            if ((int) $row['authorization_id'] !== $context->authorizationId() || (int) $row['user_id'] !== $context->userId()
                || (int) $row['client_id'] !== $clientId || !hash_equals((string) $row['params_sha256'], $hash)) {
                throw new DomainException('Reagendamento divergente da operação aprovada.');
            }
            return $this->result($row);
        }
        $table = $this->table($scheduleType);
        $pdo = LegacyDb::connection();
        LegacyDb::begin();
        try {
            app(McpApprovals::class)->consume(
                $context,
                $approvalId,
                $clientId,
                McpScopes::RESCHEDULE_SCHEDULES,
                'grupizo_campaign_schedule_reschedule',
                $parameters
            );
            $lock = $pdo->prepare('SELECT id FROM ' . $table . ' WHERE id=? AND campaign_id=?' . (LegacyDb::supportsForUpdate() ? ' FOR UPDATE' : ''));
            $lock->execute([$scheduleId, $campaignId]);
            if ($lock->fetchColumn() === false) {
                throw new DomainException('Agendamento não encontrado.');
            }
            $schedule = $this->owned($context, $clientId, $campaignId, $scheduleId, $scheduleType);
            if (!hash_equals((string) $schedule['scheduled_for'], $expectedScheduledFor)
                || !app(McpScheduleCancellation::class)->dispatchAllowed(
                    $scheduleType === 'model_update' ? 'model_update' : 'broadcast',
                    (string) $schedule['connection_id'],
                    (string) $schedule['connector_job_id']
                )) {
                throw new DomainException('Agendamento alterado ou operação pendente. Consulte novamente.');
            }
            $pdo->prepare('INSERT INTO mcp_schedule_reschedulings '
                . '(approval_id,authorization_id,user_id,client_id,campaign_id,schedule_id,schedule_type,connection_id,connector_job_id,'
                . 'operation_id,params_sha256,expected_scheduled_for,new_scheduled_for) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?)')->execute([
                    $approvalId, $context->authorizationId(), $context->userId(), $clientId, $campaignId, $scheduleId, $scheduleType,
                    $schedule['connection_id'], $schedule['connector_job_id'], 'mcp-reschedule-' . $approvalId, $hash,
                    $expectedScheduledFor, app(CampaignScheduleDate::class)->campaignScheduleStorageDate($date),
                ]);
            $this->audit('mcp_campaign_schedule_reschedule_requested', $this->byApproval($approvalId));
            LegacyDb::commit();
        } catch (Throwable $error) {
            if ($pdo->inTransaction()) {
                LegacyDb::rollBack();
            } throw $error;
        }
        app(WorkerRuntime::class)->signal('mcp-write', $approvalId);
        return $this->result($this->byApproval($approvalId));
    }

    /** @return array<mixed> */
    public function processOne(string $approvalId, ?Closure $patch = null, ?Closure $get = null): array
    {
        $row = $this->byApproval($approvalId);
        if (!is_array($row)) {
            throw new DomainException('Reagendamento não encontrado.');
        }
        $get ??= fn (array $r): ?array => $r['schedule_type'] === 'model_update'
            ? app(WhatsAppConnector::class)->communityModelUpdateStatus($r['connection_id'], $r['connector_job_id'])
            : app(WhatsAppConnector::class)->broadcastStatus($r['connection_id'], $r['connector_job_id']);
        $patch ??= fn (array $r): ?array => $r['schedule_type'] === 'model_update'
            ? app(WhatsAppConnector::class)->rescheduleCommunityModelUpdate(
                $r['connection_id'],
                $r['connector_job_id'],
                $this->utc($r['new_scheduled_for']),
                $this->utc($r['expected_scheduled_for']),
                $r['operation_id']
            )
            : app(WhatsAppConnector::class)->rescheduleCommunityBroadcast(
                $r['connection_id'],
                $r['connector_job_id'],
                $this->utc($r['new_scheduled_for']),
                $this->utc($r['expected_scheduled_for']),
                $r['operation_id']
            );
        if ($row['status'] === 'pending') {
            $pdo = LegacyDb::connection();
            LegacyDb::begin();
            try {
                $resource = $pdo->prepare('SELECT id FROM ' . $this->table($row['schedule_type']) . ' WHERE id=? AND campaign_id=?'
                    . (LegacyDb::supportsForUpdate() ? ' FOR UPDATE' : ''));
                $resource->execute([$row['schedule_id'], $row['campaign_id']]);
                $claim = $pdo->prepare("UPDATE mcp_schedule_reschedulings SET status='dispatching',updated_at=CURRENT_TIMESTAMP WHERE approval_id=? AND status='pending'");
                $claim->execute([$approvalId]);
                $claimed = $claim->rowCount() === 1;
                if ($claimed) {
                    try {
                        $context = new McpTokenContext((int) $row['user_id'], (int) $row['authorization_id'], new McpAuthorizationRepository($pdo), [McpScopes::RESCHEDULE_SCHEDULES]);
                        $context->requireClient((int) $row['client_id'], McpScopes::RESCHEDULE_SCHEDULES);
                        if (!LegacyConfig::bool('MCP_WRITE_APPROVALS_ENABLED', false)) {
                            throw new DomainException('Operações desativadas.');
                        }
                        if (strtotime($this->utc($row['new_scheduled_for'])) <= time() + 60) {
                            throw new DomainException('Horário aprovado expirou antes do transporte.');
                        }
                        $schedule = $this->owned($context, (int) $row['client_id'], (int) $row['campaign_id'], (int) $row['schedule_id'], $row['schedule_type']);
                        if ($schedule['scheduled_for'] !== $row['expected_scheduled_for'] || $schedule['connector_job_id'] !== $row['connector_job_id']
                            || $schedule['connection_id'] !== $row['connection_id']) {
                            throw new DomainException('Agendamento alterado.');
                        }
                        $cancel = $pdo->prepare("SELECT 1 FROM mcp_schedule_cancellations WHERE connection_id=? AND connector_job_id=? AND status <> 'rejected' LIMIT 1");
                        $cancel->execute([$row['connection_id'], $row['connector_job_id']]);
                        if ($cancel->fetchColumn() !== false
                            || McpScheduleEditTools::hasBlockingIntent($row['connection_id'], $row['connector_job_id'])
                            || McpScheduleRouteTools::hasBlockingIntent($row['connection_id'], $row['connector_job_id'])) {
                            throw new DomainException('Outra operação assumiu este job.');
                        }
                    } catch (DomainException $error) {
                        $pdo->prepare("UPDATE mcp_schedule_reschedulings SET status='rejected',updated_at=CURRENT_TIMESTAMP WHERE approval_id=?")->execute([$approvalId]);
                        $claimed = false;
                    }
                }
                LegacyDb::commit();
            } catch (Throwable $error) {
                if ($pdo->inTransaction()) {
                    LegacyDb::rollBack();
                } throw $error;
            }
            if ($claimed) {
                $remote = null;
                try {
                    $remote = $patch($row);
                } catch (Throwable $error) {
                    Log::warning('MCP reschedule uncertain: ' . $error::class);
                }
                // A failed write here leaves dispatching. A new process only GETs the receipt.
                if ($this->confirmed($row, $remote)) {
                    LegacyDb::connection()->prepare("UPDATE mcp_schedule_reschedulings SET status='connector_confirmed',updated_at=CURRENT_TIMESTAMP WHERE approval_id=? AND status='dispatching'")->execute([$approvalId]);
                } else {
                    LegacyDb::connection()->prepare("UPDATE mcp_schedule_reschedulings SET status='uncertain',updated_at=CURRENT_TIMESTAMP WHERE approval_id=? AND status='dispatching'")->execute([$approvalId]);
                }
            }
        }
        return $this->reconcile($approvalId, $get);
    }

    /**
     * Internal GET-only recovery is available after revocation or flag shutdown.
     * @return array<mixed>
     */
    public function reconcile(string $approvalId, ?Closure $get = null): array
    {
        $row = $this->byApproval($approvalId);
        if (!is_array($row)) {
            throw new DomainException('Reagendamento não encontrado.');
        }
        if (in_array($row['status'], ['pending','completed','rejected'], true)) {
            return $this->result($row);
        }
        if ($row['status'] !== 'connector_confirmed') {
            $get ??= fn (array $r): ?array => $r['schedule_type'] === 'model_update'
                ? app(WhatsAppConnector::class)->communityModelUpdateStatus($r['connection_id'], $r['connector_job_id'])
                : app(WhatsAppConnector::class)->broadcastStatus($r['connection_id'], $r['connector_job_id']);
            try {
                $remote = $get($row);
            } catch (Throwable) {
                $remote = null;
            }
            if (!$this->confirmed($row, $remote)) {
                return $this->result($row);
            }
        }
        $pdo = LegacyDb::connection();
        LegacyDb::begin();
        try {
            $lock = $pdo->prepare('SELECT status FROM mcp_schedule_reschedulings WHERE approval_id=?' . (LegacyDb::supportsForUpdate() ? ' FOR UPDATE' : ''));
            $lock->execute([$approvalId]);
            if ($lock->fetchColumn() === 'completed') {
                LegacyDb::commit();
                $row['status'] = 'completed';
                return $this->result($row);
            }
            $resource = $pdo->prepare('SELECT connector_job_id,scheduled_for FROM ' . $this->table($row['schedule_type']) . ' WHERE id=? AND campaign_id=?'
                . (LegacyDb::supportsForUpdate() ? ' FOR UPDATE' : ''));
            $resource->execute([$row['schedule_id'], $row['campaign_id']]);
            $current = $resource->fetch();
            if (!is_array($current) || $current['connector_job_id'] !== $row['connector_job_id']
                || !in_array($current['scheduled_for'], [$row['expected_scheduled_for'], $row['new_scheduled_for']], true)) {
                throw new DomainException('Efeito confirmado, mas agendamento local divergiu. Reconciliação necessária.');
            }
            $pdo->prepare('UPDATE ' . $this->table($row['schedule_type']) . ' SET scheduled_for=?,updated_at=CURRENT_TIMESTAMP WHERE id=? AND campaign_id=?')
                ->execute([$row['new_scheduled_for'], $row['schedule_id'], $row['campaign_id']]);
            $this->audit('mcp_campaign_schedule_rescheduled', $row);
            $pdo->prepare("UPDATE mcp_schedule_reschedulings SET status='completed',updated_at=CURRENT_TIMESTAMP WHERE approval_id=?")->execute([$approvalId]);
            LegacyDb::commit();
            $row['status'] = 'completed';
            return $this->result($row);
        } catch (Throwable $error) {
            if ($pdo->inTransaction()) {
                LegacyDb::rollBack();
            } throw $error;
        }
    }

    /**
     * @param null|array<mixed> $remote
     * @param array<mixed> $row
     */
    private function confirmed(array $row, ?array $remote): bool
    {
        return is_array($remote) && ($remote['lastRescheduleOperationId'] ?? '') === $row['operation_id']
            && strtotime((string) ($remote['scheduledAt'] ?? '')) === strtotime($this->utc($row['new_scheduled_for']));
    }

    /** @return array<mixed> */
    private function owned(McpTokenContext $context, int $client, int $campaign, int $id, string $type): array
    {
        $owner = app(CampaignRepository::class)->forUser($campaign, $context->userId());
        $row = $type === 'model_update' ? app(CampaignRepository::class)->scheduledCommunityTemplateUpdateForUser($id, $campaign, $context->userId())
            : app(CampaignRepository::class)->scheduledBroadcastForUser($id, $campaign, $context->userId());
        if (!is_array($owner) || (int) $owner['client_id'] !== $client || !is_array($row)
            || ($type !== 'model_update' && $row['schedule_type'] !== $type)
            || preg_match('/^[0-9a-f-]{36}$/iD', (string) ($row['connector_job_id'] ?? '')) !== 1
            || (string) ($row['connection_id'] ?? '') === '') {
            throw new DomainException('Agendamento não disponível.');
        }
        return $row;
    }

    private function table(string $type): string
    {
        if (!in_array($type, ['broadcast','poll','model_update'], true)) {
            throw new InvalidArgumentException('Tipo inválido.');
        }
        return $type === 'model_update' ? 'campaign_community_model_updates' : 'campaign_broadcasts';
    }

    private function utc(string $stored): string
    {
        return (new DateTimeImmutable($stored, new DateTimeZone('America/Sao_Paulo')))->setTimezone(new DateTimeZone('UTC'))->format(DATE_ATOM);
    }

    /** @param array<mixed> $row */
    private function audit(string $event, array $row): void
    {
        app(AuditLogger::class)->recordStrict($event, (int) $row['user_id'], ['client_id' => (int) $row['client_id'], 'resource_type' => 'schedule',
            'resource_id' => (int) $row['schedule_id'], 'schedule_type' => $row['schedule_type'], 'mcp_tool' => 'grupizo_campaign_schedule_reschedule',
            'mcp_grant_id' => (int) $row['authorization_id'], 'mcp_approval_hash' => hash('sha256', $row['approval_id'])]);
    }

    /**
     * @param array<mixed> $row
     * @return array<mixed>
     */
    private function result(array $row): array
    {
        return ['client_id' => (int) $row['client_id'], 'campaign_id' => (int) $row['campaign_id'], 'schedule_id' => (int) $row['schedule_id'],
            'schedule_type' => $row['schedule_type'], 'scheduled_for' => $row['new_scheduled_for'], 'timezone' => 'America/Sao_Paulo',
            'approval_id' => $row['approval_id'], 'status' => match ($row['status']) {
                'completed' => 'scheduled', 'rejected' => 'not_rescheduled', default => 'pending_confirmation'
            }];
    }
}
