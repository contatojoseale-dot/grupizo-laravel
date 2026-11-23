<?php

declare(strict_types=1);

namespace Tests\Feature\Email;

use App\Domain\Email\EmailJobClaim;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

final class EmailJobClaimTest extends TestCase
{
    use DatabaseMigrations;

    public function testClaimsEligibleJobsInOrderWithoutReclaimingUncertainDeliveries(): void
    {
        Mail::fake();
        $this->freezeSecond();
        $later = $this->job(['available_at' => now()]);
        $first = $this->job(['attempts' => 2]);
        $second = $this->job();
        $future = $this->job(['available_at' => now()->addMinute()]);
        $exhausted = $this->job(['attempts' => 3]);
        $missing = $this->job(['payload_encrypted' => null]);
        $empty = $this->job(['payload_encrypted' => '']);
        $uncertain = $this->job(['status' => 'processing', 'locked_at' => now()->subHour(), 'lock_token' => 'existing']);
        $claim = app(EmailJobClaim::class);

        $result = $claim->claimNext();
        self::assertNotNull($result);
        self::assertSame(['id', 'attempts', 'lock_token'], array_keys($result));
        self::assertSame($first, $result['id']);
        self::assertSame(3, $result['attempts']);
        self::assertMatchesRegularExpression('/^[a-f0-9]{48}$/', $result['lock_token']);
        $this->assertDatabaseHas('email_logs', [
            'id' => $first, 'status' => 'processing', 'attempts' => 3, 'lock_token' => $result['lock_token'],
            'processing_at' => now(), 'locked_at' => now(), 'payload_encrypted' => 'ciphertext-fixture',
        ]);
        $next = $claim->claimNext();
        self::assertSame($second, $next['id'] ?? null);
        self::assertNotSame($result['lock_token'], $next['lock_token'] ?? null);
        self::assertSame($later, $claim->claimNext()['id'] ?? null);
        self::assertNull($claim->claimNext());
        foreach ([$future, $exhausted, $missing, $empty] as $untouched) {
            $this->assertDatabaseHas('email_logs', ['id' => $untouched, 'status' => 'queued', 'lock_token' => null]);
        }
        $this->assertDatabaseHas('email_logs', ['id' => $uncertain, 'status' => 'processing', 'lock_token' => 'existing']);
        Mail::assertNothingOutgoing();
    }

    public function testConcurrentPostgresqlSessionSkipsLockedJob(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            self::markTestSkipped('Requires PostgreSQL row locks.');
        }

        $this->freezeSecond();
        $first = $this->job();
        $second = $this->job();
        config(['database.connections.email_claim_test' => config('database.connections.pgsql')]);
        $other = DB::connection('email_claim_test');
        $other->beginTransaction();
        try {
            $other->statement("SET LOCAL lock_timeout = '1000ms'");
            $other->table('email_logs')->where('id', $first)->lockForUpdate()->first(['id']);
            $claim = app(EmailJobClaim::class);
            DB::transaction(function () use ($claim, $second): void {
                DB::statement("SET LOCAL lock_timeout = '1000ms'");
                self::assertSame($second, $claim->claimNext()['id'] ?? null);
                self::assertNull($claim->claimNext());
            });
        } finally {
            $other->rollBack();
            DB::purge('email_claim_test');
        }
        self::assertSame($first, $claim->claimNext()['id'] ?? null);
        self::assertNull($claim->claimNext());
    }

    /** @param array<string, mixed> $overrides */
    private function job(array $overrides = []): int
    {
        return (int) DB::table('email_logs')->insertGetId($overrides + [
            'recipient' => 'email-claim@example.test',
            'subject' => 'Snapshot',
            'available_at' => now()->subMinute(),
            'payload_encrypted' => 'ciphertext-fixture',
        ]);
    }
}
