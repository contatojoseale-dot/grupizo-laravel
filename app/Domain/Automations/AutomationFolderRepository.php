<?php

declare(strict_types=1);

namespace App\Domain\Automations;

use App\Domain\Clients\ClientService;
use App\Support\LegacyDb;
use LogicException;
use PDO;
use Throwable;

/** Organiza as automações do cliente sem interferir na execução dos fluxos. */
final class AutomationFolderRepository
{
    /** @return list<array<string,mixed>> */
    public function allForClient(int $clientId, int $userId): array
    {
        $this->assertClientOwned($clientId, $userId);
        $statement = LegacyDb::connection()->prepare(
            'SELECT automation_folders.*, COUNT(automations.id) AS automation_count '
            . 'FROM automation_folders '
            . 'LEFT JOIN automations ON automations.folder_id = automation_folders.id AND automations.client_id = automation_folders.client_id '
            . 'WHERE automation_folders.client_id = :client_id '
            . 'GROUP BY automation_folders.id ORDER BY automation_folders.name ASC, automation_folders.id ASC'
        );
        $statement->execute(['client_id' => $clientId]);
        return $statement->fetchAll();
    }

    /** @return array<string,mixed>|false */
    public function findOwned(int $folderId, int $clientId, int $userId): array|false
    {
        $statement = LegacyDb::connection()->prepare(
            'SELECT automation_folders.* FROM automation_folders '
            . 'INNER JOIN clients ON clients.id = automation_folders.client_id '
            . 'WHERE automation_folders.id = :folder_id AND automation_folders.client_id = :client_id '
            . 'AND EXISTS (SELECT 1 FROM effective_client_access AS eca WHERE eca.client_id = clients.id AND eca.user_id = :user_id) LIMIT 1'
        );
        $statement->execute(['folder_id' => $folderId, 'client_id' => $clientId, 'user_id' => $userId]);
        return $statement->fetch();
    }

    public function create(int $clientId, int $userId, string $name): int
    {
        $this->assertClientOwned($clientId, $userId);
        $name = $this->normalizeName($name);
        $this->assertUniqueName($clientId, $name);
        $statement = LegacyDb::connection()->prepare(
            'INSERT INTO automation_folders (client_id, name, created_by) VALUES (:client_id, :name, :created_by)'
        );
        $statement->execute(['client_id' => $clientId, 'name' => $name, 'created_by' => $userId]);
        return (int) LegacyDb::lastInsertId();
    }

    public function rename(int $folderId, int $clientId, int $userId, string $name): bool
    {
        if (!is_array($this->findOwned($folderId, $clientId, $userId))) {
            return false;
        }
        $name = $this->normalizeName($name);
        $this->assertUniqueName($clientId, $name, $folderId);
        $statement = LegacyDb::connection()->prepare(
            'UPDATE automation_folders SET name = :name, updated_at = :updated_at '
            . 'WHERE id = :folder_id AND client_id = :client_id'
        );
        $statement->execute([
            'name' => $name,
            'updated_at' => gmdate('Y-m-d H:i:s'),
            'folder_id' => $folderId,
            'client_id' => $clientId,
        ]);
        return true;
    }

    /** Excluir uma pasta nunca exclui seus fluxos: eles permanecem fora de pastas. */
    public function delete(int $folderId, int $clientId, int $userId): bool
    {
        if (!is_array($this->findOwned($folderId, $clientId, $userId))) {
            return false;
        }
        $pdo = LegacyDb::connection();
        LegacyDb::begin();
        try {
            $move = $pdo->prepare(
                'UPDATE automations SET folder_id = NULL, updated_at = :updated_at '
                . 'WHERE folder_id = :folder_id AND client_id = :client_id'
            );
            $move->execute(['updated_at' => gmdate('Y-m-d H:i:s'), 'folder_id' => $folderId, 'client_id' => $clientId]);
            $delete = $pdo->prepare('DELETE FROM automation_folders WHERE id = :folder_id AND client_id = :client_id');
            $delete->execute(['folder_id' => $folderId, 'client_id' => $clientId]);
            $deleted = $delete->rowCount() === 1;
            LegacyDb::commit();
            return $deleted;
        } catch (Throwable $exception) {
            if ($pdo->inTransaction()) {
                LegacyDb::rollBack();
            }
            throw $exception;
        }
    }

    public function moveAutomation(int $automationId, ?int $folderId, int $clientId, int $userId): bool
    {
        if (!is_array(app(AutomationRepository::class)->findOwned($automationId, $clientId, $userId))) {
            return false;
        }
        if ($folderId !== null && !is_array($this->findOwned($folderId, $clientId, $userId))) {
            throw new LogicException('A pasta selecionada não pertence a este cliente.');
        }
        $statement = LegacyDb::connection()->prepare(
            'UPDATE automations SET folder_id = :folder_id, updated_at = :updated_at '
            . 'WHERE id = :automation_id AND client_id = :client_id'
        );
        $statement->bindValue(':folder_id', $folderId, $folderId === null ? PDO::PARAM_NULL : PDO::PARAM_INT);
        $statement->bindValue(':updated_at', gmdate('Y-m-d H:i:s'));
        $statement->bindValue(':automation_id', $automationId, PDO::PARAM_INT);
        $statement->bindValue(':client_id', $clientId, PDO::PARAM_INT);
        $statement->execute();
        return true;
    }

    private function normalizeName(string $name): string
    {
        $name = trim(preg_replace('/\s+/u', ' ', $name) ?? $name);
        if (mb_strlen($name) < 2 || mb_strlen($name) > 80) {
            throw new LogicException('O nome da pasta deve ter entre 2 e 80 caracteres.');
        }
        return $name;
    }

    private function assertUniqueName(int $clientId, string $name, ?int $exceptFolderId = null): void
    {
        $sql = 'SELECT 1 FROM automation_folders WHERE client_id = :client_id AND LOWER(name) = LOWER(:name)';
        $parameters = ['client_id' => $clientId, 'name' => $name];
        if ($exceptFolderId !== null) {
            $sql .= ' AND id <> :folder_id';
            $parameters['folder_id'] = $exceptFolderId;
        }
        $statement = LegacyDb::connection()->prepare($sql . ' LIMIT 1');
        $statement->execute($parameters);
        if ($statement->fetchColumn() !== false) {
            throw new LogicException('Já existe uma pasta com este nome.');
        }
    }

    private function assertClientOwned(int $clientId, int $userId): void
    {
        if (!app(ClientService::class)->findAccessible($clientId, $userId)) {
            throw new LogicException('Cliente inválido para esta operação.');
        }
    }
}
