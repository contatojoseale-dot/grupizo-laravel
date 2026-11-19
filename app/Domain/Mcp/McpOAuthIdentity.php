<?php

declare(strict_types=1);

namespace App\Domain\Mcp;

use DomainException;

final class McpOAuthIdentity
{
    /** @return array{int,int} */
    public function parse(string $subject): array
    {
        if (preg_match('/^([1-9][0-9]*):([1-9][0-9]*)$/D', $subject, $matches) !== 1) {
            throw new DomainException('Identidade MCP inválida.');
        }
        return [(int) $matches[1], (int) $matches[2]];
    }
}
