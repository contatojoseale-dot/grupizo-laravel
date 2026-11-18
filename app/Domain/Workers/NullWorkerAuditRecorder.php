<?php

declare(strict_types=1);

namespace App\Domain\Workers;

use App\Domain\Workers\Contracts\WorkerAuditRecorderInterface;

final class NullWorkerAuditRecorder implements WorkerAuditRecorderInterface
{
    /**
     * @param array<string, int|string|bool|null> $metadata
     */
    public function record(string $event, int $userId, array $metadata = []): void
    {
        // Default no-op adapter when centralized audit persistence is not bound.
    }
}
