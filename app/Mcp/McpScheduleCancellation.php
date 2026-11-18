<?php

declare(strict_types=1);

/** Durable cancellation outbox. The connector must consult dispatchAllowed before starting a scheduled job. */
final class McpScheduleCancellation
{
    /** @return array<string,mixed>|false */
    public static function byApproval(string $approvalId): array|false
    {
        $query = Database::connection()->prepare('SELECT * FROM mcp_schedule_cancellations WHERE approval_id = :id');
        $query->execute(['id' => $approvalId]);
        return $query->fetch();
    }

    public static function dispatchAllowed(string $scheduleType, string $connectionId, string $jobId, ?string $operationId = null): bool
    {
        if (!in_array($scheduleType, ['broadcast', 'model_update'], true)) {
            return false;
        }
        if ($scheduleType === 'broadcast') {
            $archived = Database::connection()->prepare("SELECT 1 FROM campaign_broadcasts WHERE status='archived_unknown' AND (connector_job_id=:job OR id=:id) LIMIT 1");
            $legacyId = preg_match('/^campaign-broadcast-([1-9][0-9]*)$/D', (string)$operationId, $match) === 1 ? (int)$match[1] : 0;
            $archived->execute(['job' => $jobId,'id' => $legacyId]);
            if ($archived->fetchColumn() !== false) {
                return false;
            }
        }
        if ($scheduleType === 'model_update' && class_exists(CampaignModelWorkflow::class)
            && !CampaignModelWorkflow::dispatchAllowed($connectionId, $jobId, $operationId)) {
            return false;
        }
        $query = Database::connection()->prepare('SELECT status FROM mcp_schedule_cancellations '
            . 'WHERE connection_id = :connection_id AND connector_job_id = :job_id LIMIT 1');
        $query->execute(['connection_id' => $connectionId, 'job_id' => $jobId]);
        $status = $query->fetchColumn();
        if ($status !== false && $status !== 'rejected') {
            return false;
        }
        if (class_exists(McpScheduleRescheduling::class, false) && McpScheduleRescheduling::hasBlockingIntent($connectionId, $jobId)) {
            return false;
        }
        if ($scheduleType === 'broadcast' && class_exists(McpScheduleEditTools::class, false)
            && McpScheduleEditTools::hasBlockingIntent($connectionId, $jobId)) {
            return false;
        }
        if ($scheduleType === 'broadcast' && class_exists(McpScheduleRouteTools::class, false)
            && McpScheduleRouteTools::hasBlockingIntent($connectionId, $jobId)) {
            return false;
        }
        if ($scheduleType === 'broadcast' && is_string($operationId) && $operationId !== '') {
            foreach (['mcp_poll_sends' => 'MCP_WRITE_POLLS_SEND_ENABLED',
                'mcp_broadcast_sends' => 'MCP_WRITE_BROADCAST_SEND_ENABLED'] as $table => $flag) {
                $query = Database::connection()->prepare('SELECT send.status, send.connection_id, send.connector_job_id, auth.revoked_at '
                    . 'FROM ' . $table . ' AS send INNER JOIN mcp_authorizations AS auth '
                    . 'ON auth.id = send.authorization_id WHERE send.operation_id = :operation_id LIMIT 1');
                $query->execute(['operation_id' => $operationId]);
                $send = $query->fetch();
                if (is_array($send) && (!Config::bool($flag, false)
                    || (string) $send['status'] !== 'queued' || $send['revoked_at'] !== null
                    || (string) $send['connection_id'] !== $connectionId
                    || (string) $send['connector_job_id'] !== $jobId)) {
                    return false;
                }
            }
        }
        return true;
    }

    public static function hasBlockingIntent(string $connectionId, string $jobId): bool
    {
        return !self::dispatchAllowed('broadcast', $connectionId, $jobId);
    }

    /** @return list<array<string,mixed>> */
    public static function pending(int $limit = 50): array
    {
        $query = Database::connection()->prepare("SELECT * FROM mcp_schedule_cancellations WHERE status IN ('pending','processing','connector_cancelled') ORDER BY created_at ASC LIMIT :limit");
        $query->bindValue(':limit', max(1, min(200, $limit)), PDO::PARAM_INT);
        $query->execute();
        return $query->fetchAll();
    }

    /**
     * @param Closure(string,string,string):?array $cancelConnector
     * @param Closure(string,string,string):?array $statusConnector
     * @return array{status:string,connector_status:?string}
     */
    public static function reconcile(string $approvalId, Closure $cancelConnector, Closure $statusConnector): array
    {
        $row = self::byApproval($approvalId);
        if (!is_array($row)) {
            throw new DomainException('Intenção de cancelamento não encontrada.');
        }
        if ($row['status'] === 'completed') {
            return ['status' => 'cancelled', 'connector_status' => 'cancelled'];
        }
        if ($row['status'] === 'rejected') {
            return ['status' => 'not_cancelled', 'connector_status' => (string) $row['connector_status']];
        }
        $claim = Database::connection()->prepare("UPDATE mcp_schedule_cancellations SET status = 'processing', attempts = attempts + 1, updated_at = CURRENT_TIMESTAMP "
            . "WHERE approval_id = :id AND (status = 'pending' OR status = 'connector_cancelled' OR (status = 'processing' AND updated_at < :stale))");
        $claim->execute(['id' => $approvalId, 'stale' => gmdate('Y-m-d H:i:s', time() - 30)]);
        if ($claim->rowCount() !== 1) {
            return ['status' => 'pending_confirmation', 'connector_status' => null];
        }

        try {
            $kind = (string) $row['schedule_type'] === 'model_update' ? 'model_update' : 'broadcast';
            $connectionId = (string) $row['connection_id'];
            $jobId = (string) $row['connector_job_id'];
            $current = $statusConnector($kind, $connectionId, $jobId);
            $state = is_array($current) ? (string) ($current['status'] ?? '') : '';
            if ($state === 'cancelled') {
                return self::finalize($row);
            }
            if (in_array($state, ['sending', 'completed', 'partially_sent', 'partially_completed', 'failed', 'unconfirmed'], true)) {
                self::setState($approvalId, 'rejected', $state, 'O processamento começou antes do cancelamento.');
                return ['status' => 'not_cancelled', 'connector_status' => $state];
            }
            // An unavailable status check is not evidence of cancellation. DELETE is idempotent;
            // a lost response can be resolved by a later GET, including after a worker restart.
            $result = $cancelConnector($kind, $connectionId, $jobId);
            $confirmed = $statusConnector($kind, $connectionId, $jobId);
            $confirmedState = is_array($confirmed) ? (string) ($confirmed['status'] ?? '') : '';
            if ($confirmedState === 'cancelled') {
                return self::finalize($row);
            }
            if (in_array($confirmedState, ['sending', 'completed', 'partially_sent', 'partially_completed', 'failed', 'unconfirmed'], true)) {
                self::setState($approvalId, 'rejected', $confirmedState, 'O conector recusou o cancelamento.');
                return ['status' => 'not_cancelled', 'connector_status' => $confirmedState];
            }
            self::setState(
                $approvalId,
                'pending',
                $confirmedState ?: null,
                is_array($result) && ($result['cancelled'] ?? false) === true ? 'Aguardando confirmação do estado do conector.' : 'Resposta do conector indisponível.'
            );
            return ['status' => 'pending_confirmation', 'connector_status' => $confirmedState ?: null];
        } catch (Throwable $error) {
            try {
                self::setState($approvalId, 'pending', null, 'Falha transitória na reconciliação.');
            } catch (Throwable) { /* worker reclaims processing lease */
            }
            error_log('MCP cancellation reconciliation pending: approval=' . hash('sha256', $approvalId) . ' ' . $error::class);
            return ['status' => 'pending_confirmation', 'connector_status' => null];
        }
    }

    /** @param array<string,mixed> $row @return array{status:string,connector_status:string} */
    private static function finalize(array $row): array
    {
        $pdo = Database::connection();
        $pdo->beginTransaction();
        try {
            $query = $pdo->prepare('SELECT status FROM mcp_schedule_cancellations WHERE approval_id = :id'
                . (Database::supportsForUpdate() ? ' FOR UPDATE' : ''));
            $query->execute(['id' => $row['approval_id']]);
            if ($query->fetchColumn() === 'completed') {
                $pdo->commit();
                return ['status' => 'cancelled', 'connector_status' => 'cancelled'];
            }
            $table = $row['schedule_type'] === 'model_update' ? 'campaign_community_model_updates' : 'campaign_broadcasts';
            $record = $pdo->prepare('SELECT status, connector_job_id, scheduled_for FROM ' . $table . ' WHERE id = :id AND campaign_id = :campaign_id'
                . (Database::supportsForUpdate() ? ' FOR UPDATE' : ''));
            $record->execute(['id' => $row['schedule_id'], 'campaign_id' => $row['campaign_id']]);
            $schedule = $record->fetch();
            if (is_array($schedule)) {
                if ((string) $schedule['status'] !== 'scheduled'
                    || !hash_equals((string) $schedule['connector_job_id'], (string) $row['connector_job_id'])
                    || !hash_equals((string) $schedule['scheduled_for'], (string) $row['expected_scheduled_for'])) {
                    throw new RuntimeException('Agendamento mudou enquanto o cancelamento era confirmado.');
                }
                $deleted = $row['schedule_type'] === 'model_update'
                    ? CampaignRepository::deleteScheduledCommunityTemplateUpdateForUser((int) $row['schedule_id'], (int) $row['campaign_id'], (int) $row['user_id'])
                    : CampaignRepository::deleteScheduledBroadcastForUser((int) $row['schedule_id'], (int) $row['campaign_id'], (int) $row['user_id']);
                if (!$deleted) {
                    throw new RuntimeException('Remoção local do agendamento não confirmada.');
                }
            }
            Audit::recordStrict('mcp_campaign_schedule_cancelled', (int) $row['user_id'], [
                'client_id' => (int) $row['client_id'], 'resource_type' => 'schedule', 'resource_id' => (int) $row['schedule_id'],
                'schedule_type' => $row['schedule_type'], 'mcp_tool' => 'grupizo_campaign_schedule_cancel',
                'mcp_grant_id' => (int) $row['authorization_id'], 'mcp_approval_hash' => hash('sha256', (string) $row['approval_id']),
            ]);
            $update = $pdo->prepare("UPDATE mcp_schedule_cancellations SET status = 'completed', connector_status = 'cancelled', last_error = NULL, updated_at = CURRENT_TIMESTAMP WHERE approval_id = :id");
            $update->execute(['id' => $row['approval_id']]);
            $pdo->commit();
            return ['status' => 'cancelled', 'connector_status' => 'cancelled'];
        } catch (Throwable $error) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $error;
        }
    }

    private static function setState(string $approvalId, string $status, ?string $connectorStatus, string $error): void
    {
        $update = Database::connection()->prepare('UPDATE mcp_schedule_cancellations SET status = :status, connector_status = :connector_status, '
            . 'last_error = :last_error, updated_at = CURRENT_TIMESTAMP WHERE approval_id = :id');
        $update->execute(['status' => $status, 'connector_status' => $connectorStatus, 'last_error' => $error, 'id' => $approvalId]);
    }
}
