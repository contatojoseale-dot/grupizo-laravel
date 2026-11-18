<?php

declare(strict_types=1);

/**
 * Live progress of an operation that runs over several Communities, normalized for the progress modal:
 * broadcasts (text, image, audio and polls), model edits and Community configuration. Read-only: it never
 * starts, retries or changes an operation.
 */
final class OperationProgress
{
    private const TERMINAL_JOB = ['completed', 'partially_sent', 'unconfirmed', 'failed', 'cancelled'];

    /** @return array{type:string,total:int,processed:int,succeeded:int,failed:int,unconfirmed:int,terminal:bool,status:string} */
    public static function for(string $type, string $id, int $campaignId, int $userId): array
    {
        if (!is_array(CampaignRepository::forUser($campaignId, $userId))) {
            throw new DomainException('Campanha não autorizada.');
        }
        return match ($type) {
            'broadcast' => self::broadcast((int) $id, $campaignId),
            'model' => self::model($id, $campaignId, $userId),
            'configuration' => self::configuration($id, $campaignId),
            default => throw new InvalidArgumentException('Tipo de operação inválido.'),
        };
    }

    private static function broadcast(int $id, int $campaignId): array
    {
        $query = Database::connection()->prepare('SELECT b.status, b.target_count, b.retry_operation_id, w.connection_id FROM campaign_broadcasts b '
            . 'LEFT JOIN whatsapp_accounts w ON w.id = b.whatsapp_account_id WHERE b.id = :id AND b.campaign_id = :campaign');
        $query->execute(['id' => $id, 'campaign' => $campaignId]);
        $row = $query->fetch();
        if (!is_array($row)) {
            throw new DomainException('Disparo não encontrado.');
        }
        $total = (int) $row['target_count'];
        $live = null;
        if (is_string($row['connection_id'] ?? null) && trim($row['connection_id']) !== '') {
            // After a retry, the live operation is the resend of the failed Communities only.
            try {
                $live = WhatsAppConnector::broadcastOperationStatus(rtrim($row['connection_id']), $row['retry_operation_id'] ?: 'campaign-broadcast-' . $id);
            } catch (Throwable) {
                $live = null;
            }
        }
        if (is_array($live)) {
            $liveTotal = is_array($live['communityIds'] ?? null) ? count($live['communityIds']) : 0;
            $total = $row['retry_operation_id'] ? max(1, $liveTotal) : max($total, $liveTotal);
            return self::fromResults(
                'broadcast',
                $total,
                is_array($live['results'] ?? null) ? $live['results'] : [],
                (string) ($live['status'] ?? ''),
                in_array($live['status'] ?? '', self::TERMINAL_JOB, true)
            );
        }
        // Connector unreachable: the stored per-Community outcome written by its callback.
        $targets = Database::connection()->prepare('SELECT status FROM campaign_broadcast_targets WHERE broadcast_id = :id');
        $targets->execute(['id' => $id]);
        $results = array_map(static fn (string $status): array => ['status' => match ($status) {
            'sent', 'confirmed' => 'confirmed', 'failed' => 'failed', 'unconfirmed', 'unknown' => 'unconfirmed', default => 'pending',
        }], $targets->fetchAll(PDO::FETCH_COLUMN));
        $status = (string) $row['status'];
        return self::fromResults('broadcast', $total, $results, $status, in_array($status, self::TERMINAL_JOB, true));
    }

    private static function model(string $operationId, int $campaignId, int $userId): array
    {
        $query = Database::connection()->prepare('SELECT stage, new_job_id, snapshot_json, receipt_json FROM campaign_model_transitions '
            . 'WHERE operation_id = :id AND campaign_id = :campaign AND user_id = :user');
        $query->execute(['id' => $operationId, 'campaign' => $campaignId, 'user' => $userId]);
        $row = $query->fetch();
        if (!is_array($row)) {
            throw new DomainException('Operação não encontrada.');
        }
        $snapshot = json_decode((string) $row['snapshot_json'], true) ?: [];
        $total = is_array($snapshot['targets'] ?? null) ? count($snapshot['targets']) : 0;
        $live = null;
        if ($total > 0 && is_string($snapshot['connection_id'] ?? null)) {
            try {
                $live = WhatsAppConnector::communityModelOperationStatus($snapshot['connection_id'], $operationId);
            } catch (Throwable) {
                $live = null;
            }
        }
        if (is_array($live)) {
            return self::fromResults(
                'model',
                $total,
                is_array($live['results'] ?? null) ? $live['results'] : [],
                (string) ($live['status'] ?? ''),
                in_array($live['status'] ?? '', self::TERMINAL_JOB, true)
            );
        }
        $receipt = json_decode((string) ($row['receipt_json'] ?? ''), true) ?: [];
        $stageDone = $row['stage'] === 'completed';
        $results = is_array($receipt['results'] ?? null) ? $receipt['results'] : [];
        // A model edit without WhatsApp work (no Communities yet) completes locally.
        if ($stageDone && $results === []) {
            $results = array_fill(0, $total, ['status' => 'confirmed']);
        }
        return self::fromResults('model', $total, $results, (string) $row['stage'], $stageDone);
    }

    private static function configuration(string $operationId, int $campaignId): array
    {
        $result = CampaignCommunityConfigurationWorkflow::result($operationId);
        if ((int) $result['campaign_id'] !== $campaignId) {
            throw new DomainException('Operação não encontrada.');
        }
        $results = array_map(static fn (array $community): array => ['status' => match ($community['status']) {
            'completed' => 'confirmed', 'conflict' => 'failed', default => 'pending',
        }], $result['communities']);
        return self::fromResults(
            'configuration',
            count($results),
            $results,
            (string) $result['status'],
            in_array($result['status'], ['completed', 'rejected'], true)
        );
    }

    /** @param list<array<string,mixed>> $results */
    private static function fromResults(string $type, int $total, array $results, string $status, bool $terminal): array
    {
        $succeeded = $failed = $unconfirmed = 0;
        foreach ($results as $result) {
            match (is_array($result) ? ($result['status'] ?? '') : '') {
                'confirmed' => $succeeded++,
                'failed' => $failed++,
                'unconfirmed' => $unconfirmed++,
                default => null, // in_flight, retrying, pending: still running
            };
        }
        $processed = min($total, $succeeded + $failed + $unconfirmed);
        return ['type' => $type, 'total' => $total, 'processed' => $processed, 'succeeded' => $succeeded,
            'failed' => $failed, 'unconfirmed' => $unconfirmed, 'terminal' => $terminal || ($total > 0 && $processed >= $total),
            'status' => $status];
    }
}
