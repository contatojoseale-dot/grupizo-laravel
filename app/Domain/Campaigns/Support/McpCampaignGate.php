<?php

declare(strict_types=1);

namespace App\Domain\Campaigns\Support;

use App\Support\LegacyDb;
use DomainException;
use PDO;

/**
 * As verificações do MCP que o domínio de campanhas faz (antes McpTokenContext::requireClient,
 * McpAuthorizationRepository::authorizedClientIds e os hasBlockingIntent das ferramentas de agendamento).
 *
 * São só leituras das tabelas mcp_*; o servidor MCP em si é da Etapa 9, que pode trocar esta classe pela própria.
 */
final class McpCampaignGate
{
    public const SCOPE_CONFIGURE_COMMUNITIES = 'campaigns:communities:configure';
    public const SCOPE_CONFIGURE_WELCOME = 'campaigns:welcome:configure';
    public const SCOPE_CAMPAIGN_MODEL_EDIT = 'campaigns:model:edit';

    /**
     * A autorização MCP ainda vale para o cliente e o escopo; senão lança DomainException, como no original.
     *
     * @param list<string>|null $tokenScopes escopos do token, quando a chamada veio de um token
     */
    public function requireClient(int $userId, int $authorizationId, int $clientId, string $scope, ?array $tokenScopes = null): void
    {
        if ($tokenScopes !== null && !in_array($scope, $tokenScopes, true)) {
            throw new DomainException('Permissão ausente do token MCP.');
        }
        if ($clientId < 1 || !in_array($clientId, $this->authorizedClientIds($authorizationId, $userId, $scope), true)) {
            throw new DomainException('Cliente não autorizado para esta integração.');
        }
    }

    public function hasBlockingScheduleIntent(string $connectionId, string $jobId): bool
    {
        foreach (['mcp_schedule_edits', 'mcp_schedule_route_edits'] as $table) {
            $query = $this->pdo()->prepare("SELECT 1 FROM {$table} WHERE connection_id = :connection_id "
                . "AND connector_job_id = :job_id AND status IN ('pending','dispatching','uncertain') LIMIT 1");
            $query->execute(['connection_id' => $connectionId, 'job_id' => $jobId]);
            if ($query->fetchColumn() !== false) {
                return true;
            }
        }

        return false;
    }

    /** @return list<int> */
    private function authorizedClientIds(int $authorizationId, int $userId, string $scope): array
    {
        $grant = $this->pdo()->prepare(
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
        if (!is_array($scopes) || !in_array($scope, $scopes, true)) {
            throw new DomainException('Permissão MCP insuficiente.');
        }

        $clients = $this->pdo()->prepare(
            'SELECT ac.client_id FROM mcp_authorization_clients AS ac '
            . 'INNER JOIN effective_client_access AS eca ON eca.client_id = ac.client_id '
            . 'WHERE ac.authorization_id = :authorization_id AND eca.user_id = :user_id '
            . 'ORDER BY ac.client_id'
        );
        $clients->execute(['authorization_id' => $authorizationId, 'user_id' => $userId]);

        return array_map('intval', $clients->fetchAll(PDO::FETCH_COLUMN));
    }

    private function pdo(): PDO
    {
        return LegacyDb::pdo();
    }
}
