<?php

declare(strict_types=1);

use League\OAuth2\Server\Entities\AccessTokenEntityInterface;
use League\OAuth2\Server\Entities\AuthCodeEntityInterface;
use League\OAuth2\Server\Entities\ClientEntityInterface;
use League\OAuth2\Server\Entities\RefreshTokenEntityInterface;
use League\OAuth2\Server\Entities\ScopeEntityInterface;
use League\OAuth2\Server\Repositories\AccessTokenRepositoryInterface;
use League\OAuth2\Server\Repositories\AuthCodeRepositoryInterface;
use League\OAuth2\Server\Repositories\RefreshTokenRepositoryInterface;
use League\OAuth2\Server\Repositories\ScopeRepositoryInterface;
use League\OAuth2\Server\Grant\AuthCodeGrant;
use League\OAuth2\Server\ResponseTypes\ResponseTypeInterface;
use Psr\Http\Message\ServerRequestInterface;

final class McpOAuthAuthCodes implements AuthCodeRepositoryInterface
{
    public function __construct(private PDO $pdo)
    {
    }

    public function getNewAuthCode(): AuthCodeEntityInterface
    {
        return new McpOAuthAuthCode();
    }

    public function persistNewAuthCode(AuthCodeEntityInterface $authCodeEntity): void
    {
        [, $authorizationId] = McpOAuthIdentity::parse((string) $authCodeEntity->getUserIdentifier());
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

/** Serializa a troca de um código para impedir dupla emissão concorrente. */
final class McpOAuthAuthCodeGrant extends AuthCodeGrant
{
    public function __construct(
        private PDO $pdo,
        AuthCodeRepositoryInterface $codes,
        RefreshTokenRepositoryInterface $refresh,
        DateInterval $ttl,
    ) {
        parent::__construct($codes, $refresh, $ttl);
    }

    public function respondToAccessTokenRequest(ServerRequestInterface $request, ResponseTypeInterface $responseType, DateInterval $accessTokenTTL): ResponseTypeInterface
    {
        $this->pdo->beginTransaction();
        try {
            $response = parent::respondToAccessTokenRequest($request, $responseType, $accessTokenTTL);
            $this->pdo->commit();
            return $response;
        } catch (Throwable $exception) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $exception;
        }
    }
}

final class McpOAuthAccessTokens implements AccessTokenRepositoryInterface
{
    public function __construct(private PDO $pdo)
    {
    }

    public function getNewToken(ClientEntityInterface $clientEntity, array $scopes, ?string $userIdentifier = null): AccessTokenEntityInterface
    {
        $token = new McpOAuthAccessToken();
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
        [$userId, $authorizationId] = McpOAuthIdentity::parse((string) $accessTokenEntity->getUserIdentifier());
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

final class McpOAuthScopes implements ScopeRepositoryInterface
{
    public function __construct(private PDO $pdo, private McpAuthorizationRepository $authorizations)
    {
    }

    public function getScopeEntityByIdentifier(string $identifier): ?ScopeEntityInterface
    {
        return in_array($identifier, McpScopes::available(), true) ? new McpOAuthScope($identifier) : null;
    }

    public function finalizeScopes(array $scopes, string $grantType, ClientEntityInterface $clientEntity, ?string $userIdentifier = null, ?string $authCodeId = null): array
    {
        if ($grantType !== 'authorization_code') {
            throw new DomainException('Tipo de concessão MCP não permitido.');
        }
        [$userId, $authorizationId] = McpOAuthIdentity::parse((string) $userIdentifier);
        $query = $this->pdo->prepare(
            'SELECT scopes_json FROM mcp_authorizations WHERE id = :id AND user_id = :user_id '
            . 'AND oauth_client_id = :oauth_client_id AND revoked_at IS NULL LIMIT 1'
        );
        $query->execute([
            'id' => $authorizationId,
            'user_id' => $userId,
            'oauth_client_id' => $clientEntity->getIdentifier(),
        ]);
        $allowedJson = $query->fetchColumn();
        if (!is_string($allowedJson)) {
            throw new DomainException('Concessão MCP revogada.');
        }
        if ($authCodeId !== null) {
            $code = $this->pdo->prepare(
                'SELECT 1 FROM mcp_oauth_auth_codes WHERE id = :id AND authorization_id = :authorization_id '
                . 'AND revoked_at IS NULL AND expires_at > CURRENT_TIMESTAMP LIMIT 1'
            );
            $code->execute(['id' => $authCodeId, 'authorization_id' => $authorizationId]);
            if ($code->fetchColumn() === false) {
                throw new DomainException('Código MCP inválido.');
            }
        }
        $allowed = json_decode($allowedJson, true, 8, JSON_THROW_ON_ERROR);
        if (!is_array($allowed) || $scopes === []) {
            throw new DomainException('Permissões MCP inválidas.');
        }
        foreach ($scopes as $scope) {
            if (!$scope instanceof ScopeEntityInterface || !in_array($scope->getIdentifier(), $allowed, true)) {
                throw new DomainException('Permissão MCP não consentida.');
            }
        }
        if ($this->authorizations->authorizedClientIds($authorizationId, $userId, $scopes[0]->getIdentifier()) === []) {
            throw new DomainException('Nenhum cliente MCP permanece autorizado.');
        }
        return $scopes;
    }
}

final class McpOAuthIdentity
{
    /** @return array{int,int} */
    public static function parse(string $subject): array
    {
        if (preg_match('/^([1-9][0-9]*):([1-9][0-9]*)$/D', $subject, $matches) !== 1) {
            throw new DomainException('Identidade MCP inválida.');
        }
        return [(int) $matches[1], (int) $matches[2]];
    }
}
