<?php

declare(strict_types=1);

namespace App\Domain\Automations\WorkflowEngine;

use LogicException;

/** Erro seguro e serializável gerado ao resolver dados de uma execução. */
final class ExpressionResolutionException extends LogicException
{
    /** @param array<string,mixed> $details */
    public function __construct(string $message, private readonly array $details = [])
    {
        parent::__construct($message);
    }

    /** @return array<string,mixed> */
    public function details(): array
    {
        return ['code' => 'EXPRESSION_RESOLUTION_ERROR', 'message' => $this->getMessage()] + $this->details;
    }
}
