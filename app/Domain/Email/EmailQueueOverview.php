<?php

declare(strict_types=1);

namespace App\Domain\Email;

use App\Domain\Accounts\InstallationAdministration;
use App\Domain\Installation\InstallationEmailSettingsService;
use App\Domain\Workers\WorkerRuntime;
use LogicException;

final class EmailQueueOverview
{
    public function __construct(
        private readonly InstallationAdministration $administration,
        private readonly InstallationEmailSettingsService $settings,
        private readonly EmailQueueMetrics $metrics,
        private readonly WorkerRuntime $workers,
    ) {
    }

    /**
     * @return array{state: string, worker_active: bool, worker_last_seen_at: ?string,
     *     metrics: array{sent: int, delivered: int, failed: int, queued: int, total: int}}
     */
    public function forAdministrator(int $actor, int $days = 30): array
    {
        if (!$this->administration->isAdministrator($actor)) {
            throw new LogicException('installation_administrator_required');
        }

        $settings = $this->settings->current();
        $metrics = $this->metrics->forRecentDays($days);
        $worker = $this->workers->status('email');
        $failureRatio = $metrics['failed'] / max(1, $metrics['total']);
        $state = match (true) {
            !$this->settings->configured($settings) => 'not_configured',
            ($settings['last_test_status'] ?? null) === 'failed' => 'unavailable',
            !$worker['active'], $metrics['queued'] >= 100, $failureRatio >= 0.05 => 'unstable',
            default => 'operational',
        };

        return [
            'state' => $state,
            'worker_active' => $worker['active'],
            'worker_last_seen_at' => $worker['last_seen_at'],
            'metrics' => $metrics,
        ];
    }
}
