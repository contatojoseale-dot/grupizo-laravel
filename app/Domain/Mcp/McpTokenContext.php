<?php

declare(strict_types=1);

namespace App\Domain\Mcp;

use App\Support\LegacyConfig;
use DomainException;
use PDO;
use Psr\Http\Message\ServerRequestInterface;

final class McpTokenContext
{
    /** @param null|array<mixed> $tokenScopes */
    public function __construct(
        private int $userId,
        private int $authorizationId,
        private McpAuthorizationRepository $authorizations,
        private ?array $tokenScopes = null,
        private string $oauthClientId = '',
    ) {
    }

    public static function fromRequest(ServerRequestInterface $request, McpOAuthServerFactory $factory, PDO $pdo): self
    {
        $validated = $factory->resourceServer()->validateAuthenticatedRequest($request);
        $header = $request->getHeaderLine('Authorization');
        if (preg_match('/^Bearer ([A-Za-z0-9._~-]+)$/D', $header, $matches) !== 1) {
            throw new DomainException('Bearer token MCP inválido.');
        }
        $parts = explode('.', $matches[1]);
        $claims = count($parts) === 3 ? json_decode(base64_decode(strtr($parts[1], '-_', '+/'), true) ?: '', true, 16) : null;
        $audiences = is_array($claims) ? ($claims['aud'] ?? null) : null;
        $audiences = is_string($audiences) ? [$audiences] : $audiences;
        if (!is_array($claims) || !is_array($audiences)
            || !in_array(app(McpHttp::class)->resourceUrl(), $audiences, true)
            || ($claims['iss'] ?? null) !== LegacyConfig::appUrl()
            || ($audiences[0] ?? null) !== $validated->getAttribute('oauth_client_id')
            || ($claims['jti'] ?? null) !== $validated->getAttribute('oauth_access_token_id')
            || ($claims['sub'] ?? null) !== $validated->getAttribute('oauth_user_id')) {
            throw new DomainException('Token emitido para outro serviço.');
        }
        [$userId, $authorizationId] = app(McpOAuthIdentity::class)->parse((string) $validated->getAttribute('oauth_user_id'));
        $query = $pdo->prepare(
            'SELECT 1 FROM mcp_oauth_access_tokens AS t '
            . 'INNER JOIN mcp_authorizations AS a ON a.id = t.authorization_id '
            . 'WHERE t.id = :token_id AND a.id = :authorization_id AND a.user_id = :user_id '
            . 'AND a.oauth_client_id = :client_id AND a.revoked_at IS NULL LIMIT 1'
        );
        $query->execute([
            'token_id' => $validated->getAttribute('oauth_access_token_id'),
            'authorization_id' => $authorizationId,
            'user_id' => $userId,
            'client_id' => $validated->getAttribute('oauth_client_id'),
        ]);
        if ($query->fetchColumn() === false) {
            throw new DomainException('Token MCP não corresponde à autorização.');
        }
        $tokenScopes = $validated->getAttribute('oauth_scopes');
        if (!is_array($tokenScopes) || array_filter($tokenScopes, 'is_string') !== $tokenScopes) {
            throw new DomainException('Escopos do token MCP inválidos.');
        }
        return new self($userId, $authorizationId, new McpAuthorizationRepository($pdo), $tokenScopes, (string) $validated->getAttribute('oauth_client_id'));
    }

    public function userId(): int
    {
        return $this->userId;
    }
    public function authorizationId(): int
    {
        return $this->authorizationId;
    }
    public function oauthClientId(): string
    {
        return $this->oauthClientId;
    }

    public function hasScope(string $scope): bool
    {
        try {
            return $this->clientIds($scope) !== [];
        } catch (DomainException) {
            return false;
        }
    }

    /** @return list<int> */
    public function clientIds(string $scope): array
    {
        if ($this->tokenScopes !== null && !in_array($scope, $this->tokenScopes, true)) {
            throw new DomainException('Permissão ausente do token MCP.');
        }
        return $this->authorizations->authorizedClientIds($this->authorizationId, $this->userId, $scope);
    }

    public function requireClient(int $clientId, string $scope): void
    {
        if ($clientId < 1 || !in_array($clientId, $this->clientIds($scope), true)) {
            throw new DomainException('Cliente não autorizado para esta integração.');
        }
    }
}
