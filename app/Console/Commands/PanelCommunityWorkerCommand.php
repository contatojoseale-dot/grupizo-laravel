<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Domain\Campaigns\PanelCommunityQueue;
use App\Domain\Workers\WorkerRuntime;
use Illuminate\Console\Command;

final class PanelCommunityWorkerCommand extends Command
{
    protected $signature = 'grupizo:panel-community-worker {--once : Process one bounded polling pass}';
    protected $description = 'Reconcile community and group operations reserved by the campaign panel';

    public function handle(PanelCommunityQueue $queue, WorkerRuntime $runtime): int
    {
        $once = (bool) $this->option('once');
        $running = true;
        if (!$once && extension_loaded('pcntl')) {
            $this->trap([SIGTERM, SIGINT], static function () use (&$running): void {
                $running = false;
            });
        }

        $workerId = $runtime->id(PanelCommunityQueue::NAME);
        do {
            $runtime->heartbeat(PanelCommunityQueue::NAME, $workerId, ['concurrency' => 1]);
            $healthy = $queue->tick(static function () use (&$running): bool {
                return $running;
            });
            if ($once) {
                return $healthy ? self::SUCCESS : self::FAILURE;
            }
            if ($running) {
                $runtime->waitForSignal(PanelCommunityQueue::NAME, 3);
            }
        } while ($running);

        return self::SUCCESS;
    }
}
