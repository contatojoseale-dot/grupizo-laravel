<?php

declare(strict_types=1);

namespace App\Domain\Workers\Exceptions;

use RuntimeException;

final class ExternalWorkerApiException extends RuntimeException
{
    public function __construct(
        private readonly int $statusCode,
        private readonly string $errorCode,
    ) {
        parent::__construct($errorCode, $statusCode);
    }

    public function statusCode(): int
    {
        return $this->statusCode;
    }

    public function errorCode(): string
    {
        return $this->errorCode;
    }

    /**
     * @return array{error: string}
     */
    public function responseBody(): array
    {
        return ['error' => $this->errorCode];
    }
}
