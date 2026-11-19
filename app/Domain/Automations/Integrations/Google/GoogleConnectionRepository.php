<?php

declare(strict_types=1);

namespace App\Domain\Automations\Integrations\Google;

use App\Domain\Security\PersonalData;
use App\Support\LegacyDb;
use LogicException;

/** Persistência multi-tenant das credenciais Google. Tokens nunca saem deste serviço. */
final class GoogleConnectionRepository
{
    /** @return list<array<string,mixed>> */
    public function allOwned(int $clientId, int $userId): array
    {
        $statement = LegacyDb::connection()->prepare(
            'SELECT automation_google_connections.id, automation_google_connections.account_email, automation_google_connections.scopes, '
            . 'automation_google_connections.expires_at, automation_google_connections.updated_at '
            . 'FROM automation_google_connections INNER JOIN clients ON clients.id = automation_google_connections.client_id '
            . 'WHERE automation_google_connections.client_id = :client_id AND EXISTS (SELECT 1 FROM effective_client_access AS eca WHERE eca.client_id = clients.id AND eca.user_id = :user_id) ORDER BY automation_google_connections.id ASC'
        );
        $statement->execute(['client_id' => $clientId, 'user_id' => $userId]);
        return $statement->fetchAll();
    }

    /** @return array<string,mixed>|false */
    public function findForExecution(int $clientId, int $connectionId = 0): array|false
    {
        $sql = 'SELECT * FROM automation_google_connections WHERE client_id = :client_id';
        $parameters = ['client_id' => $clientId];
        if ($connectionId > 0) {
            $sql .= ' AND id = :id';
            $parameters['id'] = $connectionId;
        }
        $sql .= ' ORDER BY id ASC LIMIT 1';
        $statement = LegacyDb::connection()->prepare($sql);
        $statement->execute($parameters);
        return $statement->fetch();
    }

    /**
     * @param array<string,mixed> $tokens
     * @param array<mixed> $scopes
     */
    public function save(int $clientId, int $userId, string $email, array $tokens, array $scopes): int
    {
        $accessToken = trim((string) ($tokens['access_token'] ?? ''));
        if ($accessToken === '') {
            throw new LogicException('O Google não retornou uma credencial de acesso válida.');
        }
        $existing = $this->findForExecution($clientId);
        $refreshToken = trim((string) ($tokens['refresh_token'] ?? ''));
        $refreshEncrypted = $refreshToken !== ''
            ? app(PersonalData::class)->encrypt($refreshToken)
            : (is_array($existing) ? (string) ($existing['refresh_token_encrypted'] ?? '') : '');
        if ($refreshEncrypted === '') {
            throw new LogicException('O Google não retornou acesso offline. Remova o acesso no Google e conecte novamente.');
        }
        $expiresAt = gmdate('Y-m-d H:i:s', time() + max(60, (int) ($tokens['expires_in'] ?? 3600)));
        $parameters = [
            'client_id' => $clientId,
            'account_email' => mb_substr(trim($email), 0, 190),
            'access_token_encrypted' => app(PersonalData::class)->encrypt($accessToken),
            'refresh_token_encrypted' => $refreshEncrypted,
            'expires_at' => $expiresAt,
            'scopes' => implode(' ', array_values(array_unique($scopes))),
            'created_by' => $userId,
        ];
        $pdo = LegacyDb::connection();
        $statement = $pdo->prepare(
            'INSERT INTO automation_google_connections (client_id, account_email, access_token_encrypted, refresh_token_encrypted, expires_at, scopes, created_by) '
            . 'VALUES (:client_id, :account_email, :access_token_encrypted, :refresh_token_encrypted, :expires_at, :scopes, :created_by) '
            . 'ON CONFLICT(client_id) DO UPDATE SET account_email = excluded.account_email, access_token_encrypted = excluded.access_token_encrypted, '
            . 'refresh_token_encrypted = excluded.refresh_token_encrypted, expires_at = excluded.expires_at, scopes = excluded.scopes, created_by = excluded.created_by, updated_at = CURRENT_TIMESTAMP'
        );
        $statement->execute($parameters);
        $saved = $this->findForExecution($clientId);
        return is_array($saved) ? (int) $saved['id'] : 0;
    }

    public function updateAccessToken(int $id, int $clientId, string $accessToken, int $expiresIn): void
    {
        $statement = LegacyDb::connection()->prepare(
            'UPDATE automation_google_connections SET access_token_encrypted = :token, expires_at = :expires_at '
            . 'WHERE id = :id AND client_id = :client_id'
        );
        $statement->execute([
            'token' => app(PersonalData::class)->encrypt($accessToken),
            'expires_at' => gmdate('Y-m-d H:i:s', time() + max(60, $expiresIn)),
            'id' => $id,
            'client_id' => $clientId,
        ]);
    }

    public function deleteOwned(int $id, int $clientId, int $userId): bool
    {
        $statement = LegacyDb::connection()->prepare(
            'DELETE automation_google_connections FROM automation_google_connections INNER JOIN clients ON clients.id = automation_google_connections.client_id '
            . 'WHERE automation_google_connections.id = :id AND automation_google_connections.client_id = :client_id AND EXISTS (SELECT 1 FROM effective_client_access AS eca WHERE eca.client_id = clients.id AND eca.user_id = :user_id)'
        );
        $statement = LegacyDb::connection()->prepare(
            'DELETE FROM automation_google_connections WHERE id = :id AND client_id = :client_id '
            . 'AND EXISTS (SELECT 1 FROM clients WHERE clients.id = automation_google_connections.client_id AND EXISTS (SELECT 1 FROM effective_client_access AS eca WHERE eca.client_id = clients.id AND eca.user_id = :user_id))'
        );
        $statement->execute(['id' => $id, 'client_id' => $clientId, 'user_id' => $userId]);
        return $statement->rowCount() === 1;
    }
}
