<?php

declare(strict_types=1);

namespace Tests\Feature\Email;

use App\Domain\Email\EmailQueueOverview;
use App\Domain\Workers\WorkerRuntime;
use App\Models\User;
use Illuminate\Contracts\Redis\Factory as RedisFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Redis\Connections\Connection as RedisConnection;
use Illuminate\Support\Facades\DB;
use LogicException;
use Tests\TestCase;

final class EmailQueueOverviewTest extends TestCase
{
    use RefreshDatabase;

    public function testMissingConfigurationAndWorkerHaveSeparateStates(): void
    {
        $actor = $this->administrator();
        $overview = app(EmailQueueOverview::class, ['workers' => new WorkerRuntime(redisEnabled: false)]);
        self::assertSame('not_configured', $overview->forAdministrator($actor)['state']);
        $this->enableSmtp();
        self::assertSame('unstable', $overview->forAdministrator($actor)['state']);
        DB::table('email_settings')->where('id', 1)->update(['last_test_status' => 'failed']);
        self::assertSame('unavailable', $overview->forAdministrator($actor)['state']);
    }

    public function testWorkerMetadataStaysPrivateAndFailuresAffectHealth(): void
    {
        $actor = $this->administrator();
        $this->enableSmtp();
        $connection = $this->createMock(RedisConnection::class);
        $connection->expects($this->exactly(2))->method('command')->with('GET', ['worker-status:email'])->willReturn(
            '{"at":"2026-01-05T00:00:00+00:00","worker_id":"internal","metadata":{"host":"private"}}'
        );
        $redis = $this->createMock(RedisFactory::class);
        $redis->expects($this->exactly(2))->method('connection')->willReturn($connection);
        $overview = app(EmailQueueOverview::class, ['workers' => new WorkerRuntime(redis: $redis)]);

        self::assertSame([
            'state' => 'operational', 'worker_active' => true, 'worker_last_seen_at' => '2026-01-05T00:00:00+00:00',
            'metrics' => ['sent' => 0, 'delivered' => 0, 'failed' => 0, 'queued' => 0, 'total' => 0],
        ], $overview->forAdministrator($actor));
        DB::table('email_logs')->insert(['recipient' => 'fixture@example.test', 'subject' => 'Fixture', 'status' => 'failed']);
        self::assertSame('unstable', $overview->forAdministrator($actor)['state']);
    }

    public function testOverviewRequiresInstallationPermission(): void
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('installation_administrator_required');
        app(EmailQueueOverview::class)->forAdministrator(User::factory()->create()->id);
    }

    private function administrator(): int
    {
        $actor = User::factory()->create()->id;
        DB::table('installation_administrators')->insert(['user_id' => $actor]);

        return $actor;
    }

    private function enableSmtp(): void
    {
        DB::table('email_settings')->where('id', 1)->update([
            'enabled' => true, 'smtp_host' => 'mail.example.test', 'from_email' => 'sender@example.test',
        ]);
    }
}
