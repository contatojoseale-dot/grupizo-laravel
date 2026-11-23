<?php

declare(strict_types=1);

namespace App\Domain\Email;

use Illuminate\Database\DatabaseManager;

final class EmailQueueMetrics
{
    public function __construct(private readonly DatabaseManager $database)
    {
    }

    /** @return array{sent: int, delivered: int, failed: int, queued: int, total: int} */
    public function forRecentDays(int $days = 30): array
    {
        $days = max(1, min(365, $days));
        $counts = $this->database->connection()->table('email_logs')
            ->where('created_at', '>=', now()->subDays($days))
            ->select('status')->selectRaw('COUNT(*) AS total')->groupBy('status')
            ->pluck('total', 'status')->map(static fn (mixed $count): int => (int) $count);
        $delivered = $counts['delivered'] ?? 0;

        return [
            'sent' => ($counts['sent'] ?? 0) + $delivered,
            'delivered' => $delivered,
            'failed' => ($counts['failed'] ?? 0) + ($counts['bounced'] ?? 0) + ($counts['rejected'] ?? 0),
            'queued' => ($counts['queued'] ?? 0) + ($counts['processing'] ?? 0),
            'total' => $counts->sum(),
        ];
    }
}
