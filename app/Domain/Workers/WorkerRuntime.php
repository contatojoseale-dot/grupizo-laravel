<?php

declare(strict_types=1);

namespace App\Domain\Workers;

use Closure;
use Illuminate\Contracts\Redis\Factory as RedisFactory;
use Illuminate\Redis\Connections\Connection as RedisConnection;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Coordinates worker heartbeats, status snapshots, and ephemeral Redis wake-up
 * signals while durable jobs remain persisted in PostgreSQL.
 */
final class WorkerRuntime
{
    /** @var (Closure(int): void)|null */
    private readonly ?Closure $sleeper;

    /**
     * @param (Closure(int): void)|null $sleeper
     */
    public function __construct(
        private readonly ?RedisFactory $redis = null,
        private readonly ?string $configuredWorkerId = null,
        private readonly ?int $heartbeatSeconds = null,
        ?Closure $sleeper = null,
        private readonly bool $redisEnabled = true,
    ) {
        $this->sleeper = $sleeper;
    }

    public function id(string $type): string
    {
        $configured = trim($this->configuredWorkerId ?? (is_string(config('grupizo.workers.id')) ? (string) config('grupizo.workers.id') : ''));
        if ($configured !== '') {
            return $configured;
        }

        $rawHost = gethostname();
        $sanitizedHost = preg_replace('/[^a-zA-Z0-9._-]/', '-', is_string($rawHost) && $rawHost !== '' ? $rawHost : 'local');
        $host = is_string($sanitizedHost) && $sanitizedHost !== '' ? $sanitizedHost : 'local';

        return $type . '-' . $host . '-' . (int) getmypid();
    }

    /**
     * @param array<string, int|string|float|bool|null> $metadata
     */
    public function heartbeat(string $type, string $workerId, array $metadata = []): void
    {
        $connection = $this->connection();
        if ($connection === null) {
            return;
        }

        $interval = $this->heartbeatSeconds ?? (is_numeric(config('grupizo.workers.heartbeat_seconds')) ? (int) config('grupizo.workers.heartbeat_seconds') : 15);
        $ttl = max(15, $interval * 3);
        $payload = json_encode([
            'type' => $type,
            'worker_id' => $workerId,
            'at' => gmdate(DATE_ATOM),
            'metadata' => $metadata,
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);

        try {
            $connection->command('SET', ['worker:' . $type . ':' . $workerId, $payload, 'EX', $ttl]);
            $connection->command('SET', ['worker-status:' . $type, $payload, 'EX', $ttl]);
        } catch (Throwable $exception) {
            Log::debug('Unable to publish worker heartbeat to Redis.', [
                'worker_type' => $type,
                'error' => $exception::class,
            ]);
        }
    }

    /**
     * @return array{active: bool, last_seen_at: ?string, worker_id: ?string, metadata: array<string, mixed>}
     */
    public function status(string $type): array
    {
        $inactive = ['active' => false, 'last_seen_at' => null, 'worker_id' => null, 'metadata' => []];
        $connection = $this->connection();
        if ($connection === null) {
            return $inactive;
        }

        try {
            $payload = $connection->command('GET', ['worker-status:' . $type]);
            $decoded = is_string($payload) ? json_decode($payload, true) : null;
            if (!is_array($decoded)) {
                return $inactive;
            }

            /** @var array<string, mixed> $metadata */
            $metadata = is_array($decoded['metadata'] ?? null) ? $decoded['metadata'] : [];

            return [
                'active' => true,
                'last_seen_at' => isset($decoded['at']) ? (string) $decoded['at'] : null,
                'worker_id' => isset($decoded['worker_id']) ? (string) $decoded['worker_id'] : null,
                'metadata' => $metadata,
            ];
        } catch (Throwable $exception) {
            Log::debug('Unable to read worker status from Redis.', [
                'worker_type' => $type,
                'error' => $exception::class,
            ]);

            return $inactive;
        }
    }

    public function signal(string $queue, string|int $jobId): void
    {
        $connection = $this->connection();
        if ($connection === null) {
            return;
        }

        try {
            $key = 'queue-signal:' . $queue;
            $connection->command('LPUSH', [$key, (string) $jobId]);
            $connection->command('LTRIM', [$key, 0, 9999]);
            $connection->command('EXPIRE', [$key, 86400]);
        } catch (Throwable $exception) {
            // Durable job records remain in PostgreSQL so polling workers still pick them up.
            Log::debug('Unable to push queue wake-up signal to Redis.', [
                'queue' => $queue,
                'error' => $exception::class,
            ]);
        }
    }

    public function waitForSignal(string $queue, int $seconds = 1): void
    {
        $timeout = max(1, $seconds);
        $connection = $this->connection();
        if ($connection === null) {
            $this->sleepMicroseconds($timeout * 1_000_000);

            return;
        }

        try {
            $connection->command('BRPOP', ['queue-signal:' . $queue, $timeout]);
        } catch (Throwable $exception) {
            Log::debug('Redis BRPOP wake-up wait failed; falling back to timed sleep.', [
                'queue' => $queue,
                'error' => $exception::class,
            ]);
            $this->sleepMicroseconds($timeout * 1_000_000);
        }
    }

    private function connection(): ?RedisConnection
    {
        if (!$this->redisEnabled || $this->redis === null) {
            return null;
        }

        try {
            return $this->redis->connection();
        } catch (Throwable $exception) {
            Log::debug('Unable to open Redis connection for worker coordination.', [
                'error' => $exception::class,
            ]);

            return null;
        }
    }

    private function sleepMicroseconds(int $microseconds): void
    {
        if ($this->sleeper !== null) {
            ($this->sleeper)($microseconds);

            return;
        }

        usleep($microseconds);
    }
}
