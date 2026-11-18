<?php

declare(strict_types=1);

final class EmailAssetRepository
{
    private const MAX_BYTES = 5 * 1024 * 1024;
    private const MIME_EXTENSIONS = ['image/png' => 'png', 'image/jpeg' => 'jpg', 'image/gif' => 'gif', 'image/webp' => 'webp'];

    /** @return list<array<string,mixed>> */
    public static function all(): array
    {
        return Database::connection()->query('SELECT assets.*,admins.display_name AS admin_name FROM email_assets assets LEFT JOIN admin_users admins ON admins.id=assets.created_by_admin_id ORDER BY assets.created_at DESC,assets.id DESC')->fetchAll();
    }

    /** @return array<string,mixed>|null */
    public static function find(int $id): ?array
    {
        $statement = Database::connection()->prepare('SELECT * FROM email_assets WHERE id=:id');
        $statement->execute(['id' => $id]);
        $row = $statement->fetch();
        return is_array($row) ? $row : null;
    }

    /** @return array<string,mixed>|null */
    public static function findStored(string $storedName): ?array
    {
        if (preg_match('/^email_[a-f0-9]{32}\.(?:png|jpg|gif|webp)$/', $storedName) !== 1) {
            return null;
        }
        $statement = Database::connection()->prepare('SELECT * FROM email_assets WHERE stored_name=:stored');
        $statement->execute(['stored' => $storedName]);
        $row = $statement->fetch();
        return is_array($row) ? $row : null;
    }

    /** @param array<string,mixed> $file @return array<string,mixed> */
    public static function upload(int $adminId, array $file): array
    {
        $error = (int) ($file['error'] ?? UPLOAD_ERR_NO_FILE);
        if ($error !== UPLOAD_ERR_OK) {
            throw new LogicException(self::uploadError($error));
        }
        $temporary = (string) ($file['tmp_name'] ?? '');
        $size = (int) ($file['size'] ?? 0);
        if ($temporary === '' || !is_file($temporary) || $size < 1 || $size > self::MAX_BYTES) {
            throw new LogicException('A imagem deve ter no máximo 5 MB.');
        }
        $finfo = new finfo(FILEINFO_MIME_TYPE);
        $mime = (string) $finfo->file($temporary);
        $extension = self::MIME_EXTENSIONS[$mime] ?? null;
        if ($extension === null || @getimagesize($temporary) === false) {
            throw new LogicException('Envie uma imagem PNG, JPG, GIF ou WEBP válida. SVG não é permitido.');
        }
        $stored = 'email_' . bin2hex(random_bytes(16)) . '.' . $extension;
        $storage = self::storage();
        $storagePath = $storage->storeUploaded($temporary, $stored);
        $original = trim((string) ($file['name'] ?? 'imagem.' . $extension));
        $original = preg_replace('#[\x00-\x1F\x7F\\\\/]+#', '-', $original) ?? ('imagem.' . $extension);
        $original = substr($original, 0, 255);
        $publicUrl = $storage->publicUrl($stored);
        try {
            $statement = Database::connection()->prepare('INSERT INTO email_assets (original_name,display_name,stored_name,mime_type,file_size,storage_disk,storage_path,public_url,created_by_admin_id) VALUES (:original,:display,:stored,:mime,:size,\'local\',:path,:url,:admin)');
            $statement->execute(['original' => $original, 'display' => $original, 'stored' => $stored, 'mime' => $mime, 'size' => $size, 'path' => $storagePath, 'url' => $publicUrl, 'admin' => $adminId]);
            $id = Database::lastInsertId();
            AdminAuditRepository::record($adminId, 'email_asset.uploaded', 'email_asset', $id, null, ['mime_type' => $mime, 'file_size' => $size]);
            return self::find($id) ?? throw new RuntimeException('A imagem foi salva, mas não pôde ser carregada.');
        } catch (Throwable $exception) {
            $storage->delete($stored);
            throw $exception;
        }
    }

    public static function rename(int $adminId, int $id, string $name): void
    {
        $name = trim(preg_replace('/\s+/u', ' ', $name) ?? '');
        if ($name === '' || Security::stringLength($name) > 255) {
            throw new LogicException('Informe um nome de imagem válido.');
        }
        $statement = Database::connection()->prepare('UPDATE email_assets SET display_name=:name,updated_at=:now WHERE id=:id');
        $statement->execute(['name' => $name, 'now' => gmdate('Y-m-d H:i:s'), 'id' => $id]);
        if ($statement->rowCount() < 1) {
            throw new LogicException('Imagem não encontrada.');
        }
        AdminAuditRepository::record($adminId, 'email_asset.renamed', 'email_asset', $id);
    }

    /** @return list<array{template_key:string,name:string}> */
    public static function usages(int $id): array
    {
        $asset = self::find($id);
        if ($asset === null) {
            return [];
        }
        $needle = '%' . (string) $asset['stored_name'] . '%';
        $statement = Database::connection()->prepare("SELECT template_key,name FROM email_templates WHERE COALESCE(html_content,'') LIKE :needle ORDER BY name");
        $statement->execute(['needle' => $needle]);
        return $statement->fetchAll();
    }

    public static function delete(int $adminId, int $id, bool $force = false): void
    {
        $asset = self::find($id);
        if ($asset === null) {
            throw new LogicException('Imagem não encontrada.');
        }
        $usages = self::usages($id);
        if ($usages !== [] && !$force) {
            throw new LogicException('Esta imagem é utilizada em ' . count($usages) . ' template(s). Confirme a exclusão forçada para continuar.');
        }
        $statement = Database::connection()->prepare('DELETE FROM email_assets WHERE id=:id');
        $statement->execute(['id' => $id]);
        self::storage()->delete((string) $asset['stored_name']);
        AdminAuditRepository::record($adminId, 'email_asset.deleted', 'email_asset', $id, null, ['template_usages' => count($usages)]);
    }

    public static function absolutePath(array $asset): string
    {
        return self::storage()->absolutePath((string) $asset['stored_name']);
    }

    private static function storage(): EmailAssetStorageInterface
    {
        return new LocalEmailAssetStorage();
    }

    private static function uploadError(int $error): string
    {
        return match ($error) {
            UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE => 'A imagem excede o limite de 5 MB.',
            UPLOAD_ERR_NO_FILE => 'Selecione uma imagem para enviar.',
            default => 'Não foi possível receber a imagem enviada.',
        };
    }
}
