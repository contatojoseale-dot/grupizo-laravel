<?php

declare(strict_types=1);

namespace Tests\Feature\Email;

use App\Domain\Email\EmailDeliveryHistory;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use LogicException;
use Tests\TestCase;

final class EmailDeliveryHistoryTest extends TestCase
{
    use RefreshDatabase;

    public function testReturnsOnlyLimitedHistoryMetadataToInstallationAdministrator(): void
    {
        $actor = User::factory()->create()->id;
        DB::table('installation_administrators')->insert(['user_id' => $actor]);
        $this->freezeSecond();
        $history = app(EmailDeliveryHistory::class);
        self::assertSame([], $history->recent($actor));
        $older = $this->insertDelivery(['created_at' => now()->subDay(), 'status' => 'sent', 'sent_at' => now()->subDay()]);
        $atSameTime = $this->insertDelivery();
        $newest = $this->insertDelivery();
        $entries = $history->recent($actor, 2);

        self::assertSame([$newest, $atSameTime], array_column($entries, 'id'));
        self::assertSame([
            'id', 'template_key', 'provider', 'status', 'attempts', 'max_attempts', 'created_at', 'sent_at', 'delivered_at',
        ], array_keys($entries[0]));
        self::assertSame('account.two_factor_code', $entries[0]['template_key']);
        self::assertSame([$newest], array_column($history->recent($actor, 0), 'id'));
        self::assertSame([$newest, $atSameTime, $older], array_column($history->recent($actor, 10), 'id'));
        $this->assertDatabaseCount('email_logs', 3);
    }

    public function testRejectsReadWithoutInstallationPermission(): void
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('installation_administrator_required');
        app(EmailDeliveryHistory::class)->recent(User::factory()->create()->id);
    }

    /** @param array<string, mixed> $overrides */
    private function insertDelivery(array $overrides = []): int
    {
        return (int) DB::table('email_logs')->insertGetId($overrides + [
            'template_key' => 'account.two_factor_code', 'recipient' => 'secret@example.test',
            'subject' => 'secret message', 'payload_encrypted' => 'ciphertext', 'lock_token' => 'secret token',
            'error_message' => 'private provider details', 'created_at' => now(),
        ]);
    }
}
