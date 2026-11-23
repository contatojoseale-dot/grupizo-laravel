<?php

declare(strict_types=1);

namespace Tests\Feature\Email;

use App\Domain\Email\EmailQueueMetrics;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

final class EmailQueueMetricsTest extends TestCase
{
    use RefreshDatabase;

    public function testPreservesLegacyStatusGroupsAndDoesNotReturnIndividualMessages(): void
    {
        $this->freezeSecond();
        foreach (['sent', 'delivered', 'failed', 'bounced', 'rejected', 'queued', 'processing', 'unrecognized'] as $status) {
            $this->log($status, 30);
        }
        $this->log('sent', 31);
        self::assertSame([
            'sent' => 2, 'delivered' => 1, 'failed' => 3, 'queued' => 2, 'total' => 8,
        ], app(EmailQueueMetrics::class)->forRecentDays());
        $this->assertDatabaseCount('email_logs', 9);
    }

    public function testClampsWindowAndReturnsZerosWhenEmpty(): void
    {
        $this->freezeSecond();
        $metrics = app(EmailQueueMetrics::class);
        self::assertSame(['sent' => 0, 'delivered' => 0, 'failed' => 0, 'queued' => 0, 'total' => 0], $metrics->forRecentDays());
        foreach ([1, 2, 365, 366] as $daysAgo) {
            $this->log('queued', $daysAgo);
        }
        self::assertSame(1, $metrics->forRecentDays(-10)['total']);
        self::assertSame(3, $metrics->forRecentDays(999)['total']);
    }

    private function log(string $status, int $daysAgo): void
    {
        DB::table('email_logs')->insert([
            'status' => $status,
            'recipient' => 'fixture@example.test',
            'subject' => 'Fixture',
            'created_at' => now()->subDays($daysAgo),
        ]);
    }
}
