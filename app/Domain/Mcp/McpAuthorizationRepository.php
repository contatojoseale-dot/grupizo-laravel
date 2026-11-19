<?php

declare(strict_types=1);

namespace App\Domain\Mcp;

use App\Support\LegacyDb;
use DomainException;
use InvalidArgumentException;
use PDO;
use PDOException;
use Throwable;

/**
 * Autorizações MCP são independentes do OAuth do Google e sempre limitadas
 * à interseção entre clientes consentidos e acesso atual do usuário.
 */
final class McpAuthorizationRepository
{
    public function __construct(private PDO $pdo)
    {
    }

    /** @param list<int> $clientIds @param list<string> $scopes */
    /** client_uri saved with an authorization, or null (also when the column does not exist yet). */
    public function clientUri(int $authorizationId): ?string
    {
        try {
            $query = $this->pdo->prepare('SELECT client_uri FROM mcp_authorizations WHERE id = :id');
            $query->execute(['id' => $authorizationId]);
            $value = $query->fetchColumn();
            return is_string($value) && $value !== '' ? $value : null;
        } catch (PDOException) {
            return null;
        }
    }

    /**
     * @param array<mixed> $clientIds
     * @param array<mixed> $scopes
     */
    public function create(int $userId, string $oauthClientId, string $clientName, array $clientIds, array $scopes, ?string $clientUri = null): int
    {
        $scopes = app(McpScopes::class)->validate($scopes);
        $clientIds = array_values(array_unique(array_map('intval', $clientIds)));
        if ($userId < 1 || $clientIds === [] || min($clientIds) < 1 || $oauthClientId === '' || $clientName === '') {
            throw new InvalidArgumentException('Autorização MCP inválida.');
        }

        $this->pdo->beginTransaction();
        try {
            $user = $this->pdo->prepare('SELECT session_version FROM users WHERE id = :user_id AND email_verified_at IS NOT NULL');
            $user->execute(['user_id' => $userId]);
            $sessionVersion = $user->fetchColumn();
            if ($sessionVersion === false) {
                throw new DomainException('Usuário sem acesso MCP.');
            }

            $check = $this->pdo->prepare(
                'SELECT 1 FROM effective_client_access WHERE user_id = :user_id AND client_id = :client_id LIMIT 1'
            );
            foreach ($clientIds as $clientId) {
                $check->execute(['user_id' => $userId, 'client_id' => $clientId]);
                if ($check->fetchColumn() === false) {
                    throw new DomainException('Cliente não autorizado.');
                }
            }

            $values = [
                'user_id' => $userId,
                'session_version' => (int) $sessionVersion,
                'oauth_client_id' => $oauthClientId,
                'client_name' => mb_substr($clientName, 0, 200),
                'scopes_json' => json_encode($scopes, JSON_THROW_ON_ERROR),
            ];
            if ($clientUri !== null) {
                $values['client_uri'] = $clientUri;
            }
            $create = $this->pdo->prepare(
                'INSERT INTO mcp_authorizations (' . implode(', ', array_map(static fn (string $key): string => $key === 'session_version' ? 'user_session_version' : $key, array_keys($values))) . ') '
                . 'VALUES (:' . implode(', :', array_keys($values)) . ')'
            );
            $create->execute($values);
            $authorizationId = LegacyDb::lastInsertId($this->pdo);
            $grantClient = $this->pdo->prepare(
                'INSERT INTO mcp_authorization_clients (authorization_id, client_id) VALUES (:authorization_id, :client_id)'
            );
            foreach ($clientIds as $clientId) {
                $grantClient->execute(['authorization_id' => $authorizationId, 'client_id' => $clientId]);
            }
            $this->pdo->commit();
            return $authorizationId;
        } catch (Throwable $exception) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $exception;
        }
    }

    /** @return list<array<string,mixed>> */
    public function activeForUser(int $userId): array
    {
        $query = $this->pdo->prepare(
            'SELECT id, oauth_client_id, client_name, scopes_json, created_at FROM mcp_authorizations '
            . 'WHERE user_id = :user_id AND revoked_at IS NULL ORDER BY created_at DESC, id DESC'
        );
        $query->execute(['user_id' => $userId]);
        return $query->fetchAll();
    }

    public function revoke(int $authorizationId, int $userId): bool
    {
        $query = $this->pdo->prepare(
            'UPDATE mcp_authorizations SET revoked_at = CURRENT_TIMESTAMP '
            . 'WHERE id = :id AND user_id = :user_id AND revoked_at IS NULL'
        );
        $query->execute(['id' => $authorizationId, 'user_id' => $userId]);
        return $query->rowCount() === 1;
    }

    /**
     * Retorna somente clientes que o usuário ainda pode acessar. Escopo ou
     * revogação inválidos interrompem a requisição antes de qualquer consulta.
     *
     * @return list<int>
     */
    public function authorizedClientIds(int $authorizationId, int $userId, string $scope): array
    {
        $grant = $this->pdo->prepare(
            'SELECT a.scopes_json FROM mcp_authorizations AS a '
            . 'INNER JOIN users AS u ON u.id = a.user_id '
            . 'WHERE a.id = :authorization_id AND a.user_id = :user_id AND a.revoked_at IS NULL '
            . 'AND u.email_verified_at IS NOT NULL AND u.session_version = a.user_session_version LIMIT 1'
        );
        $grant->execute(['authorization_id' => $authorizationId, 'user_id' => $userId]);
        $scopesJson = $grant->fetchColumn();
        if (!is_string($scopesJson)) {
            throw new DomainException('Autorização MCP inexistente ou revogada.');
        }
        $scopes = json_decode($scopesJson, true, 8, JSON_THROW_ON_ERROR);
        if (!is_array($scopes) || !in_array($scope, $scopes, true) || !in_array($scope, app(McpScopes::class)->available(), true)) {
            throw new DomainException('Permissão MCP insuficiente.');
        }

        $clients = $this->pdo->prepare(
            'SELECT ac.client_id FROM mcp_authorization_clients AS ac '
            . 'INNER JOIN effective_client_access AS eca ON eca.client_id = ac.client_id '
            . 'WHERE ac.authorization_id = :authorization_id AND eca.user_id = :user_id '
            . 'ORDER BY ac.client_id'
        );
        $clients->execute(['authorization_id' => $authorizationId, 'user_id' => $userId]);
        return array_map('intval', $clients->fetchAll(PDO::FETCH_COLUMN));
    }
}
