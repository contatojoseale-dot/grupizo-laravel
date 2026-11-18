<?php

declare(strict_types=1);

namespace App\Domain\Workers\Contracts;

interface WorkerAuditRecorderInterface
{
    /**
     * @param array<string, int|string|bool|null> $metadata
     */
    public function record(string $event, int $userId, array $metadata = []): void;
}
