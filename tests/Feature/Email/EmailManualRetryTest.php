<?php

declare(strict_types=1);

namespace Tests\Feature\Email;

use App\Domain\Email\EmailManualRetry;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use LogicException;
use Tests\TestCase;

final class EmailManualRetryTest extends TestCase
{
    use RefreshDatabase;

    public function testAdministratorCanRequeueAKnownFailureAndTheOperationCannotBeReplayed(): void
    {
        Mail::fake();
        $administrator = $this->administrator();
        $id = $this->failedJob();
        $service = app(EmailManualRetry::class);
        $key = str_repeat('a', 32);
        $service->requeue($administrator, $id, $key);

        $this->assertDatabaseHas('email_logs', [
            'id' => $id, 'status' => 'queued', 'attempts' => 0, 'payload_encrypted' => 'ciphertext',
            'error_code' => null, 'error_message' => null,
        ]);
        $this->assertDatabaseHas('security_audit_log', [
            'event_name' => 'installation.email_delivery.requeued', 'user_id' => $administrator,
        ]);
        $context = (string) DB::table('security_audit_log')->where('event_name', 'installation.email_delivery.requeued')->value('context_json');
        self::assertEquals(['resource_type' => 'email_log', 'resource_id' => $id], json_decode($context, true, flags: JSON_THROW_ON_ERROR));

        $this->expectExceptionMessage('duplicate_email_retry');
        Mail::assertNothingOutgoing();
        $service->requeue($administrator, $id, $key);
    }

    public function testRefusesUncertainSensitiveAndAlreadyAcceptedJobsWithoutRecordingAnOperation(): void
    {
        $administrator = $this->administrator();
        $service = app(EmailManualRetry::class);
        foreach ([
            ['status' => 'processing', 'lock_token' => 'active'],
            ['error_code' => 'legacy_failure'],
            ['sensitive' => true],
            ['payload_encrypted' => null],
            ['sent_at' => now()->subHour()],
            ['delivered_at' => now()->subHour()],
        ] as $state) {
            $id = $this->failedJob($state);
            try {
                $service->requeue($administrator, $id, str_repeat('b', 32));
                self::fail('An ineligible message must never be requeued.');
            } catch (LogicException $exception) {
                self::assertSame('email_retry_not_allowed', $exception->getMessage());
                $this->assertDatabaseHas('email_logs', ['id' => $id, 'attempts' => 3]);
            }
        }
        $this->assertDatabaseCount('installation_configuration_writes', 0);
        $this->assertDatabaseMissing('security_audit_log', ['event_name' => 'installation.email_delivery.requeued']);
    }

    public function testBlocksUsersWithoutInstallationPermission(): void
    {
        $id = $this->failedJob();
        $this->expectExceptionMessage('installation_administrator_required');
        app(EmailManualRetry::class)->requeue(User::factory()->create()->id, $id, str_repeat('c', 32));
    }

    private function administrator(): int
    {
        $id = User::factory()->create()->id;
        DB::table('installation_administrators')->insert(['user_id' => $id]);

        return $id;
    }

    /** @param array<string, mixed> $overrides */
    private function failedJob(array $overrides = []): int
    {
        return (int) DB::table('email_logs')->insertGetId($overrides + [
            'recipient' => 'fixture@example.test', 'subject' => 'Fixture', 'status' => 'failed',
            'error_code' => 'not_delivered', 'error_message' => 'sanitized', 'attempts' => 3,
            'payload_encrypted' => 'ciphertext',
        ]);
    }
}
