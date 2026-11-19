<?php

declare(strict_types=1);

namespace App\Domain\Mcp;

use LogicException;
use League\OAuth2\Server\Entities\RefreshTokenEntityInterface;
use League\OAuth2\Server\Repositories\RefreshTokenRepositoryInterface;

/** A primeira versão emite tokens curtos sem refresh token. */
final class McpOAuthNoRefreshTokens implements RefreshTokenRepositoryInterface
{
    public function getNewRefreshToken(): ?RefreshTokenEntityInterface
    {
        return null;
    }
    public function persistNewRefreshToken(RefreshTokenEntityInterface $refreshTokenEntity): void
    {
        throw new LogicException('Refresh tokens MCP não estão habilitados.');
    }
    public function revokeRefreshToken(string $tokenId): void
    {
    }
    public function isRefreshTokenRevoked(string $tokenId): bool
    {
        return true;
    }
}
