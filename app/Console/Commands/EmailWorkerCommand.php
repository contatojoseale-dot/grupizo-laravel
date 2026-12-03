<?php

declare(strict_types=1);

namespace App\Console\Commands;

use Illuminate\Console\Command;

final class EmailWorkerCommand extends Command
{
    protected $signature = 'grupizo:email-worker {--once : Legacy option}';

    protected $description = 'Report that the retired email worker has no work to process.';

    public function handle(): int
    {
        $this->line('Email delivery has been retired.');

        return self::SUCCESS;
    }
}
