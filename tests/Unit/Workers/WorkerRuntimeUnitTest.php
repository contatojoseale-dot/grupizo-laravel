<?php

declare(strict_types=1);

namespace Tests\Unit\Workers;

use App\Domain\Workers\WorkerRuntime;
use Illuminate\Contracts\Redis\Factory as RedisFactory;
use Illuminate\Redis\Connections\Connection as RedisConnection;
use Mockery;
use RuntimeException;
use Tests\TestCase;

final class WorkerRuntimeUnitTest extends TestCase
{
    public function testIdUsesConfiguredValueOrBuildsHostAndPidIdentifier(): void
    {
        $configured = new WorkerRuntime(
            redis: null,
            configuredWorkerId: '  worker-custom-01  ',
            redisEnabled: false,
        );
        self::assertSame('worker-custom-01', $configured->id('automation'));

        $generated = new WorkerRuntime(
            redis: null,
            configuredWorkerId: '',
            redisEnabled: false,
        );
        self::assertMatchesRegularExpression('/^automation-[a-zA-Z0-9._-]+-\d+$/', $generated->id('automation'));
    }

    public function testDisabledRedisDegradesGracefullyAndUsesFallbackSleeper(): void
    {
        $sleptMicroseconds = 0;
        $runtime = new WorkerRuntime(
            redis: null,
            configuredWorkerId: 'w-1',
            heartbeatSeconds: 10,
            sleeper: static function (int $microseconds) use (&$sleptMicroseconds): void {
                $sleptMicroseconds += $microseconds;
            },
            redisEnabled: false,
        );

        $runtime->heartbeat('email', 'w-1', ['pid' => 123]);
        $runtime->signal('email', 42);
        $status = $runtime->status('email');
        $runtime->waitForSignal('email', 2);

        self::assertSame(['active' => false, 'last_seen_at' => null, 'worker_id' => null, 'metadata' => []], $status);
        self::assertSame(2_000_000, $sleptMicroseconds);
    }

    public function testRedisCommandFailuresAreSwallowedAndWaitFallsBackToSleeper(): void
    {
        $connection = Mockery::mock(RedisConnection::class);
        $connection->shouldReceive('command')->andThrow(new RuntimeException('Redis connection lost'));

        /** @var RedisFactory&Mockery\MockInterface $factory */
        $factory = Mockery::mock(RedisFactory::class);
        $factory->shouldReceive('connection')->andReturn($connection);

        $sleptMicroseconds = 0;
        $runtime = new WorkerRuntime(
            redis: $factory,
            configuredWorkerId: 'w-err',
            heartbeatSeconds: 15,
            sleeper: static function (int $microseconds) use (&$sleptMicroseconds): void {
                $sleptMicroseconds += $microseconds;
            },
            redisEnabled: true,
        );

        $runtime->heartbeat('mcp-write', 'w-err');
        $runtime->signal('mcp-write', 'op-1');
        $status = $runtime->status('mcp-write');
        $runtime->waitForSignal('mcp-write', 1);

        self::assertFalse($status['active']);
        self::assertSame(1_000_000, $sleptMicroseconds);
    }

    public function testConnectionFailureDoesNotEscapeTheOptionalRedisCoordination(): void
    {
        /** @var RedisFactory&Mockery\MockInterface $factory */
        $factory = Mockery::mock(RedisFactory::class);
        $factory->shouldReceive('connection')->times(4)->andThrow(new RuntimeException('Redis unavailable'));

        $sleeps = [];
        $runtime = new WorkerRuntime(redis: $factory, sleeper: static function (int $delay) use (&$sleeps): void {
            $sleeps[] = $delay;
        });

        $runtime->heartbeat('automation', 'worker-test');
        $runtime->signal('automation', 42);
        self::assertFalse($runtime->status('automation')['active']);
        $runtime->waitForSignal('automation');
        self::assertSame([1_000_000], $sleeps);
    }
}
