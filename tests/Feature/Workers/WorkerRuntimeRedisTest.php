<?php

declare(strict_types=1);

namespace Tests\Feature\Workers;

use App\Domain\Workers\WorkerRuntime;
use Illuminate\Contracts\Redis\Factory as RedisFactory;
use Tests\TestCase;
use Throwable;

final class WorkerRuntimeRedisTest extends TestCase
{
    public function testHeartbeatStatusAndQueueSignalsRoundTripThroughRedis(): void
    {
        /** @var RedisFactory $redis */
        $redis = $this->app->make(RedisFactory::class);
        try {
            $connection = $redis->connection();
            $connection->command('PING');
        } catch (Throwable) {
            self::markTestSkipped('Redis server is not available in this test run.');
        }

        $type = 'test-worker-' . bin2hex(random_bytes(4));
        $queue = 'test-queue-' . bin2hex(random_bytes(4));
        $runtime = new WorkerRuntime(redis: $redis, configuredWorkerId: 'node-redis-1', heartbeatSeconds: 10);

        self::assertFalse($runtime->status($type)['active']);

        $runtime->heartbeat($type, 'node-redis-1', ['concurrency' => 4, 'provider' => 'smtp']);
        $status = $runtime->status($type);

        self::assertTrue($status['active']);
        self::assertSame('node-redis-1', $status['worker_id']);
        self::assertNotNull($status['last_seen_at']);
        self::assertSame(['concurrency' => 4, 'provider' => 'smtp'], $status['metadata']);

        // Pre-queued signal lets BRPOP return immediately without blocking for the full timeout.
        $runtime->signal($queue, 987);
        $startedAt = microtime(true);
        $runtime->waitForSignal($queue, 5);
        $elapsed = microtime(true) - $startedAt;

        self::assertLessThan(2.0, $elapsed);

        $connection->command('DEL', [
            'worker:' . $type . ':node-redis-1',
            'worker-status:' . $type,
            'queue-signal:' . $queue,
        ]);
    }
}
