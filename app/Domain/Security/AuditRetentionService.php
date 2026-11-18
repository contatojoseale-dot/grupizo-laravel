<?php

declare(strict_types=1);

namespace App\Domain\Security;

use Illuminate\Support\Facades\DB;

final class AuditRetentionService
{
    /**
     * @return array{security_audit_log: int, automation_executions: int}
     */
    public function pruneExpired(int $batchSize = 2000): array
    {
        $clampedBatch = max(100, min(10000, $batchSize));
        $now = gmdate('Y-m-d H:i:s');
        $deletedAudit = 0;

        do {
            $ids = DB::table('security_audit_log')
                ->whereNotNull('expires_at')
                ->where('expires_at', '<=', $now)
                ->where('legal_hold', false)
                ->orderBy('expires_at')
                ->limit($clampedBatch)
                ->pluck('id')
                ->all();

            if ($ids === []) {
                break;
            }

            $deleted = DB::table('security_audit_log')->whereIn('id', $ids)->delete();
            $deletedAudit += $deleted;
        } while ($deleted === $clampedBatch);

        $automationCutoff = gmdate('Y-m-d H:i:s', time() - AuditCatalog::retentionDays('automations') * 86400);
        $deletedExecutions = DB::table('automation_executions')
            ->whereNotNull('finished_at')
            ->where('finished_at', '<', $automationCutoff)
            ->delete();

        DB::table('automation_events')
            ->where('created_at', '<', $automationCutoff)
            ->delete();

        return [
            'security_audit_log' => $deletedAudit,
            'automation_executions' => $deletedExecutions,
        ];
    }

    /**
     * @return list<array{
     *     id: int,
     *     event_name: string,
     *     event_category: string,
     *     label: string,
     *     status: string,
     *     created_at: string
     * }>
     */
    public function recentEvents(int $limit = 20, ?int $organizationId = null): array
    {
        $query = DB::table('security_audit_log')
            ->orderByDesc('id')
            ->limit(max(1, min(200, $limit)));

        if ($organizationId !== null) {
            $query->where('organization_id', $organizationId);
        }

        $rows = $query->get(['id', 'event_name', 'event_category', 'context_json', 'created_at']);
        $events = [];

        foreach ($rows as $row) {
            $eventName = (string) $row->event_name;
            $decoded = is_string($row->context_json) && $row->context_json !== ''
                ? json_decode($row->context_json, true)
                : [];
            /** @var array<string, mixed> $metadata */
            $metadata = is_array($decoded) ? $decoded : [];

            $events[] = [
                'id' => (int) $row->id,
                'event_name' => $eventName,
                'event_category' => (string) $row->event_category,
                'label' => AuditCatalog::label($eventName),
                'status' => AuditCatalog::statusFor($eventName, $metadata),
                'created_at' => (string) $row->created_at,
            ];
        }

        return $events;
    }
}
