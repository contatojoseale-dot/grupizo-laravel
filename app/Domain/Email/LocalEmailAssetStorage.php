<?php

declare(strict_types=1);

namespace App\Domain\Email;

use finfo;
use Illuminate\Database\DatabaseManager;

final class LocalEmailAssetStorage
{
    private const MIME = ['png' => 'image/png', 'jpg' => 'image/jpeg', 'gif' => 'image/gif', 'webp' => 'image/webp'];

    public function __construct(
        private readonly DatabaseManager $database,
        private readonly ?string $directory = null,
    ) {
    }

    /** @return array{path: string, mime: string}|null */
    public function findPublic(string $name): ?array
    {
        if (preg_match('/\Aemail_[a-f0-9]{32}\.(png|jpg|gif|webp)\z/', $name, $matches) !== 1) {
            return null;
        }
        $expected = self::MIME[$matches[1]];
        $recorded = $this->database->connection()->table('email_assets')
            ->where('stored_name', $name)->where('storage_disk', 'local')->value('mime_type');
        if ($expected !== $recorded) {
            return null;
        }

        // Resolve only the canonical name within the dedicated legacy volume, never a database-provided path.
        $root = realpath($this->directory ?? storage_path('email-assets'));
        if ($root === false) {
            return null;
        }
        $prefix = rtrim($root, '/\\') . DIRECTORY_SEPARATOR;
        $file = realpath($prefix . $name);
        if ($file === false || !str_starts_with($file, $prefix) || !is_file($file) || !is_readable($file)) {
            return null;
        }
        $size = filesize($file);
        if ($size === false || $size < 1 || $size > 5 * 1024 * 1024
            || (new finfo(FILEINFO_MIME_TYPE))->file($file) !== $expected) {
            return null;
        }

        return ['path' => $file, 'mime' => $expected];
    }
}
