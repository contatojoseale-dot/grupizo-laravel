<?php

declare(strict_types=1);

/**
 * Resolve o único retrato persistido de cada conexão do WhatsApp.
 *
 * O conector grava arquivos versionados pelo conteúdo e remove a versão
 * anterior somente depois que a nova está pronta. O app nunca expõe o caminho
 * físico nem aceita um identificador que não pertença ao formato interno.
 */
final class WhatsAppProfilePictureCache
{
    private const DIRECTORY = 'whatsapp-profile-cache';
    private const FILE_PATTERN = '/\A[a-f0-9]{32}-[a-f0-9]{16}\.(?:jpg|png|webp)\z/';

    /** @return array{path:string,version:string}|null */
    public static function find(string $connectionId): ?array
    {
        if (preg_match('/\A[a-f0-9]{32}\z/', $connectionId) !== 1) {
            return null;
        }

        $directory = realpath(APP_ROOT . '/storage/' . self::DIRECTORY);
        if (!is_string($directory)) {
            return null;
        }

        $entries = scandir($directory);
        if (!is_array($entries)) {
            return null;
        }

        $matches = [];
        foreach ($entries as $entry) {
            if (!str_starts_with($entry, $connectionId . '-') || preg_match(self::FILE_PATTERN, $entry) !== 1) {
                continue;
            }
            $path = realpath($directory . DIRECTORY_SEPARATOR . $entry);
            if (!is_string($path) || !str_starts_with($path, $directory . DIRECTORY_SEPARATOR) || !is_file($path)) {
                continue;
            }
            $modifiedAt = filemtime($path);
            $matches[] = ['path' => $path, 'version' => $entry, 'modified_at' => is_int($modifiedAt) ? $modifiedAt : 0];
        }

        if ($matches === []) {
            return null;
        }
        usort($matches, static fn (array $first, array $second): int => $second['modified_at'] <=> $first['modified_at']);
        return ['path' => $matches[0]['path'], 'version' => $matches[0]['version']];
    }

    public static function publicUrl(string $connectionId): ?string
    {
        $cached = self::find($connectionId);
        if ($cached === null) {
            return null;
        }
        return '/whatsapp-profile-image.php?connection=' . rawurlencode($connectionId)
            . '&v=' . rawurlencode($cached['version']);
    }

    public static function forget(string $connectionId): void
    {
        if (preg_match('/\A[a-f0-9]{32}\z/', $connectionId) !== 1) {
            return;
        }
        $directory = realpath(APP_ROOT . '/storage/' . self::DIRECTORY);
        $entries = is_string($directory) ? scandir($directory) : false;
        if (!is_string($directory) || !is_array($entries)) {
            return;
        }
        foreach ($entries as $entry) {
            if (str_starts_with($entry, $connectionId . '-') && preg_match(self::FILE_PATTERN, $entry) === 1) {
                @unlink($directory . DIRECTORY_SEPARATOR . $entry);
            }
        }
    }
}
