<?php

declare(strict_types=1);

namespace Tests\Feature\Email;

use App\Domain\Email\EmailJobClaim;
use App\Domain\Email\EmailJobOutcome;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

final class EmailJobOutcomeTest extends TestCase
{
    use RefreshDatabase;

    public function testRecordsAnAcceptedDeliveryOnceAndPurgesOnlySensitiveContents(): void
    {
        Mail::fake();
        $this->freezeSecond();
        $sensitive = $this->job();
        $normal = $this->job(['sensitive' => false]);
        $queued = $this->job(['status' => 'queued']);
        $invalidLock = $this->job(['lock_token' => '']);
        $outcome = app(EmailJobOutcome::class);

        self::assertFalse($outcome->markSent($invalidLock, ''));
        self::assertFalse($outcome->markSent($queued, 'active-lease'));
        self::assertFalse($outcome->markSent($sensitive, 'stale-lease'));
        self::assertTrue($outcome->markSent($sensitive, 'active-lease'));
        self::assertFalse($outcome->markSent($sensitive, 'active-lease'));
        self::assertFalse($outcome->markConfirmedFailure($sensitive, 'active-lease', true));
        self::assertTrue($outcome->markSent($normal, 'active-lease'));
        $this->assertDatabaseHas('email_logs', [
            'id' => $sensitive, 'status' => 'sent', 'sent_at' => now(), 'delivered_at' => null,
            'lock_token' => null, 'locked_at' => null, 'error_code' => null, 'payload_encrypted' => null,
        ]);
        $this->assertDatabaseHas('email_logs', [
            'id' => $normal, 'status' => 'sent', 'payload_encrypted' => 'ciphertext-fixture',
        ]);
        Mail::assertNothingOutgoing();
    }

    public function testSchedulesOnlyEligibleFailuresAndExhaustsAttemptsWithoutChangingUncertainJobs(): void
    {
        $this->freezeSecond();
        $retry = $this->job(['attempts' => 2]);
        $capped = $this->job(['attempts' => 9, 'max_attempts' => 10]);
        $exhausted = $this->job(['attempts' => 3]);
        $terminal = $this->job(['sensitive' => false]);
        $uncertain = $this->job();
        $outcome = app(EmailJobOutcome::class);

        self::assertFalse($outcome->markConfirmedFailure($uncertain, 'stale-lease', true));
        self::assertTrue($outcome->markConfirmedFailure($retry, 'active-lease', true));
        self::assertFalse($outcome->markConfirmedFailure($retry, 'active-lease', true));
        self::assertTrue($outcome->markConfirmedFailure($capped, 'active-lease', true));
        self::assertTrue($outcome->markConfirmedFailure($exhausted, 'active-lease', true));
        self::assertTrue($outcome->markConfirmedFailure($terminal, 'active-lease', false));

        $this->assertDatabaseHas('email_logs', [
            'id' => $retry, 'status' => 'queued', 'attempts' => 2, 'available_at' => now()->addSeconds(300),
            'lock_token' => null, 'locked_at' => null, 'error_code' => 'not_delivered',
            'error_message' => null, 'payload_encrypted' => 'ciphertext-fixture',
        ]);
        $this->assertDatabaseHas('email_logs', ['id' => $capped, 'status' => 'queued', 'available_at' => now()->addHour()]);
        $this->assertDatabaseHas('email_logs', ['id' => $exhausted, 'status' => 'failed', 'payload_encrypted' => null]);
        $this->assertDatabaseHas('email_logs', ['id' => $terminal, 'status' => 'failed', 'payload_encrypted' => 'ciphertext-fixture']);
        $this->assertDatabaseHas('email_logs', ['id' => $uncertain, 'status' => 'processing', 'lock_token' => 'active-lease']);
    }

    public function testRetryGetsANewTokenOnlyAfterTheBackoff(): void
    {
        $this->freezeSecond();
        $identifier = $this->job(['attempts' => 1]);
        $outcome = app(EmailJobOutcome::class);
        $claim = app(EmailJobClaim::class);

        self::assertTrue($outcome->markConfirmedFailure($identifier, 'active-lease', true));
        $this->travel(59)->seconds();
        self::assertNull($claim->claimNext());
        $this->travel(1)->seconds();
        $retry = $claim->claimNext();
        self::assertNotNull($retry);
        self::assertSame($identifier, $retry['id']);
        self::assertSame(2, $retry['attempts']);
        self::assertNotSame('active-lease', $retry['lock_token']);
        self::assertFalse($outcome->markSent($identifier, 'active-lease'));
        self::assertTrue($outcome->markSent($identifier, $retry['lock_token']));
        self::assertNull($claim->claimNext());
    }

    /** @param array<string, mixed> $overrides */
    private function job(array $overrides = []): int
    {
        return (int) DB::table('email_logs')->insertGetId($overrides + [
            'recipient' => 'outcome@example.test',
            'subject' => 'Snapshot',
            'status' => 'processing',
            'attempts' => 1,
            'sensitive' => true,
            'lock_token' => 'active-lease',
            'locked_at' => now()->subMinute(),
            'payload_encrypted' => 'ciphertext-fixture',
            'error_code' => 'not_delivered',
        ]);
    }
}
