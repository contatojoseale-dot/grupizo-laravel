<?php

declare(strict_types=1);

namespace App\Domain\Mcp;

use PDO;
use League\OAuth2\Server\Entities\AuthCodeEntityInterface;
use League\OAuth2\Server\Repositories\AuthCodeRepositoryInterface;

final class McpOAuthAuthCodes implements AuthCodeRepositoryInterface
{
    public function __construct(private PDO $pdo)
    {
    }

    public function getNewAuthCode(): AuthCodeEntityInterface
    {
        return app(McpOAuthAuthCode::class);
    }

    public function persistNewAuthCode(AuthCodeEntityInterface $authCodeEntity): void
    {
        [, $authorizationId] = app(McpOAuthIdentity::class)->parse((string) $authCodeEntity->getUserIdentifier());
        $query = $this->pdo->prepare(
            'INSERT INTO mcp_oauth_auth_codes (id, authorization_id, expires_at) VALUES (:id, :authorization_id, :expires_at)'
        );
        $query->execute([
            'id' => $authCodeEntity->getIdentifier(),
            'authorization_id' => $authorizationId,
            'expires_at' => $authCodeEntity->getExpiryDateTime()->format('Y-m-d H:i:sP'),
        ]);
    }

    public function revokeAuthCode(string $codeId): void
    {
        $query = $this->pdo->prepare('UPDATE mcp_oauth_auth_codes SET revoked_at = CURRENT_TIMESTAMP WHERE id = :id');
        $query->execute(['id' => $codeId]);
    }

    public function isAuthCodeRevoked(string $codeId): bool
    {
        $sql =
            'SELECT 1 FROM mcp_oauth_auth_codes AS c '
            . 'INNER JOIN mcp_authorizations AS a ON a.id = c.authorization_id '
            . 'INNER JOIN users AS u ON u.id = a.user_id '
            . 'WHERE c.id = :id AND c.revoked_at IS NULL AND c.expires_at > CURRENT_TIMESTAMP '
            . 'AND a.revoked_at IS NULL AND u.email_verified_at IS NOT NULL '
            . 'AND u.session_version = a.user_session_version LIMIT 1';
        if ($this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'pgsql') {
            $sql .= ' FOR UPDATE OF c';
        }
        $query = $this->pdo->prepare($sql);
        $query->execute(['id' => $codeId]);
        return $query->fetchColumn() === false;
    }
}
