<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Domain\Automations\AutomationEngine;
use App\Domain\Automations\AutomationSchedule;
use App\Domain\Workers\WorkerRuntime;
use Illuminate\Console\Command;
use Throwable;

final class AutomationWorkerCommand extends Command
{
    protected $signature = 'grupizo:automation-worker {--once : Process at most one execution}';
    protected $description = 'Consume the Grupizo automation execution queue';

    public function handle(AutomationEngine $engine, AutomationSchedule $schedule, WorkerRuntime $runtime): int
    {
        $once = (bool) $this->option('once');
        $running = true;
        if (!$once && extension_loaded('pcntl')) {
            $this->trap([SIGTERM, SIGINT], static function () use (&$running): void {
                $running = false;
            });
        }

        $workerId = $runtime->id('automation');
        $nextHeartbeat = 0;
        $nextScheduleScan = 0;
        do {
            try {
                $now = time();
                if ($now >= $nextHeartbeat) {
                    $runtime->heartbeat('automation', $workerId, ['concurrency' => 1]);
                    $nextHeartbeat = $now + 15;
                }
                if ($now >= $nextScheduleScan) {
                    $schedule->enqueueDue();
                    $nextScheduleScan = $now + 20;
                }
                $engine->resumeDueWaits();
                $execution = $engine->claimNext();
                if ($execution !== null) {
                    $engine->run($execution);
                    continue;
                }
            } catch (Throwable $exception) {
                $this->error('Automation worker could not process an execution (' . $exception::class . ').');
                if ($once) {
                    return self::FAILURE;
                }
            }

            if (!$once && $running) {
                $runtime->waitForSignal('automation');
            }
        } while (!$once && $running);

        return self::SUCCESS;
    }
}
