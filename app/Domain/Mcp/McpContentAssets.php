<?php

declare(strict_types=1);

namespace App\Domain\Mcp;

use App\Domain\Media\ManagedMedia;
use App\Support\LegacyDb;
use DomainException;
use InvalidArgumentException;
use RuntimeException;
use Throwable;
use finfo;

/** Private immutable assets; references are always scoped to an OAuth grant and client. */
final class McpContentAssets
{
    /**
     * Called inside McpIdempotency's transaction. The caller removes the returned
     * path if the outer transaction or strict audit fails.
     *
     * @return array{id:int,sha256:string,path:string,mime_type:string,byte_size:int}
     */
    public function stageImage(McpTokenContext $context, int $clientId, string $scope, string $purpose, string $bytes, string $filename): array
    {
        $context->requireClient($clientId, $scope);
        if (!in_array($purpose, ['message', 'model'], true)) {
            throw new InvalidArgumentException('Uso da imagem inválido.');
        }
        $size = strlen($bytes);
        if ($size < 1 || $size > 5 * 1024 * 1024) {
            throw new InvalidArgumentException('A imagem deve ter até 5 MB.');
        }
        $extension = strtolower(pathinfo($filename, PATHINFO_EXTENSION));
        if (preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]{0,254}$/D', $filename) !== 1
            || !in_array($extension, ['jpg', 'jpeg', 'png', 'webp'], true)) {
            throw new InvalidArgumentException('Nome ou extensão da imagem inválido.');
        }
        $mime = (new finfo(FILEINFO_MIME_TYPE))->buffer($bytes);
        $expected = match ($extension) {
            'jpg', 'jpeg' => 'image/jpeg',
            'png' => 'image/png',
            'webp' => 'image/webp',
        };
        if ($mime !== $expected) {
            throw new InvalidArgumentException('A extensão não corresponde ao formato real da imagem.');
        }
        $path = app(ManagedMedia::class)->stageImageBytes(
            $bytes,
            $purpose === 'model' ? 'campaign-community-uploads' : 'campaign-message-uploads'
        );
        $hash = hash('sha256', $bytes);
        try {
            $insert = LegacyDb::connection()->prepare('INSERT INTO mcp_content_assets '
                . '(authorization_id,user_id,client_id,kind,purpose,mime_type,content_sha256,storage_path,byte_size) '
                . 'VALUES (:authorization_id,:user_id,:client_id,:kind,:purpose,:mime_type,:content_sha256,:storage_path,:byte_size)');
            $insert->execute([
                'authorization_id' => $context->authorizationId(), 'user_id' => $context->userId(),
                'client_id' => $clientId, 'kind' => 'image', 'purpose' => $purpose, 'mime_type' => $mime,
                'content_sha256' => $hash, 'storage_path' => $path, 'byte_size' => $size,
            ]);
            return ['id' => (int) LegacyDb::lastInsertId(LegacyDb::connection()), 'sha256' => $hash,
                'path' => $path, 'mime_type' => $mime, 'byte_size' => $size];
        } catch (Throwable $error) {
            $this->removePath($path, 'image', $purpose);
            throw $error;
        }
    }

    /** @return array{id:int,sha256:string,path:string,mime_type:string,byte_size:int} */
    public function stageAudio(McpTokenContext $context, int $clientId, string $scope, string $bytes, string $filename): array
    {
        $context->requireClient($clientId, $scope);
        $path = app(ManagedMedia::class)->stageVoiceNoteBytes($bytes, $filename);
        try {
            $size = (int) filesize($path);
            $hash = hash_file('sha256', $path);
            if (!is_string($hash) || $size < 1) {
                throw new RuntimeException('Áudio convertido inválido.');
            }
            $insert = LegacyDb::connection()->prepare('INSERT INTO mcp_content_assets '
                . '(authorization_id,user_id,client_id,kind,purpose,mime_type,content_sha256,storage_path,byte_size) '
                . 'VALUES (:authorization_id,:user_id,:client_id,:kind,:purpose,:mime_type,:content_sha256,:storage_path,:byte_size)');
            $insert->execute([
                'authorization_id' => $context->authorizationId(), 'user_id' => $context->userId(),
                'client_id' => $clientId, 'kind' => 'audio', 'purpose' => 'message', 'mime_type' => 'audio/ogg',
                'content_sha256' => $hash, 'storage_path' => $path, 'byte_size' => $size,
            ]);
            return ['id' => (int) LegacyDb::lastInsertId(LegacyDb::connection()), 'sha256' => $hash,
                'path' => $path, 'mime_type' => 'audio/ogg', 'byte_size' => $size];
        } catch (Throwable $error) {
            $this->removePath($path, 'audio');
            throw $error;
        }
    }

    /** @return array{path:string,mime_type:string,byte_size:int} */
    public function resolve(McpTokenContext $context, int $clientId, string $scope, int $assetId, string $hash, string $kind, string $purpose = 'message'): array
    {
        $context->requireClient($clientId, $scope);
        if ($assetId < 1 || !in_array($kind, ['image', 'audio', 'document'], true)
            || !in_array($purpose, ['message', 'model'], true)
            || ($kind !== 'image' && $purpose !== 'message')
            || preg_match('/^[a-f0-9]{64}$/D', $hash) !== 1) {
            throw new InvalidArgumentException('Referência de arquivo inválida.');
        }
        $query = LegacyDb::connection()->prepare('SELECT storage_path,mime_type,byte_size FROM mcp_content_assets '
            . 'WHERE id=:id AND authorization_id=:authorization_id AND user_id=:user_id AND client_id=:client_id '
            . 'AND kind=:kind AND purpose=:purpose AND content_sha256=:hash LIMIT 1');
        $query->execute(['id' => $assetId, 'authorization_id' => $context->authorizationId(),
            'user_id' => $context->userId(), 'client_id' => $clientId, 'kind' => $kind,
            'purpose' => $purpose, 'hash' => $hash]);
        $row = $query->fetch();
        if (!is_array($row)) {
            throw new DomainException('Arquivo não autorizado para esta integração e cliente.');
        }
        $directory = match ($kind) {
            'image' => $purpose === 'model' ? 'campaign-community-uploads' : 'campaign-message-uploads',
            'audio' => 'campaign-voice-note-uploads',
            'document' => 'mcp-content-documents',
        };
        $path = app(ManagedMedia::class)->resolveStoredPath((string) $row['storage_path'], $directory);
        if ($path === null || !hash_equals($hash, hash_file('sha256', $path))) {
            throw new DomainException('O arquivo armazenado não está mais íntegro.');
        }
        return ['path' => $path, 'mime_type' => (string) $row['mime_type'], 'byte_size' => (int) $row['byte_size']];
    }

    public function removePath(string $path, string $kind = 'image', string $purpose = 'message'): void
    {
        $directory = $kind === 'audio' ? 'campaign-voice-note-uploads'
            : ($purpose === 'model' ? 'campaign-community-uploads' : 'campaign-message-uploads');
        $resolved = app(ManagedMedia::class)->resolveStoredPath($path, $directory);
        if ($resolved !== null) {
            @unlink($resolved);
        }
    }
}
