<?php

declare(strict_types=1);

/** External outbound workers: pairing, token authentication, presence and revocation. */
final class ExternalWorkerRepository
{
    public const PAIRING_TTL_SECONDS = 900;
    public const ONLINE_SECONDS = 60;

    /** Creates a worker slot and returns its one-time pairing code (shown once, stored hashed). @return array{id:int,code:string,expires_at:string} */
    public static function createPairing(string $name, int $userId): array
    {
        $name = trim(preg_replace('/[\p{C}]+/u', ' ', $name) ?? '');
        if ($name === '') {
            $name = 'Worker ' . gmdate('d/m H:i');
        }
        $name = mb_substr($name, 0, 80);
        $code = self::randomCode();
        $expires = gmdate('Y-m-d H:i:s', time() + self::PAIRING_TTL_SECONDS);
        $statement = Database::connection()->prepare('INSERT INTO worker_nodes (name, pairing_hash, pairing_expires_at, created_by) VALUES (:name, :hash, :expires, :user)');
        $statement->execute(['name' => $name, 'hash' => hash('sha256', $code), 'expires' => $expires, 'user' => $userId]);
        $id = Database::lastInsertId();
        Audit::record('external_worker_pairing_created', $userId, ['resource_type' => 'worker', 'resource_id' => $id]);
        return ['id' => $id, 'code' => $code, 'expires_at' => $expires];
    }

    /** Exchanges a valid, unexpired pairing code for a long-lived token. Single use. */
    public static function pair(string $code, string $version): ?string
    {
        if (preg_match('/^[A-Za-z0-9_-]{20,64}$/D', $code) !== 1) {
            return null;
        }
        $token = self::randomCode(48);
        $statement = Database::connection()->prepare(
            'UPDATE worker_nodes SET token_hash = :token, pairing_hash = NULL, pairing_expires_at = NULL, paired_at = :now, last_seen_at = :now, version = :version '
            . 'WHERE pairing_hash = :hash AND pairing_expires_at > :now AND revoked_at IS NULL'
        );
        $statement->execute(['token' => hash('sha256', $token), 'now' => gmdate('Y-m-d H:i:s'), 'version' => self::version($version), 'hash' => hash('sha256', $code)]);
        return $statement->rowCount() === 1 ? $token : null;
    }

    /** @return array<string,mixed>|null Active worker for a bearer token; refreshes presence. */
    public static function authenticate(?string $authorization, string $version = ''): ?array
    {
        if (!is_string($authorization) || preg_match('/^Bearer ([A-Za-z0-9_-]{40,96})$/D', trim($authorization), $match) !== 1) {
            return null;
        }
        $pdo = Database::connection();
        $select = $pdo->prepare('SELECT * FROM worker_nodes WHERE token_hash = :hash AND revoked_at IS NULL');
        $select->execute(['hash' => hash('sha256', $match[1])]);
        $worker = $select->fetch();
        if (!is_array($worker)) {
            return null;
        }
        $pdo->prepare('UPDATE worker_nodes SET last_seen_at = :now, version = COALESCE(:version, version) WHERE id = :id')
            ->execute(['now' => gmdate('Y-m-d H:i:s'), 'version' => $version !== '' ? self::version($version) : null, 'id' => $worker['id']]);
        return $worker;
    }

    /** Metric keys a worker may report, with the accepted range of each value. */
    private const METRICS = [
        'cpu_percent' => [0, 100], 'cpu_count' => [0, 4096], 'load1' => [0, 100000],
        'mem_total' => [0, PHP_INT_MAX], 'mem_used' => [0, PHP_INT_MAX],
        'disk_total' => [0, PHP_INT_MAX], 'disk_used' => [0, PHP_INT_MAX],
        'net_rx_bps' => [0, PHP_INT_MAX], 'net_tx_bps' => [0, PHP_INT_MAX],
        'jobs_last_minute' => [0, 1_000_000], 'tunnel_streams' => [0, 1_000_000], 'uptime' => [0, PHP_INT_MAX],
    ];

    /** Keeps only known, numeric, in-range values; one snapshot per worker every few seconds at most. @param array<string,mixed> $metrics */
    public static function storeMetrics(int $id, array $metrics): void
    {
        $clean = [];
        foreach (self::METRICS as $key => [$min, $max]) {
            $value = $metrics[$key] ?? null;
            if ((is_int($value) || is_float($value)) && is_finite((float) $value) && $value >= $min && $value <= $max) {
                $clean[$key] = is_float($value) ? round($value, 2) : $value;
            }
        }
        try {
            Database::connection()->prepare('UPDATE worker_nodes SET metrics_json = :metrics, metrics_at = :now WHERE id = :id AND revoked_at IS NULL '
                . 'AND (metrics_at IS NULL OR metrics_at < :recent)')
                ->execute(['metrics' => json_encode($clean, JSON_THROW_ON_ERROR), 'now' => gmdate('Y-m-d H:i:s'),
                    'recent' => gmdate('Y-m-d H:i:s', time() - 4), 'id' => $id]);
        } catch (PDOException) {
            // Migration not applied yet: presence still works.
        }
    }

    /**
     * Everything the workers page shows, also served as JSON for its auto refresh.
     * @param array<string,mixed>|null $tunnels result of WhatsAppConnector::workerTunnels()
     * @return list<array<string,mixed>>
     */
    public static function panelStatus(?array $tunnels): array
    {
        $tunnelById = [];
        foreach (is_array($tunnels['workers'] ?? null) ? $tunnels['workers'] : [] as $tunnel) {
            $tunnelById[(int) ($tunnel['id'] ?? 0)] = $tunnel;
        }
        $numbers = array_count_values(array_map('intval', array_values(is_array($tunnels['assignments'] ?? null) ? $tunnels['assignments'] : [])));
        $rows = [];
        foreach (self::all() as $worker) {
            $id = (int) $worker['id'];
            $metrics = json_decode((string) ($worker['metrics_json'] ?? ''), true);
            $metrics = is_array($metrics) ? $metrics : [];
            $metricsAt = is_string($worker['metrics_at'] ?? null) ? strtotime($worker['metrics_at']) : false;
            $percent = static fn (string $used, string $total): ?float => isset($metrics[$used], $metrics[$total]) && $metrics[$total] > 0
                ? round(100 * $metrics[$used] / $metrics[$total], 1) : null;
            $usage = ['cpu' => isset($metrics['cpu_percent']) ? (float) $metrics['cpu_percent'] : null,
                'memory' => $percent('mem_used', 'mem_total'), 'disk' => $percent('disk_used', 'disk_total')];
            $rows[] = [
                'id' => $id,
                'name' => (string) $worker['name'],
                'state' => $worker['paired_at'] === null ? 'pending' : (self::isOnline($worker) ? 'online' : 'offline'),
                'version' => (string) ($worker['version'] ?? ''),
                'outdated' => $worker['paired_at'] !== null && (string) $worker['version'] !== ExternalWorkerApi::LATEST_WORKER_VERSION,
                'last_seen' => $worker['last_seen_at'],
                'metrics' => $metrics,
                'metrics_age' => $metricsAt === false ? null : max(0, time() - $metricsAt),
                'usage' => $usage,
                // Close to the limit: time to add another worker.
                'busy' => ($usage['cpu'] ?? 0) >= 85 || ($usage['memory'] ?? 0) >= 90 || ($usage['disk'] ?? 0) >= 90,
                'whatsapp' => ['capable' => $worker['tunnel_seen_at'] !== null, 'tunnel_online' => (bool) ($tunnelById[$id]['online'] ?? false),
                    'numbers' => $numbers[$id] ?? 0, 'streams' => (int) ($tunnelById[$id]['streams'] ?? 0)],
            ];
        }
        return $rows;
    }

    /** Records that a worker opened the WhatsApp tunnel, so it may carry WhatsApp connections from now on. */
    public static function markTunnel(int $id): void
    {
        Database::connection()->prepare('UPDATE worker_nodes SET tunnel_seen_at = :now WHERE id = :id AND revoked_at IS NULL')
            ->execute(['now' => gmdate('Y-m-d H:i:s'), 'id' => $id]);
    }

    /** Paired workers able to carry WhatsApp (they opened the tunnel at least once). @return list<array{id:int,name:string}> */
    public static function tunnelWorkers(): array
    {
        try {
            $rows = Database::connection()->query('SELECT id, name FROM worker_nodes WHERE paired_at IS NOT NULL AND revoked_at IS NULL '
                . 'AND tunnel_seen_at IS NOT NULL ORDER BY id ASC')->fetchAll();
        } catch (PDOException) {
            return []; // Migration not applied yet: WhatsApp keeps connecting directly.
        }
        return array_map(static fn (array $row): array => ['id' => (int) $row['id'], 'name' => (string) $row['name']], $rows);
    }

    /** @return list<array<string,mixed>> */
    public static function all(): array
    {
        return Database::connection()->query('SELECT id, name, created_at, paired_at, last_seen_at, version, pairing_expires_at, tunnel_seen_at, metrics_json, metrics_at FROM worker_nodes '
            . 'WHERE revoked_at IS NULL ORDER BY id ASC')->fetchAll();
    }

    public static function revoke(int $id, int $userId): void
    {
        $statement = Database::connection()->prepare('UPDATE worker_nodes SET revoked_at = :now, token_hash = NULL, pairing_hash = NULL WHERE id = :id AND revoked_at IS NULL');
        $statement->execute(['now' => gmdate('Y-m-d H:i:s'), 'id' => $id]);
        if ($statement->rowCount() === 1) {
            Audit::record('external_worker_revoked', $userId, ['resource_type' => 'worker', 'resource_id' => $id]);
        }
    }

    /** True once any worker has been paired and not revoked: outbound calls then belong to workers. */
    public static function hasPairedWorkers(): bool
    {
        try {
            return (bool) Database::connection()->query('SELECT 1 FROM worker_nodes WHERE paired_at IS NOT NULL AND revoked_at IS NULL LIMIT 1')->fetchColumn();
        } catch (PDOException) {
            return false; // Migration not applied yet: behave as before (direct egress).
        }
    }

    public static function onlineCount(): int
    {
        $statement = Database::connection()->prepare('SELECT COUNT(*) FROM worker_nodes WHERE paired_at IS NOT NULL AND revoked_at IS NULL AND last_seen_at >= :since');
        $statement->execute(['since' => gmdate('Y-m-d H:i:s', time() - self::ONLINE_SECONDS)]);
        return (int) $statement->fetchColumn();
    }

    public static function isOnline(array $worker): bool
    {
        $seen = $worker['last_seen_at'] ?? null;
        return is_string($seen) && $seen !== '' && strtotime($seen . (str_contains($seen, '+') || str_ends_with($seen, 'Z') ? '' : ' UTC')) >= time() - self::ONLINE_SECONDS;
    }

    public static function allowDirectFallback(): bool
    {
        try {
            return (bool) Database::connection()->query('SELECT allow_direct_fallback FROM egress_settings WHERE id = 1')->fetchColumn();
        } catch (PDOException) {
            return true;
        }
    }

    public static function setAllowDirectFallback(bool $allow, int $userId): void
    {
        Database::connection()->prepare('UPDATE egress_settings SET allow_direct_fallback = :allow, updated_at = :now WHERE id = 1')
            ->execute(['allow' => $allow ? (Database::isPostgreSql() ? 'true' : 1) : (Database::isPostgreSql() ? 'false' : 0), 'now' => gmdate('Y-m-d H:i:s')]);
        Audit::record('external_worker_fallback_changed', $userId, ['resource_type' => 'worker', 'allow_direct_fallback' => $allow ? 'yes' : 'no']);
    }

    private static function randomCode(int $bytes = 24): string
    {
        return rtrim(strtr(base64_encode(random_bytes($bytes)), '+/', '-_'), '=');
    }

    private static function version(string $version): string
    {
        return mb_substr(preg_replace('/[^A-Za-z0-9._ \/-]/', '', $version) ?? '', 0, 40);
    }
}
