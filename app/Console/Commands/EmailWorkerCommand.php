<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Domain\Email\EmailDeliveryStep;
use App\Domain\Workers\WorkerRuntime;
use Illuminate\Console\Command;
use Throwable;

final class EmailWorkerCommand extends Command
{
    protected $signature = 'grupizo:email-worker {--once : Process at most one job}';

    protected $description = 'Consume the Grupizo email delivery queue';

    public function handle(EmailDeliveryStep $delivery, WorkerRuntime $runtime): int
    {
        $once = (bool) $this->option('once');
        $running = true;
        if (!$once && extension_loaded('pcntl')) {
            $this->trap([SIGTERM, SIGINT], static function () use (&$running): void {
                $running = false;
            });
        }
        $workerId = $runtime->id('email');
        $nextHeartbeat = 0;
        do {
            try {
                $now = time();
                if ($now >= $nextHeartbeat) {
                    $runtime->heartbeat('email', $workerId, ['provider' => 'smtp']);
                    $nextHeartbeat = $now + 15;
                }
                if ($delivery->processNext()) {
                    continue;
                }
            } catch (Throwable) {
                $this->error('Email worker could not process a job.');
                if ($once) {
                    return self::FAILURE;
                }
            }
            if (!$once && $running) {
                $runtime->waitForSignal('email', 2);
            }
        } while (!$once && $running);

        return self::SUCCESS;
    }
}
