<?php

declare(strict_types=1);

namespace App\Domain\Mcp;

use DomainException;
use PDO;
use League\OAuth2\Server\Entities\ClientEntityInterface;
use League\OAuth2\Server\Entities\ScopeEntityInterface;
use League\OAuth2\Server\Repositories\ScopeRepositoryInterface;

final class McpOAuthScopes implements ScopeRepositoryInterface
{
    public function __construct(private PDO $pdo, private McpAuthorizationRepository $authorizations)
    {
    }

    public function getScopeEntityByIdentifier(string $identifier): ?ScopeEntityInterface
    {
        return in_array($identifier, app(McpScopes::class)->available(), true) ? new McpOAuthScope($identifier) : null;
    }

    public function finalizeScopes(array $scopes, string $grantType, ClientEntityInterface $clientEntity, ?string $userIdentifier = null, ?string $authCodeId = null): array
    {
        if ($grantType !== 'authorization_code') {
            throw new DomainException('Tipo de concessão MCP não permitido.');
        }
        [$userId, $authorizationId] = app(McpOAuthIdentity::class)->parse((string) $userIdentifier);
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
