<?php

declare(strict_types=1);

namespace App\Domain\Mcp;

use League\OAuth2\Server\Entities\ScopeEntityInterface;
use League\OAuth2\Server\Entities\Traits\ScopeTrait;

final class McpOAuthScope implements ScopeEntityInterface
{
    use ScopeTrait;

    public function __construct(private string $id)
    {
    }
    public function getIdentifier(): string
    {
        return $this->id;
    }
}
