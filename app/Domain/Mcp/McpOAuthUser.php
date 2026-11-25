<?php

declare(strict_types=1);

namespace App\Domain\Mcp;

use League\OAuth2\Server\Entities\UserEntityInterface;

/** Identifica conjuntamente o usuário e o consentimento persistido. */
final class McpOAuthUser implements UserEntityInterface
{
    public function __construct(private int $userId, private int $authorizationId)
    {
    }
    public function getIdentifier(): string
    {
        return $this->userId . ':' . $this->authorizationId;
    }
}
