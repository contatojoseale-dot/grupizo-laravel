<?php

declare(strict_types=1);

namespace App\Domain\WhatsApp;

use Illuminate\Database\DatabaseManager;
use InvalidArgumentException;
use PDO;

final class WhatsAppAccountRepository
{
    /** @var list<string> */
    public const STATUSES = ['registered', 'connecting', 'awaiting_qr', 'connected', 'disconnected'];

    public function __construct(
        private readonly DatabaseManager $db,
    ) {
    }

    public function registerNumber(
        int $clientId,
        string $connectionId,
        string $displayName,
        string $phoneNumber,
        string $plan = '',
    ): int {
        return $this->db->connection()->transaction(function () use ($clientId, $connectionId, $displayName, $phoneNumber): int {
            $connection = $this->db->connection();
            if ($connection->getDriverName() === 'pgsql') {
                $lock = $connection->getPdo()->prepare('SELECT id FROM clients WHERE id = :id FOR UPDATE');
                $lock->execute(['id' => $clientId]);
            }

            return (int) $connection->table('whatsapp_accounts')->insertGetId([
                'client_id' => $clientId,
                'connection_id' => $connectionId,
                'display_name' => $displayName,
                'phone_number' => $phoneNumber,
                'connection_status' => 'registered',
            ]);
        });
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function allForUser(int $userId): array
    {
        $statement = $this->pdo()->prepare(
            'SELECT whatsapp_accounts.*, clients.name AS client_name FROM whatsapp_accounts '
            . 'INNER JOIN clients ON clients.id = whatsapp_accounts.client_id '
            . 'WHERE EXISTS (SELECT 1 FROM effective_client_access AS eca WHERE eca.client_id = clients.id AND eca.user_id = :user_id) '
            . 'ORDER BY whatsapp_accounts.created_at DESC'
        );
        $statement->execute(['user_id' => $userId]);

        /** @var list<array<string, mixed>> $rows */
        $rows = $statement->fetchAll(PDO::FETCH_ASSOC);

        return $rows;
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function allForClientOwned(int $clientId, int $userId): array
    {
        $statement = $this->pdo()->prepare(
            'SELECT whatsapp_accounts.*, clients.name AS client_name FROM whatsapp_accounts '
            . 'INNER JOIN clients ON clients.id = whatsapp_accounts.client_id '
            . 'WHERE whatsapp_accounts.client_id = :client_id '
            . 'AND EXISTS (SELECT 1 FROM effective_client_access AS eca WHERE eca.client_id = clients.id AND eca.user_id = :user_id) '
            . 'ORDER BY whatsapp_accounts.created_at DESC'
        );
        $statement->execute(['client_id' => $clientId, 'user_id' => $userId]);

        /** @var list<array<string, mixed>> $rows */
        $rows = $statement->fetchAll(PDO::FETCH_ASSOC);

        return $rows;
    }

    /**
     * @return array<int, array{community_count: int, campaign_count: int, message_count: int}>
     */
    public function usageStatsForClientOwned(int $clientId, int $userId): array
    {
        $statement = $this->pdo()->prepare(
            'SELECT whatsapp_accounts.id, '
            . '(SELECT COUNT(DISTINCT campaign_whatsapp_accounts.campaign_id) '
            . 'FROM campaign_whatsapp_accounts '
            . 'INNER JOIN campaigns ON campaigns.id = campaign_whatsapp_accounts.campaign_id '
            . 'WHERE campaign_whatsapp_accounts.whatsapp_account_id = whatsapp_accounts.id '
            . "AND campaign_whatsapp_accounts.provisioning_status = 'active' "
            . 'AND campaigns.client_id = whatsapp_accounts.client_id) AS campaign_count, '
            . '(SELECT COUNT(DISTINCT campaign_community_instances.id) '
            . 'FROM campaign_whatsapp_accounts '
            . 'INNER JOIN campaigns ON campaigns.id = campaign_whatsapp_accounts.campaign_id '
            . 'INNER JOIN campaign_community_instances ON campaign_community_instances.campaign_id = campaigns.id '
            . 'WHERE campaign_whatsapp_accounts.whatsapp_account_id = whatsapp_accounts.id '
            . "AND campaign_whatsapp_accounts.provisioning_status = 'active' "
            . "AND campaign_community_instances.status IN ('creating', 'active', 'full') "
            . 'AND campaigns.client_id = whatsapp_accounts.client_id) AS community_count, '
            . '(SELECT COUNT(*) '
            . 'FROM campaign_broadcast_targets '
            . 'INNER JOIN campaign_broadcasts ON campaign_broadcasts.id = campaign_broadcast_targets.broadcast_id '
            . 'INNER JOIN campaigns ON campaigns.id = campaign_broadcasts.campaign_id '
            . "WHERE campaign_broadcast_targets.status = 'sent' "
            . 'AND COALESCE(campaign_broadcast_targets.whatsapp_account_id, campaign_broadcasts.whatsapp_account_id, campaigns.whatsapp_account_id) = whatsapp_accounts.id '
            . 'AND campaigns.client_id = whatsapp_accounts.client_id) AS message_count '
            . 'FROM whatsapp_accounts '
            . 'INNER JOIN clients ON clients.id = whatsapp_accounts.client_id '
            . 'WHERE whatsapp_accounts.client_id = :client_id '
            . 'AND EXISTS (SELECT 1 FROM effective_client_access AS eca WHERE eca.client_id = clients.id AND eca.user_id = :user_id)'
        );
        $statement->execute(['client_id' => $clientId, 'user_id' => $userId]);

        /** @var list<array<string, mixed>> $rows */
        $rows = $statement->fetchAll(PDO::FETCH_ASSOC);

        $stats = [];
        foreach ($rows as $row) {
            $stats[(int) $row['id']] = [
                'community_count' => (int) $row['community_count'],
                'campaign_count' => (int) $row['campaign_count'],
                'message_count' => (int) $row['message_count'],
            ];
        }

        return $stats;
    }

    /**
     * @return array<string, mixed>|null
     */
    public function findOwned(int $accountId, int $userId): ?array
    {
        $statement = $this->pdo()->prepare(
            'SELECT whatsapp_accounts.*, clients.name AS client_name FROM whatsapp_accounts '
            . 'INNER JOIN clients ON clients.id = whatsapp_accounts.client_id '
            . 'WHERE whatsapp_accounts.id = :account_id '
            . 'AND EXISTS (SELECT 1 FROM effective_client_access AS eca WHERE eca.client_id = clients.id AND eca.user_id = :user_id) '
            . 'LIMIT 1'
        );
        $statement->execute(['account_id' => $accountId, 'user_id' => $userId]);

        /** @var array<string, mixed>|false $row */
        $row = $statement->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? $row : null;
    }

    /**
     * @return array<string, mixed>|null
     */
    public function findOwnedByConnectionId(string $connectionId, int $userId): ?array
    {
        $statement = $this->pdo()->prepare(
            'SELECT whatsapp_accounts.*, clients.name AS client_name FROM whatsapp_accounts '
            . 'INNER JOIN clients ON clients.id = whatsapp_accounts.client_id '
            . 'WHERE whatsapp_accounts.connection_id = :connection_id '
            . 'AND EXISTS (SELECT 1 FROM effective_client_access AS eca WHERE eca.client_id = clients.id AND eca.user_id = :user_id) '
            . 'LIMIT 1'
        );
        $statement->execute(['connection_id' => $connectionId, 'user_id' => $userId]);

        /** @var array<string, mixed>|false $row */
        $row = $statement->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? $row : null;
    }

    /**
     * @param list<string> $connectionIds
     * @return list<array<string, mixed>>
     */
    public function findOwnedForClientByConnectionIds(int $clientId, int $userId, array $connectionIds): array
    {
        if ($connectionIds === []) {
            return [];
        }

        $placeholders = implode(', ', array_fill(0, count($connectionIds), '?'));
        $statement = $this->pdo()->prepare(
            'SELECT whatsapp_accounts.*, clients.name AS client_name FROM whatsapp_accounts '
            . 'INNER JOIN clients ON clients.id = whatsapp_accounts.client_id '
            . 'WHERE whatsapp_accounts.client_id = ? '
            . 'AND EXISTS (SELECT 1 FROM effective_client_access AS eca WHERE eca.client_id = clients.id AND eca.user_id = ?) '
            . 'AND whatsapp_accounts.connection_id IN (' . $placeholders . ')'
        );
        $statement->execute([$clientId, $userId, ...array_values($connectionIds)]);

        /** @var list<array<string, mixed>> $rows */
        $rows = $statement->fetchAll(PDO::FETCH_ASSOC);

        return $rows;
    }

    public function updateStatus(
        int $accountId,
        string $status,
        ?string $phoneNumber = null,
        string $source = 'connector',
        ?string $errorSummary = null,
    ): void {
        if (!in_array($status, self::STATUSES, true)) {
            throw new InvalidArgumentException('Invalid WhatsApp connection status.');
        }

        $nowSql = $this->db->connection()->getDriverName() === 'pgsql'
            ? 'CURRENT_TIMESTAMP'
            : "datetime('now')";

        $statement = $this->pdo()->prepare(
            'UPDATE whatsapp_accounts SET connection_status = :status, '
            . 'phone_number = COALESCE(:phone_number, phone_number), '
            . "connected_at = CASE WHEN :status_for_connected = 'connected' THEN COALESCE(connected_at, {$nowSql}) ELSE connected_at END, "
            . "updated_at = {$nowSql} "
            . 'WHERE id = :id'
        );
        $statement->execute([
            'id' => $accountId,
            'status' => $status,
            'status_for_connected' => $status,
            'phone_number' => $phoneNumber,
        ]);
    }

    public function phoneExistsForClientExceptConnection(
        int $clientId,
        string $phoneNumber,
        string $connectionId,
    ): bool {
        $statement = $this->pdo()->prepare(
            'SELECT 1 FROM whatsapp_accounts WHERE client_id = :client_id AND phone_number = :phone_number '
            . 'AND connection_id <> :connection_id LIMIT 1'
        );
        $statement->execute([
            'client_id' => $clientId,
            'phone_number' => $phoneNumber,
            'connection_id' => $connectionId,
        ]);

        return $statement->fetchColumn() !== false;
    }

    public function updateOwnedByConnectionId(
        string $connectionId,
        int $userId,
        string $displayName,
        string $phoneNumber,
        bool $resetConnection = false,
    ): bool {
        $account = $this->findOwnedByConnectionId($connectionId, $userId);
        if ($account === null) {
            return false;
        }

        $query = 'UPDATE whatsapp_accounts SET display_name = :display_name, phone_number = :phone_number';
        $parameters = [
            'id' => $account['id'],
            'display_name' => $displayName,
            'phone_number' => $phoneNumber,
        ];

        if ($resetConnection) {
            $query .= ', connection_status = :connection_status, connected_at = NULL';
            $parameters['connection_status'] = 'registered';
        }

        $query .= ' WHERE id = :id';
        $statement = $this->pdo()->prepare($query);
        $statement->execute($parameters);

        return true;
    }

    public function deleteOwnedByConnectionId(string $connectionId, int $userId): bool
    {
        $account = $this->findOwnedByConnectionId($connectionId, $userId);
        if ($account === null) {
            return false;
        }

        $statement = $this->pdo()->prepare('DELETE FROM whatsapp_accounts WHERE id = :id');
        $statement->execute(['id' => $account['id']]);

        return $statement->rowCount() === 1;
    }

    private function pdo(): PDO
    {
        return $this->db->connection()->getPdo();
    }
}
