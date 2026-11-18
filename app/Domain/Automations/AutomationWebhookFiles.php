<?php

declare(strict_types=1);

namespace App\Domain\Automations;

use App\Support\LegacyDb;
use LogicException;
use PDO;
use RuntimeException;
use Throwable;
use finfo;

/**
 * Recebe e mantém binários de webhooks fora da área pública.
 *
 * O payload da automação carrega apenas metadados e um ID opaco. O caminho
 * físico nunca é exposto e o download exige a sessão do dono do cliente.
 */
final class AutomationWebhookFiles
{
    private const MAX_FILES = 5;
    private const MAX_FILE_BYTES = 8_388_608;
    private const MAX_TOTAL_BYTES = 16_777_216;

    /** @var array<string,string> */
    private const ALLOWED_MIME = [
        'image/jpeg' => 'jpg',
        'image/png' => 'png',
        'image/webp' => 'webp',
        'image/gif' => 'gif',
        'application/pdf' => 'pdf',
        'text/plain' => 'txt',
        'text/csv' => 'csv',
        'application/json' => 'json',
        'audio/mpeg' => 'mp3',
        'audio/ogg' => 'ogg',
        'video/mp4' => 'mp4',
    ];

    /**
     * @param array<string,mixed> $uploads
     * @return array<mixed>
     */
    public function stage(array $uploads, int $automationId, int $clientId): array
    {
        $files = $this->flatten($uploads);
        if (count($files) > self::MAX_FILES) {
            throw new LogicException('Envie no máximo cinco arquivos por webhook.');
        }
        $total = array_sum(array_map(fn (array $file): int => (int) ($file['size'] ?? 0), $files));
        if ($total > self::MAX_TOTAL_BYTES) {
            throw new LogicException('Os arquivos do webhook ultrapassam o limite total de 16 MB.');
        }

        $saved = [];
        try {
            foreach ($files as $file) {
                $saved[] = $this->stageOne($file, $automationId, $clientId);
            }
            return $saved;
        } catch (Throwable $exception) {
            $this->discard(array_column($saved, 'id'), $automationId, $clientId);
            throw $exception;
        }
    }

    /** @param list<int|string> $ids */
    public function attach(array $ids, int $executionId, int $automationId, int $clientId): void
    {
        if ($ids === []) {
            return;
        }
        $statement = LegacyDb::connection()->prepare(
            'UPDATE automation_webhook_files SET execution_id = :execution_id '
            . 'WHERE id = :id AND automation_id = :automation_id AND client_id = :client_id AND execution_id IS NULL'
        );
        foreach ($ids as $id) {
            $statement->execute(['execution_id' => $executionId, 'id' => (int) $id, 'automation_id' => $automationId, 'client_id' => $clientId]);
            if ($statement->rowCount() !== 1) {
                throw new RuntimeException('Um arquivo do webhook não pôde ser vinculado à execução.');
            }
        }
    }

    /** @param list<int|string> $ids */
    public function discard(array $ids, int $automationId, int $clientId): void
    {
        if ($ids === []) {
            return;
        }
        $select = LegacyDb::connection()->prepare(
            'SELECT id, storage_key FROM automation_webhook_files WHERE id = :id AND automation_id = :automation_id AND client_id = :client_id'
        );
        $delete = LegacyDb::connection()->prepare('DELETE FROM automation_webhook_files WHERE id = :id AND automation_id = :automation_id AND client_id = :client_id');
        foreach ($ids as $id) {
            $select->execute(['id' => (int) $id, 'automation_id' => $automationId, 'client_id' => $clientId]);
            $row = $select->fetch();
            if (!is_array($row)) {
                continue;
            }
            $delete->execute(['id' => (int) $id, 'automation_id' => $automationId, 'client_id' => $clientId]);
            $this->unlinkStorageKey((string) $row['storage_key']);
        }
    }

    /** @return array<string,mixed>|false */
    public function findOwned(int $fileId, int $userId): array|false
    {
        $statement = LegacyDb::connection()->prepare(
            'SELECT automation_webhook_files.* FROM automation_webhook_files '
            . 'INNER JOIN clients ON clients.id = automation_webhook_files.client_id '
            . 'WHERE automation_webhook_files.id = :id AND EXISTS (SELECT 1 FROM effective_client_access AS eca WHERE eca.client_id = clients.id AND eca.user_id = :user_id) LIMIT 1'
        );
        $statement->execute(['id' => $fileId, 'user_id' => $userId]);
        return $statement->fetch();
    }

    /** @return list<string> */
    public function storageKeysForAutomation(int $automationId, int $clientId): array
    {
        $statement = LegacyDb::connection()->prepare(
            'SELECT storage_key FROM automation_webhook_files WHERE automation_id = :automation_id AND client_id = :client_id'
        );
        $statement->execute(['automation_id' => $automationId, 'client_id' => $clientId]);
        return array_values(array_filter(array_map('strval', $statement->fetchAll(PDO::FETCH_COLUMN))));
    }

    /** @param list<string> $storageKeys */
    public function unlinkStorageKeys(array $storageKeys): void
    {
        foreach ($storageKeys as $storageKey) {
            $this->unlinkStorageKey($storageKey);
        }
    }

    /** Remove os binários antes das linhas de execução expirarem. */
    public function purgeExpired(string $cutoff): int
    {
        $statement = LegacyDb::connection()->prepare(
            'SELECT automation_webhook_files.id, automation_webhook_files.storage_key FROM automation_webhook_files '
            . 'LEFT JOIN automation_executions ON automation_executions.id = automation_webhook_files.execution_id '
            . "WHERE (automation_webhook_files.execution_id IS NULL AND automation_webhook_files.created_at < :orphan_cutoff) "
            . "OR (automation_executions.status IN ('succeeded','failed','cancelled','blocked_quota') "
            . 'AND COALESCE(automation_executions.finished_at, automation_executions.updated_at, automation_executions.created_at) < :cutoff)'
        );
        $statement->execute(['orphan_cutoff' => gmdate('Y-m-d H:i:s', time() - 3600), 'cutoff' => $cutoff]);
        $rows = $statement->fetchAll();
        $delete = LegacyDb::connection()->prepare('DELETE FROM automation_webhook_files WHERE id = :id');
        foreach ($rows as $row) {
            $delete->execute(['id' => (int) $row['id']]);
            $this->unlinkStorageKey((string) $row['storage_key']);
        }
        return count($rows);
    }

    public function absolutePath(string $storageKey): ?string
    {
        if (preg_match('#^automation-webhooks/[0-9]+/[0-9]+/[0-9]{4}-[0-9]{2}/[a-f0-9]{48}\.[a-z0-9]{2,5}$#', $storageKey) !== 1) {
            return null;
        }
        $base = realpath(storage_path());
        $file = realpath(storage_path() . '/' . str_replace('/', DIRECTORY_SEPARATOR, $storageKey));
        return is_string($base) && is_string($file) && str_starts_with($file, $base . DIRECTORY_SEPARATOR) && is_file($file) ? $file : null;
    }

    /**
     * @param array<string,mixed> $file
     * @return array<mixed>
     */
    private function stageOne(array $file, int $automationId, int $clientId): array
    {
        if ((int) ($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
            throw new LogicException('Um arquivo do webhook não pôde ser recebido.');
        }
        $temporary = (string) ($file['tmp_name'] ?? '');
        $size = (int) ($file['size'] ?? 0);
        if ($temporary === '' || !is_uploaded_file($temporary) || $size < 1 || $size > self::MAX_FILE_BYTES) {
            throw new LogicException('Cada arquivo do webhook deve possuir no máximo 8 MB.');
        }
        $mime = (new finfo(FILEINFO_MIME_TYPE))->file($temporary);
        if (!is_string($mime) || !isset(self::ALLOWED_MIME[$mime])) {
            throw new LogicException('O tipo de um arquivo enviado ao webhook não é permitido.');
        }
        $originalName = trim((string) ($file['name'] ?? 'arquivo'));
        $originalName = preg_replace('#[\x00-\x1F\x7F\\\\/]+#u', '_', basename($originalName)) ?: 'arquivo';
        $originalName = mb_substr($originalName, 0, 180);
        $fieldName = preg_replace('/[^a-zA-Z0-9_.-]/', '_', (string) ($file['field_name'] ?? 'file')) ?: 'file';
        $fieldName = substr($fieldName, 0, 80);
        $storageKey = sprintf('automation-webhooks/%d/%d/%s/%s.%s', $clientId, $automationId, gmdate('Y-m'), bin2hex(random_bytes(24)), self::ALLOWED_MIME[$mime]);
        $destination = storage_path() . '/' . str_replace('/', DIRECTORY_SEPARATOR, $storageKey);
        $directory = dirname($destination);
        if (!is_dir($directory) && !mkdir($directory, 0700, true) && !is_dir($directory)) {
            throw new RuntimeException('Não foi possível preparar o armazenamento do webhook.');
        }
        if (!move_uploaded_file($temporary, $destination)) {
            throw new RuntimeException('Não foi possível salvar um arquivo do webhook.');
        }
        $sha256 = hash_file('sha256', $destination);
        try {
            $insert = LegacyDb::connection()->prepare(
                'INSERT INTO automation_webhook_files '
                . '(automation_id, client_id, execution_id, field_name, original_name, storage_key, mime_type, size_bytes, sha256) '
                . 'VALUES (:automation_id, :client_id, NULL, :field_name, :original_name, :storage_key, :mime_type, :size_bytes, :sha256)'
            );
            $insert->execute([
                'automation_id' => $automationId,
                'client_id' => $clientId,
                'field_name' => $fieldName,
                'original_name' => $originalName,
                'storage_key' => $storageKey,
                'mime_type' => $mime,
                'size_bytes' => $size,
                'sha256' => $sha256,
            ]);
        } catch (Throwable $exception) {
            @unlink($destination);
            throw $exception;
        }
        $id = (int) LegacyDb::lastInsertId();
        return [
            'id' => $id,
            'field' => $fieldName,
            'name' => $originalName,
            'mime_type' => $mime,
            'size_bytes' => $size,
            'sha256' => $sha256,
            'download_url' => '/api/automation-binary.php?file=' . $id,
        ];
    }

    /**
     * @param array<string,mixed> $uploads
     * @return array<mixed>
     */
    private function flatten(array $uploads): array
    {
        $flattened = [];
        foreach ($uploads as $fieldName => $upload) {
            if (!is_array($upload)) {
                continue;
            }
            $names = $upload['name'] ?? null;
            if (is_array($names)) {
                foreach (array_keys($names) as $index) {
                    $flattened[] = [
                        'field_name' => (string) $fieldName,
                        'name' => $upload['name'][$index] ?? '',
                        'type' => $upload['type'][$index] ?? '',
                        'tmp_name' => $upload['tmp_name'][$index] ?? '',
                        'error' => $upload['error'][$index] ?? UPLOAD_ERR_NO_FILE,
                        'size' => $upload['size'][$index] ?? 0,
                    ];
                }
                continue;
            }
            $upload['field_name'] = (string) $fieldName;
            $flattened[] = $upload;
        }
        return $flattened;
    }

    private function unlinkStorageKey(string $storageKey): void
    {
        $path = $this->absolutePath($storageKey);
        if (is_string($path)) {
            @unlink($path);
        }
    }
}
