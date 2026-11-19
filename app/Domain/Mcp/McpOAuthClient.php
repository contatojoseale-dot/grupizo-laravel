<?php

declare(strict_types=1);

namespace App\Domain\Mcp;

use League\OAuth2\Server\Entities\ClientEntityInterface;

final class McpOAuthClient implements ClientEntityInterface
{
    /** @param list<string> $redirectUris */
    public function __construct(private string $id, private string $name, private array $redirectUris, private ?string $uri = null)
    {
    }

    public function getIdentifier(): string
    {
        return $this->id;
    }
    public function getName(): string
    {
        return $this->name;
    }
    /** Home page declared by the app (client_uri), already restricted to the app's own domain. */
    public function getUri(): ?string
    {
        return $this->uri;
    }
    /** @return list<string> */
    public function getRedirectUri(): array
    {
        return $this->redirectUris;
    }
    public function isConfidential(): bool
    {
        return false;
    }
}
