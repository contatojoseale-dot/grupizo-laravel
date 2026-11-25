<?php

declare(strict_types=1);

namespace App\Domain\Workers;

use App\Domain\Workers\Contracts\WorkerAuditRecorderInterface;
use Illuminate\Database\DatabaseManager;
use PDO;

/**
 * External outbound workers: one-time pairing codes, bearer authentication,
 * machine metrics, tunnel capabilities, presence, and direct fallback policy.
 */
final class ExternalWorkerRepository
{
    public const PAIRING_TTL_SECONDS = 900;
    public const ONLINE_SECONDS = 60;

    /**
     * Metric keys a worker may report, with accepted [min, max] bounds.
     *
     * @var array<string, array{0: int, 1: int}>
     */
    private const METRICS = [
        'cpu_percent' => [0, 100],
        'cpu_count' => [0, 4096],
        'load1' => [0, 100_000],
        'mem_total' => [0, PHP_INT_MAX],
        'mem_used' => [0, PHP_INT_MAX],
        'disk_total' => [0, PHP_INT_MAX],
        'disk_used' => [0, PHP_INT_MAX],
        'net_rx_bps' => [0, PHP_INT_MAX],
        'net_tx_bps' => [0, PHP_INT_MAX],
        'jobs_last_minute' => [0, 1_000_000],
        'tunnel_streams' => [0, 1_000_000],
        'uptime' => [0, PHP_INT_MAX],
    ];

    public function __construct(
        private readonly DatabaseManager $db,
        private readonly WorkerAuditRecorderInterface $audit = new SecurityAuditWorkerRecorder(),
    ) {
    }

    /**
     * Creates a worker slot and returns its one-time pairing code (shown once, stored SHA-256 hashed).
     *
     * @return array{id: int, code: string, expires_at: string}
     */
    public function createPairing(string $name, int $userId): array
    {
        $sanitized = trim(preg_replace('/[\p{C}]+/u', ' ', $name) ?? '');
        if ($sanitized === '') {
            $sanitized = 'Worker ' . gmdate('d/m H:i');
        }
        $sanitized = mb_substr($sanitized, 0, 80);

        $code = self::randomCode();
        $expires = gmdate('Y-m-d H:i:s', time() + self::PAIRING_TTL_SECONDS);

        $id = (int) $this->db->connection()->table('worker_nodes')->insertGetId([
            'name' => $sanitized,
            'pairing_hash' => hash('sha256', $code),
            'pairing_expires_at' => $expires,
            'created_by' => $userId,
        ]);

        $this->audit->record('external_worker_pairing_created', $userId, [
            'resource_type' => 'worker',
            'resource_id' => $id,
        ]);

        return ['id' => $id, 'code' => $code, 'expires_at' => $expires];
    }

    /**
     * Exchanges a valid, unexpired pairing code for a long-lived bearer token. Single use.
     */
    public function pair(string $code, string $version): ?string
    {
        if (preg_match('/^[A-Za-z0-9_-]{20,64}$/D', $code) !== 1) {
            return null;
        }

        $token = self::randomCode(48);
        $now = gmdate('Y-m-d H:i:s');
        $statement = $this->pdo()->prepare(
            'UPDATE worker_nodes SET token_hash = :token, pairing_hash = NULL, pairing_expires_at = NULL, '
            . 'paired_at = :now, last_seen_at = :now_seen, version = :version '
            . 'WHERE pairing_hash = :hash AND pairing_expires_at > :now_check AND revoked_at IS NULL'
        );
        $statement->execute([
            'token' => hash('sha256', $token),
            'now' => $now,
            'now_seen' => $now,
            'now_check' => $now,
            'version' => self::sanitizeVersion($version),
            'hash' => hash('sha256', $code),
        ]);

        return $statement->rowCount() === 1 ? $token : null;
    }

    /**
     * Returns the active worker for a Bearer token and refreshes its presence timestamp.
     *
     * @return array<string, mixed>|null
     */
    public function authenticate(?string $authorization, string $version = ''): ?array
    {
        if (!is_string($authorization) || preg_match('/^Bearer ([A-Za-z0-9_-]{40,96})$/D', trim($authorization), $match) !== 1) {
            return null;
        }

        $pdo = $this->pdo();
        $select = $pdo->prepare('SELECT * FROM worker_nodes WHERE token_hash = :hash AND revoked_at IS NULL');
        $select->execute(['hash' => hash('sha256', $match[1])]);
        /** @var array<string, mixed>|false $worker */
        $worker = $select->fetch(PDO::FETCH_ASSOC);
        if (!is_array($worker)) {
            return null;
        }

        $now = gmdate('Y-m-d H:i:s');
        $sanitizedVersion = $version !== '' ? self::sanitizeVersion($version) : null;
        $pdo->prepare('UPDATE worker_nodes SET last_seen_at = :now, version = COALESCE(:version, version) WHERE id = :id')
            ->execute([
                'now' => $now,
                'version' => $sanitizedVersion,
                'id' => $worker['id'],
            ]);

        $worker['last_seen_at'] = $now;
        if ($sanitizedVersion !== null) {
            $worker['version'] = $sanitizedVersion;
        }

        return $worker;
    }

    /**
     * Keeps only known, numeric, in-range metric values; throttled to one snapshot every few seconds.
     *
     * @param array<string, mixed> $metrics
     */
    public function storeMetrics(int $id, array $metrics): void
    {
        $clean = [];
        foreach (self::METRICS as $key => [$min, $max]) {
            $value = $metrics[$key] ?? null;
            if ((is_int($value) || is_float($value)) && is_finite((float) $value) && $value >= $min && $value <= $max) {
                $clean[$key] = is_float($value) ? round($value, 2) : $value;
            }
        }

        $this->pdo()->prepare(
            'UPDATE worker_nodes SET metrics_json = :metrics, metrics_at = :now '
            . 'WHERE id = :id AND revoked_at IS NULL AND (metrics_at IS NULL OR metrics_at < :recent)'
        )->execute([
            'metrics' => json_encode($clean, JSON_THROW_ON_ERROR),
            'now' => gmdate('Y-m-d H:i:s'),
            'recent' => gmdate('Y-m-d H:i:s', time() - 4),
            'id' => $id,
        ]);
    }

    /**
     * Builds the worker status payload displayed by the settings panel and its auto-refresh JSON endpoint.
     *
     * @param array<string, mixed>|null $tunnels Result of WhatsAppConnector::workerTunnels()
     * @return list<array<string, mixed>>
     */
    public function panelStatus(?array $tunnels): array
    {
        /** @var array<int, array<string, mixed>> $tunnelById */
        $tunnelById = [];
        $rawWorkers = is_array($tunnels['workers'] ?? null) ? $tunnels['workers'] : [];
        foreach ($rawWorkers as $tunnel) {
            if (is_array($tunnel)) {
                $tunnelById[(int) ($tunnel['id'] ?? 0)] = $tunnel;
            }
        }

        $rawAssignments = is_array($tunnels['assignments'] ?? null) ? $tunnels['assignments'] : [];
        $numbers = array_count_values(array_map(
            static fn (mixed $workerId): int => is_numeric($workerId) ? (int) $workerId : 0,
            array_values($rawAssignments),
        ));

        $rows = [];
        foreach ($this->all() as $worker) {
            $id = (int) $worker['id'];
            $decodedMetrics = json_decode((string) ($worker['metrics_json'] ?? ''), true);
            /** @var array<string, int|float> $metrics */
            $metrics = is_array($decodedMetrics) ? $decodedMetrics : [];
            $metricsAt = is_string($worker['metrics_at'] ?? null) ? self::parseTimestamp($worker['metrics_at']) : null;
            $lastSeen = $worker['last_seen_at'] ?? null;
            $lastSeenAt = is_string($lastSeen) && $lastSeen !== '' ? self::parseTimestamp($lastSeen) : null;

            $percent = static fn (string $used, string $total): ?float => isset($metrics[$used], $metrics[$total]) && $metrics[$total] > 0
                ? round(100 * (float) $metrics[$used] / (float) $metrics[$total], 1)
                : null;

            $usage = [
                'cpu' => isset($metrics['cpu_percent']) ? (float) $metrics['cpu_percent'] : null,
                'memory' => $percent('mem_used', 'mem_total'),
                'disk' => $percent('disk_used', 'disk_total'),
            ];

            $rows[] = [
                'id' => $id,
                'name' => (string) $worker['name'],
                'state' => $worker['paired_at'] === null ? 'pending' : (self::isOnline($worker) ? 'online' : 'offline'),
                'version' => (string) ($worker['version'] ?? ''),
                'outdated' => $worker['paired_at'] !== null && (string) $worker['version'] !== ExternalWorkerApi::LATEST_WORKER_VERSION,
                'last_seen' => $lastSeenAt === null ? null : gmdate(DATE_ATOM, $lastSeenAt),
                'metrics' => $metrics,
                'metrics_age' => $metricsAt === null ? null : max(0, time() - $metricsAt),
                'usage' => $usage,
                // Close to capacity: signals the operator to add another worker node.
                'busy' => ($usage['cpu'] ?? 0) >= 85 || ($usage['memory'] ?? 0) >= 90 || ($usage['disk'] ?? 0) >= 90,
                'whatsapp' => [
                    'capable' => $worker['tunnel_seen_at'] !== null,
                    'tunnel_online' => (bool) ($tunnelById[$id]['online'] ?? false),
                    'numbers' => $numbers[$id] ?? 0,
                    'streams' => (int) ($tunnelById[$id]['streams'] ?? 0),
                ],
            ];
        }

        return $rows;
    }

    /**
     * Records that a worker opened the WhatsApp tunnel at least once, enabling WhatsApp routing to it.
     */
    public function markTunnel(int $id): void
    {
        $this->pdo()->prepare('UPDATE worker_nodes SET tunnel_seen_at = :now WHERE id = :id AND revoked_at IS NULL')
            ->execute(['now' => gmdate('Y-m-d H:i:s'), 'id' => $id]);
    }

    /**
     * Paired workers able to carry WhatsApp connections (having opened the tunnel at least once).
     *
     * @return list<array{id: int, name: string}>
     */
    public function tunnelWorkers(): array
    {
        $statement = $this->pdo()->query(
            'SELECT id, name FROM worker_nodes WHERE paired_at IS NOT NULL AND revoked_at IS NULL '
            . 'AND tunnel_seen_at IS NOT NULL ORDER BY id ASC'
        );
        /** @var list<array<string, mixed>> $rows */
        $rows = $statement !== false ? $statement->fetchAll(PDO::FETCH_ASSOC) : [];

        return array_map(
            static fn (array $row): array => ['id' => (int) $row['id'], 'name' => (string) $row['name']],
            $rows,
        );
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function all(): array
    {
        $statement = $this->pdo()->query(
            'SELECT id, name, created_at, paired_at, last_seen_at, version, pairing_expires_at, '
            . 'tunnel_seen_at, metrics_json, metrics_at '
            . 'FROM worker_nodes WHERE revoked_at IS NULL ORDER BY id ASC'
        );

        /** @var list<array<string, mixed>> $rows */
        $rows = $statement !== false ? $statement->fetchAll(PDO::FETCH_ASSOC) : [];

        return $rows;
    }

    public function revoke(int $id, int $userId): void
    {
        $statement = $this->pdo()->prepare(
            'UPDATE worker_nodes SET revoked_at = :now, token_hash = NULL, pairing_hash = NULL '
            . 'WHERE id = :id AND revoked_at IS NULL'
        );
        $statement->execute(['now' => gmdate('Y-m-d H:i:s'), 'id' => $id]);
        if ($statement->rowCount() === 1) {
            $this->audit->record('external_worker_revoked', $userId, [
                'resource_type' => 'worker',
                'resource_id' => $id,
            ]);
        }
    }

    /**
     * True once at least one worker has been paired and not revoked: outbound calls then belong to workers.
     */
    public function hasPairedWorkers(): bool
    {
        $statement = $this->pdo()->query('SELECT 1 FROM worker_nodes WHERE paired_at IS NOT NULL AND revoked_at IS NULL LIMIT 1');

        return $statement !== false && $statement->fetchColumn() !== false;
    }

    public function onlineCount(): int
    {
        $statement = $this->pdo()->prepare(
            'SELECT COUNT(*) FROM worker_nodes WHERE paired_at IS NOT NULL AND revoked_at IS NULL AND last_seen_at >= :since'
        );
        $statement->execute(['since' => gmdate('Y-m-d H:i:s', time() - self::ONLINE_SECONDS)]);

        return (int) $statement->fetchColumn();
    }

    /**
     * @param array<string, mixed> $worker
     */
    public static function isOnline(array $worker): bool
    {
        $seen = $worker['last_seen_at'] ?? null;
        if (!is_string($seen) || $seen === '') {
            return false;
        }

        $parsed = self::parseTimestamp($seen);

        return $parsed !== null && $parsed >= time() - self::ONLINE_SECONDS;
    }

    public function allowDirectFallback(): bool
    {
        $statement = $this->pdo()->query('SELECT allow_direct_fallback FROM egress_settings WHERE id = 1');

        return $statement !== false && (bool) $statement->fetchColumn();
    }

    public function setAllowDirectFallback(bool $allow, int $userId): void
    {
        $this->db->connection()->table('egress_settings')
            ->where('id', 1)
            ->update([
                'allow_direct_fallback' => $allow,
                'updated_at' => gmdate('Y-m-d H:i:s'),
            ]);

        $this->audit->record('external_worker_fallback_changed', $userId, [
            'resource_type' => 'worker',
            'allow_direct_fallback' => $allow ? 'yes' : 'no',
        ]);
    }

    private function pdo(): PDO
    {
        return $this->db->connection()->getPdo();
    }

    private static function parseTimestamp(string $timestamp): ?int
    {
        $hasExplicitOffset = preg_match('/(?:Z|[+-]\d{2}(?::?\d{2})?)$/', $timestamp) === 1;
        $parsed = strtotime($timestamp . ($hasExplicitOffset ? '' : ' UTC'));

        return $parsed === false ? null : $parsed;
    }

    private static function randomCode(int $bytes = 24): string
    {
        return rtrim(strtr(base64_encode(random_bytes($bytes)), '+/', '-_'), '=');
    }

    private static function sanitizeVersion(string $version): string
    {
        return mb_substr(preg_replace('/[^A-Za-z0-9._ \/-]/', '', $version) ?? '', 0, 40);
    }
}
