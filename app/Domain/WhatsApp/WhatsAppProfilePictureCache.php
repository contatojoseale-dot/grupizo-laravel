<?php

declare(strict_types=1);

namespace App\Domain\WhatsApp;

use Illuminate\Support\Facades\Route;

/**
 * Resolves the single content-versioned profile picture persisted for a WhatsApp connection.
 *
 * The connector writes content-hashed files and deletes older versions only after the replacement
 * is ready; this class never exposes filesystem paths externally or accepts untrusted identifiers.
 */
final class WhatsAppProfilePictureCache
{
    public const DIRECTORY = 'whatsapp-profile-cache';

    private const CONNECTION_PATTERN = '/\A[a-f0-9]{32}\z/';
    private const FILE_PATTERN = '/\A[a-f0-9]{32}-[a-f0-9]{16}\.(?:jpg|png|webp)\z/';

    public function __construct(
        private readonly ?string $cacheDirectory = null,
    ) {
    }

    /**
     * @return array{path: string, version: string}|null
     */
    public function find(string $connectionId): ?array
    {
        if (preg_match(self::CONNECTION_PATTERN, $connectionId) !== 1) {
            return null;
        }

        $directory = realpath($this->resolvedDirectory());
        if (!is_string($directory)) {
            return null;
        }

        $entries = scandir($directory);
        if (!is_array($entries)) {
            return null;
        }

        /** @var list<array{path: string, version: string, modified_at: int}> $matches */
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
            $matches[] = [
                'path' => $path,
                'version' => $entry,
                'modified_at' => is_int($modifiedAt) ? $modifiedAt : 0,
            ];
        }

        if ($matches === []) {
            return null;
        }

        usort($matches, static fn (array $first, array $second): int => $second['modified_at'] <=> $first['modified_at']);

        return ['path' => $matches[0]['path'], 'version' => $matches[0]['version']];
    }

    public function publicUrl(string $connectionId): ?string
    {
        $cached = $this->find($connectionId);
        if ($cached === null) {
            return null;
        }

        if (Route::has('whatsapp.profile-image')) {
            return route('whatsapp.profile-image', [
                'connection' => $connectionId,
                'v' => $cached['version'],
            ], false);
        }

        return '/whatsapp/profile-image?connection=' . rawurlencode($connectionId)
            . '&v=' . rawurlencode($cached['version']);
    }

    public function forget(string $connectionId): void
    {
        if (preg_match(self::CONNECTION_PATTERN, $connectionId) !== 1) {
            return;
        }

        $directory = realpath($this->resolvedDirectory());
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

    private function resolvedDirectory(): string
    {
        return $this->cacheDirectory ?? storage_path(self::DIRECTORY);
    }
}
