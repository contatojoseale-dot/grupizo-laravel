<?php

declare(strict_types=1);

final class WhatsAppAccountRepository
{
    private const STATUSES = ['registered', 'connecting', 'awaiting_qr', 'connected', 'disconnected'];
    private static ?bool $broadcastTargetSenderColumnExists = null;

    public static function registerNumber(int $clientId, string $connectionId, string $displayName, string $phoneNumber, string $plan): int
    {
        $pdo = Database::connection();
        $pdo->beginTransaction();
        try {
            if (Database::supportsForUpdate()) {
                $lock = $pdo->prepare('SELECT id FROM clients WHERE id = :id FOR UPDATE');
                $lock->execute(['id' => $clientId]);
            }

            $count = $pdo->prepare(
                'SELECT COUNT(*) FROM whatsapp_accounts '
                . 'INNER JOIN clients AS account_clients ON account_clients.id = whatsapp_accounts.client_id '
                . 'WHERE account_clients.user_id = (SELECT owner_client.user_id FROM clients AS owner_client WHERE owner_client.id = :client_id)'
            );
            $count->execute(['client_id' => $clientId]);
            $organization = $pdo->prepare('SELECT organizations.id FROM clients INNER JOIN organizations ON organizations.owner_user_id = clients.user_id WHERE clients.id = :client_id LIMIT 1');
            $organization->execute(['client_id' => $clientId]);
            $organizationId = (int) $organization->fetchColumn();
            $numberLimit = $organizationId > 0
                ? PlanRepository::effectiveLimitValue($plan, 'whatsapp_numbers', $organizationId)
                : PlanRepository::limitValue($plan, 'whatsapp_numbers');
            if ($numberLimit !== null && (int) $count->fetchColumn() >= $numberLimit) {
                throw new LogicException(
                    sprintf('O plano %s permite cadastrar até %d número%s do WhatsApp.', Plan::label($plan), $numberLimit, $numberLimit === 1 ? '' : 's')
                );
            }

            $statement = $pdo->prepare(
                'INSERT INTO whatsapp_accounts (client_id, connection_id, display_name, phone_number, connection_status) '
                . 'VALUES (:client_id, :connection_id, :display_name, :phone_number, :connection_status)'
            );
            $statement->execute([
                'client_id' => $clientId,
                'connection_id' => $connectionId,
                'display_name' => $displayName,
                'phone_number' => $phoneNumber,
                'connection_status' => 'registered',
            ]);
            $accountId = (int) Database::lastInsertId($pdo);
            $pdo->commit();
            return $accountId;
        } catch (Throwable $exception) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $exception;
        }
    }

    /** @return list<array<string, mixed>> */
    public static function allForUser(int $userId): array
    {
        $statement = Database::connection()->prepare(
            'SELECT whatsapp_accounts.*, clients.name AS client_name FROM whatsapp_accounts '
            . 'INNER JOIN clients ON clients.id = whatsapp_accounts.client_id '
            . 'WHERE EXISTS (SELECT 1 FROM effective_client_access AS eca WHERE eca.client_id = clients.id AND eca.user_id = :user_id) ORDER BY whatsapp_accounts.created_at DESC'
        );
        $statement->execute(['user_id' => $userId]);
        return $statement->fetchAll();
    }

    /** @return list<array<string, mixed>> */
    public static function allForClientOwned(int $clientId, int $userId): array
    {
        $statement = Database::connection()->prepare(
            'SELECT whatsapp_accounts.*, clients.name AS client_name FROM whatsapp_accounts '
            . 'INNER JOIN clients ON clients.id = whatsapp_accounts.client_id '
            . 'WHERE whatsapp_accounts.client_id = :client_id AND EXISTS (SELECT 1 FROM effective_client_access AS eca WHERE eca.client_id = clients.id AND eca.user_id = :user_id) '
            . 'ORDER BY whatsapp_accounts.created_at DESC'
        );
        $statement->execute(['client_id' => $clientId, 'user_id' => $userId]);
        return $statement->fetchAll();
    }

    /**
     * @return array<int, array{community_count: int, campaign_count: int, message_count: int}>
     */
    public static function usageStatsForClientOwned(int $clientId, int $userId): array
    {
        $messageSenderExpression = self::broadcastTargetSenderColumnExists()
            ? 'COALESCE(campaign_broadcast_targets.whatsapp_account_id, campaign_broadcasts.whatsapp_account_id, campaigns.whatsapp_account_id)'
            : 'COALESCE(campaign_broadcasts.whatsapp_account_id, campaigns.whatsapp_account_id)';
        $statement = Database::connection()->prepare(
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
            . 'AND ' . $messageSenderExpression . ' = whatsapp_accounts.id '
            . 'AND campaigns.client_id = whatsapp_accounts.client_id) AS message_count '
            . 'FROM whatsapp_accounts '
            . 'INNER JOIN clients ON clients.id = whatsapp_accounts.client_id '
            . 'WHERE whatsapp_accounts.client_id = :client_id '
            . 'AND EXISTS (SELECT 1 FROM effective_client_access AS eca WHERE eca.client_id = clients.id AND eca.user_id = :user_id)'
        );
        $statement->execute(['client_id' => $clientId, 'user_id' => $userId]);

        $stats = [];
        foreach ($statement->fetchAll() as $row) {
            $stats[(int) $row['id']] = [
                'community_count' => (int) $row['community_count'],
                'campaign_count' => (int) $row['campaign_count'],
                'message_count' => (int) $row['message_count'],
            ];
        }

        return $stats;
    }

    private static function broadcastTargetSenderColumnExists(): bool
    {
        if (self::$broadcastTargetSenderColumnExists !== null) {
            return self::$broadcastTargetSenderColumnExists;
        }

        $pdo = Database::connection();
        try {
            if (Database::isMySql()) {
                $statement = $pdo->query(
                    "SELECT 1 FROM information_schema.columns WHERE table_schema = DATABASE() "
                    . "AND table_name = 'campaign_broadcast_targets' AND column_name = 'whatsapp_account_id' LIMIT 1"
                );
                return self::$broadcastTargetSenderColumnExists = $statement->fetchColumn() !== false;
            }
            if (Database::isPostgreSql()) {
                $statement = $pdo->query(
                    "SELECT 1 FROM information_schema.columns WHERE table_schema = current_schema() "
                    . "AND table_name = 'campaign_broadcast_targets' AND column_name = 'whatsapp_account_id' LIMIT 1"
                );
                return self::$broadcastTargetSenderColumnExists = $statement->fetchColumn() !== false;
            }

            $columns = $pdo->query('PRAGMA table_info(campaign_broadcast_targets)');
            foreach ($columns->fetchAll() as $column) {
                if (($column['name'] ?? null) === 'whatsapp_account_id') {
                    return self::$broadcastTargetSenderColumnExists = true;
                }
            }
        } catch (Throwable) {
            // Older installations can still report historical messages through the broadcast sender.
        }

        return self::$broadcastTargetSenderColumnExists = false;
    }

    /** @return array<string, mixed>|false */
    public static function findOwned(int $accountId, int $userId): array|false
    {
        $statement = Database::connection()->prepare(
            'SELECT whatsapp_accounts.*, clients.name AS client_name FROM whatsapp_accounts '
            . 'INNER JOIN clients ON clients.id = whatsapp_accounts.client_id '
            . 'WHERE whatsapp_accounts.id = :account_id AND EXISTS (SELECT 1 FROM effective_client_access AS eca WHERE eca.client_id = clients.id AND eca.user_id = :user_id) LIMIT 1'
        );
        $statement->execute(['account_id' => $accountId, 'user_id' => $userId]);
        return $statement->fetch();
    }

    /** @return array<string, mixed>|false */
    public static function findOwnedByConnectionId(string $connectionId, int $userId): array|false
    {
        $statement = Database::connection()->prepare(
            'SELECT whatsapp_accounts.*, clients.name AS client_name FROM whatsapp_accounts '
            . 'INNER JOIN clients ON clients.id = whatsapp_accounts.client_id '
            . 'WHERE whatsapp_accounts.connection_id = :connection_id AND EXISTS (SELECT 1 FROM effective_client_access AS eca WHERE eca.client_id = clients.id AND eca.user_id = :user_id) LIMIT 1'
        );
        $statement->execute(['connection_id' => $connectionId, 'user_id' => $userId]);
        return $statement->fetch();
    }

    /** @param list<string> $connectionIds @return list<array<string, mixed>> */
    public static function findOwnedForClientByConnectionIds(int $clientId, int $userId, array $connectionIds): array
    {
        if ($connectionIds === []) {
            return [];
        }

        $placeholders = implode(', ', array_fill(0, count($connectionIds), '?'));
        $statement = Database::connection()->prepare(
            'SELECT whatsapp_accounts.*, clients.name AS client_name FROM whatsapp_accounts '
            . 'INNER JOIN clients ON clients.id = whatsapp_accounts.client_id '
            . 'WHERE whatsapp_accounts.client_id = ? AND EXISTS (SELECT 1 FROM effective_client_access AS eca WHERE eca.client_id = clients.id AND eca.user_id = ?) '
            . 'AND whatsapp_accounts.connection_id IN (' . $placeholders . ')'
        );
        $statement->execute([$clientId, $userId, ...$connectionIds]);
        return $statement->fetchAll();
    }

    public static function updateStatus(int $accountId, string $status, ?string $phoneNumber = null, string $source = 'connector', ?string $errorSummary = null): void
    {
        if (!in_array($status, self::STATUSES, true)) {
            throw new InvalidArgumentException('Invalid WhatsApp connection status.');
        }

        $pdo = Database::connection();
        $connectedAt = match (Database::driver()) {
            'mysql' => 'UTC_TIMESTAMP()',
            'pgsql' => 'CURRENT_TIMESTAMP',
            default => "datetime('now')",
        };
        $updatedAt = $connectedAt;
        $statement = $pdo->prepare(
            'UPDATE whatsapp_accounts SET connection_status = :status, phone_number = COALESCE(:phone_number, phone_number), '
            . 'connected_at = CASE WHEN :status_for_connected = \'connected\' THEN COALESCE(connected_at, ' . $connectedAt . ') ELSE connected_at END, '
            . 'updated_at = ' . $updatedAt . ' '
            . 'WHERE id = :id'
        );
        $statement->execute(['id' => $accountId, 'status' => $status, 'status_for_connected' => $status, 'phone_number' => $phoneNumber]);
    }

    public static function phoneExistsForClientExceptConnection(int $clientId, string $phoneNumber, string $connectionId): bool
    {
        $statement = Database::connection()->prepare(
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

    public static function updateOwnedByConnectionId(string $connectionId, int $userId, string $displayName, string $phoneNumber, bool $resetConnection = false): bool
    {
        $account = self::findOwnedByConnectionId($connectionId, $userId);
        if (!$account) {
            return false;
        }

        $query = 'UPDATE whatsapp_accounts SET display_name = :display_name, phone_number = :phone_number';
        if ($resetConnection) {
            $query .= ', connection_status = :connection_status, connected_at = NULL';
        }
        $query .= ' WHERE id = :id';
        $statement = Database::connection()->prepare($query);
        $parameters = [
            'id' => $account['id'],
            'display_name' => $displayName,
            'phone_number' => $phoneNumber,
        ];
        if ($resetConnection) {
            $parameters['connection_status'] = 'registered';
        }
        $statement->execute($parameters);
        return true;
    }

    public static function deleteOwnedByConnectionId(string $connectionId, int $userId): bool
    {
        $account = self::findOwnedByConnectionId($connectionId, $userId);
        if (!$account) {
            return false;
        }

        $statement = Database::connection()->prepare('DELETE FROM whatsapp_accounts WHERE id = :id');
        $statement->execute(['id' => $account['id']]);
        return $statement->rowCount() === 1;
    }
}
