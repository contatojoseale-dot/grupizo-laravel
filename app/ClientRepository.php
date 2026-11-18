<?php

declare(strict_types=1);

final class ClientRepository
{
    /** @return list<array<string, mixed>> */
    public static function allForUser(int $userId): array
    {
        $statement = Database::connection()->prepare(
            'SELECT clients.*, COUNT(whatsapp_accounts.id) AS accounts_count '
            . 'FROM clients LEFT JOIN whatsapp_accounts ON whatsapp_accounts.client_id = clients.id '
            . 'INNER JOIN effective_client_access ON effective_client_access.client_id = clients.id '
            . 'WHERE effective_client_access.user_id = :user_id GROUP BY clients.id ORDER BY clients.created_at ASC'
        );
        $statement->execute(['user_id' => $userId]);
        return $statement->fetchAll();
    }

    /** @return array<string, mixed>|false */
    public static function findOwned(int $clientId, int $userId): array|false
    {
        $statement = Database::connection()->prepare(
            'SELECT clients.* FROM clients INNER JOIN effective_client_access ON effective_client_access.client_id = clients.id '
            . 'WHERE clients.id = :id AND effective_client_access.user_id = :user_id LIMIT 1'
        );
        $statement->execute(['id' => $clientId, 'user_id' => $userId]);
        return $statement->fetch();
    }

    public static function create(int $userId, string $name, string $plan): int
    {
        $membership = AccountRepository::membershipForUser($userId);
        if (!is_array($membership) || $membership['status'] !== 'active' || $membership['role'] !== 'owner') {
            throw new LogicException('Somente o proprietário pode adicionar clientes.');
        }
        $ownerUserId = (int) $membership['owner_user_id'];
        $pdo = Database::connection();
        $pdo->beginTransaction();
        try {
            if (Database::supportsForUpdate()) {
                $lock = $pdo->prepare('SELECT id FROM users WHERE id = :id FOR UPDATE');
                $lock->execute(['id' => $ownerUserId]);
            }

            $count = $pdo->prepare('SELECT COUNT(*) FROM clients WHERE user_id = :user_id');
            $count->execute(['user_id' => $ownerUserId]);
            $clientLimit = PlanRepository::effectiveLimitValue($plan, 'clients', (int) $membership['organization_id']);
            if ($clientLimit !== null && (int) $count->fetchColumn() >= $clientLimit) {
                throw new LogicException(
                    sprintf('O plano %s permite cadastrar até %d cliente%s.', Plan::label($plan), $clientLimit, $clientLimit === 1 ? '' : 's')
                );
            }

            $insert = $pdo->prepare('INSERT INTO clients (user_id, name) VALUES (:user_id, :name)');
            $insert->execute(['user_id' => $ownerUserId, 'name' => $name]);
            $clientId = (int) Database::lastInsertId($pdo);
            $pdo->commit();
            return $clientId;
        } catch (Throwable $exception) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $exception;
        }
    }

    public static function updateOwned(int $clientId, int $userId, string $name): bool
    {
        $membership = AccountRepository::membershipForUser($userId);
        if (!is_array($membership) || $membership['role'] !== 'owner' || $membership['status'] !== 'active') {
            throw new LogicException('Somente o proprietário pode editar clientes.');
        }
        $statement = Database::connection()->prepare(
            'UPDATE clients SET name = :name WHERE id = :id AND user_id = :user_id'
        );
        $statement->execute(['id' => $clientId, 'user_id' => (int) $membership['owner_user_id'], 'name' => $name]);
        return $statement->rowCount() <= 1;
    }

    public static function deleteOwned(int $clientId, int $userId): bool
    {
        $membership = AccountRepository::membershipForUser($userId);
        if (!is_array($membership) || $membership['role'] !== 'owner' || $membership['status'] !== 'active') {
            throw new LogicException('Somente o proprietário pode excluir clientes.');
        }
        $statement = Database::connection()->prepare('DELETE FROM clients WHERE id = :id AND user_id = :user_id');
        $statement->execute(['id' => $clientId, 'user_id' => (int) $membership['owner_user_id']]);
        return $statement->rowCount() === 1;
    }
}
