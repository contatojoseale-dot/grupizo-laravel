<?php

declare(strict_types=1);

namespace App\Domain\Mcp;

use DomainException;
use PDO;
use League\OAuth2\Server\Entities\AccessTokenEntityInterface;
use League\OAuth2\Server\Entities\ClientEntityInterface;
use League\OAuth2\Server\Repositories\AccessTokenRepositoryInterface;

final class McpOAuthAccessTokens implements AccessTokenRepositoryInterface
{
    public function __construct(private PDO $pdo)
    {
    }

    public function getNewToken(ClientEntityInterface $clientEntity, array $scopes, ?string $userIdentifier = null): AccessTokenEntityInterface
    {
        $token = app(McpOAuthAccessToken::class);
        $token->setClient($clientEntity);
        if ($userIdentifier !== null) {
            $token->setUserIdentifier($userIdentifier);
        }
        foreach ($scopes as $scope) {
            $token->addScope($scope);
        }
        return $token;
    }

    public function persistNewAccessToken(AccessTokenEntityInterface $accessTokenEntity): void
    {
        [$userId, $authorizationId] = app(McpOAuthIdentity::class)->parse((string) $accessTokenEntity->getUserIdentifier());
        $grant = $this->pdo->prepare(
            'SELECT 1 FROM mcp_authorizations WHERE id = :id AND user_id = :user_id '
            . 'AND oauth_client_id = :oauth_client_id AND revoked_at IS NULL LIMIT 1'
        );
        $grant->execute([
            'id' => $authorizationId,
            'user_id' => $userId,
            'oauth_client_id' => $accessTokenEntity->getClient()->getIdentifier(),
        ]);
        if ($grant->fetchColumn() === false) {
            throw new DomainException('Autorização MCP inválida para este aplicativo.');
        }
        $query = $this->pdo->prepare(
            'INSERT INTO mcp_oauth_access_tokens (id, authorization_id, expires_at) '
            . 'VALUES (:id, :authorization_id, :expires_at)'
        );
        $query->execute([
            'id' => $accessTokenEntity->getIdentifier(),
            'authorization_id' => $authorizationId,
            'expires_at' => $accessTokenEntity->getExpiryDateTime()->format('Y-m-d H:i:sP'),
        ]);
    }

    public function revokeAccessToken(string $tokenId): void
    {
        $query = $this->pdo->prepare('UPDATE mcp_oauth_access_tokens SET revoked_at = CURRENT_TIMESTAMP WHERE id = :id');
        $query->execute(['id' => $tokenId]);
    }

    public function isAccessTokenRevoked(string $tokenId): bool
    {
        $query = $this->pdo->prepare(
            'SELECT 1 FROM mcp_oauth_access_tokens AS t '
            . 'INNER JOIN mcp_authorizations AS a ON a.id = t.authorization_id '
            . 'INNER JOIN users AS u ON u.id = a.user_id '
            . 'WHERE t.id = :id AND t.revoked_at IS NULL AND t.expires_at > CURRENT_TIMESTAMP '
            . 'AND a.revoked_at IS NULL AND u.email_verified_at IS NOT NULL '
            . 'AND u.session_version = a.user_session_version LIMIT 1'
        );
        $query->execute(['id' => $tokenId]);
        return $query->fetchColumn() === false;
    }
}
