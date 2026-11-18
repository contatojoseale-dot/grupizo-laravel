<?php

declare(strict_types=1);

/** Coordena heartbeats e sinais temporários; os jobs permanecem no PostgreSQL. */
final class WorkerRuntime
{
    public static function id(string $type): string
    {
        $configured = trim((string) (Config::get('WORKER_ID', '') ?? ''));
        $host = preg_replace('/[^a-zA-Z0-9._-]/', '-', (string) (gethostname() ?: 'local')) ?: 'local';
        return $configured !== '' ? $configured : $type . '-' . $host . '-' . getmypid();
    }

    /** @param array<string,int|string|float|bool|null> $metadata */
    public static function heartbeat(string $type, string $workerId, array $metadata = []): void
    {
        $redis = RedisClient::connectConfigured();
        if ($redis === null) {
            return;
        }
        $ttl = max(15, (int) (Config::get('WORKER_HEARTBEAT_SECONDS', '15') ?? '15') * 3);
        $payload = json_encode(['type' => $type, 'worker_id' => $workerId, 'at' => gmdate(DATE_ATOM), 'metadata' => $metadata], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
        try {
            $redis->command('SET', [RedisClient::key('worker:' . $type . ':' . $workerId), $payload, 'EX', $ttl]);
            $redis->command('SET', [RedisClient::key('worker-status:' . $type), $payload, 'EX', $ttl]);
        } catch (Throwable) {
        }
    }

    /** @return array{active:bool,last_seen_at:?string,worker_id:?string,metadata:array<string,mixed>} */
    public static function status(string $type): array
    {
        $redis = RedisClient::connectConfigured();
        if ($redis === null) {
            return ['active' => false, 'last_seen_at' => null, 'worker_id' => null, 'metadata' => []];
        }
        try {
            $payload = $redis->command('GET', [RedisClient::key('worker-status:' . $type)]);
            $decoded = is_string($payload) ? json_decode($payload, true) : null;
            if (!is_array($decoded)) {
                return ['active' => false, 'last_seen_at' => null, 'worker_id' => null, 'metadata' => []];
            }
            return [
                'active' => true,
                'last_seen_at' => isset($decoded['at']) ? (string) $decoded['at'] : null,
                'worker_id' => isset($decoded['worker_id']) ? (string) $decoded['worker_id'] : null,
                'metadata' => is_array($decoded['metadata'] ?? null) ? $decoded['metadata'] : [],
            ];
        } catch (Throwable) {
            return ['active' => false, 'last_seen_at' => null, 'worker_id' => null, 'metadata' => []];
        }
    }

    public static function signal(string $queue, string|int $jobId): void
    {
        $redis = RedisClient::connectConfigured();
        if ($redis === null) {
            return;
        }
        try {
            $key = RedisClient::key('queue-signal:' . $queue);
            $redis->command('LPUSH', [$key, (string) $jobId]);
            $redis->command('LTRIM', [$key, 0, 9999]);
            $redis->command('EXPIRE', [$key, 86400]);
        } catch (Throwable) {
            // O registro durável já está no PostgreSQL; o polling assume.
        }
    }

    public static function waitForSignal(string $queue, int $seconds = 1): void
    {
        $redis = RedisClient::connectConfigured();
        if ($redis === null) {
            usleep(max(1, $seconds) * 1_000_000);
            return;
        }
        try {
            $redis->command('BRPOP', [RedisClient::key('queue-signal:' . $queue), max(1, $seconds)]);
        } catch (Throwable) {
            usleep(max(1, $seconds) * 1_000_000);
        }
    }
}
