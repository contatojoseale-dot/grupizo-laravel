<?php

declare(strict_types=1);

final class AuditRetentionRepository
{
    /** @return array<string,int> */
    public static function pruneExpired(int $batchSize = 2000): array
    {
        $batchSize = max(100, min(10000, $batchSize));
        $result = ['admin_audit_log' => 0, 'security_audit_log' => 0];
        $notHeld = Database::isPostgreSql() ? 'FALSE' : '0';
        foreach (array_keys($result) as $table) {
            do {
                $statement = Database::connection()->prepare(
                    'DELETE FROM ' . $table . ' WHERE id IN (SELECT id FROM ' . $table
                    . ' WHERE expires_at IS NOT NULL AND expires_at <= :now AND legal_hold = ' . $notHeld . ' ORDER BY expires_at ASC LIMIT ' . $batchSize . ')'
                );
                $statement->execute(['now' => gmdate('Y-m-d H:i:s')]);
                $deleted = $statement->rowCount();
                $result[$table] += $deleted;
            } while ($deleted === $batchSize);
        }
        try {
            $runtime = AutomationRepository::purgeExpiredRuntimeData(AuditCatalog::configuredRetentionDays('AUTOMATION_LOG_RETENTION', 30));
            foreach ($runtime as $key => $amount) {
                $result['automation_' . $key] = (int) $amount;
            }
        } catch (PDOException $exception) {
            if (!Database::isSqlite()) {
                throw $exception;
            }
        }
        foreach ([
            ['admin_technical_logs', 'occurred_at', 'ERROR_LOG_RETENTION', 60, 'technical_logs'],
            ['admin_infrastructure_metrics', 'captured_at', 'ANALYTICS_RAW_RETENTION', 90, 'analytics_raw'],
        ] as [$table, $column, $key, $fallback, $resultKey]) {
            try {
                $statement = Database::connection()->prepare('DELETE FROM ' . $table . ' WHERE ' . $column . ' < :cutoff');
                $statement->execute(['cutoff' => gmdate('Y-m-d H:i:s', time() - AuditCatalog::configuredRetentionDays($key, $fallback) * 86400)]);
                $result[$resultKey] = $statement->rowCount();
            } catch (PDOException $exception) {
                if (!Database::isSqlite()) {
                    throw $exception;
                }
            }
        }
        return $result;
    }
}
