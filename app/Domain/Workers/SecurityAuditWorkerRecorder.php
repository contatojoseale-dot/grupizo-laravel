<?php

declare(strict_types=1);

namespace App\Domain\Workers;

use App\Domain\Security\AppKeyResolver;
use App\Domain\Security\AuditLogger;
use App\Domain\Security\RequestFingerprint;
use App\Domain\Workers\Contracts\WorkerAuditRecorderInterface;

final class SecurityAuditWorkerRecorder implements WorkerAuditRecorderInterface
{
    public function __construct(
        private readonly AuditLogger $audit = new AuditLogger(new RequestFingerprint(new AppKeyResolver())),
    ) {
    }

    /**
     * @param array<string, int|string|bool|null> $metadata
     */
    public function record(string $event, int $userId, array $metadata = []): void
    {
        $this->audit->record($event, $userId, $metadata);
    }
}
