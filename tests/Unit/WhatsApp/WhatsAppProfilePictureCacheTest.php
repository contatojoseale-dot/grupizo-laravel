<?php

declare(strict_types=1);

namespace Tests\Unit\WhatsApp;

use App\Domain\WhatsApp\WhatsAppProfilePictureCache;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

final class WhatsAppProfilePictureCacheTest extends TestCase
{
    public function testFindPublicUrlPathTraversalDefenseAndForgetMatchReferenceContract(): void
    {
        $directory = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'grupizo-profile-cache-' . bin2hex(random_bytes(6));
        mkdir($directory, 0770, true);

        $connectionId = bin2hex(random_bytes(16));
        $olderVersion = str_repeat('a', 16);
        $newerVersion = str_repeat('b', 16);
        $olderFile = $directory . DIRECTORY_SEPARATOR . $connectionId . '-' . $olderVersion . '.png';
        $newerFile = $directory . DIRECTORY_SEPARATOR . $connectionId . '-' . $newerVersion . '.webp';
        $ignoredFile = $directory . DIRECTORY_SEPARATOR . $connectionId . '-bad.svg';

        try {
            $png = (string) base64_decode(
                'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII=',
                true,
            );
            file_put_contents($olderFile, $png);
            touch($olderFile, time() - 30);
            file_put_contents($newerFile, $png);
            touch($newerFile, time());
            file_put_contents($ignoredFile, 'ignored');

            $cache = new WhatsAppProfilePictureCache($directory);

            $cached = $cache->find($connectionId);
            self::assertIsArray($cached);
            self::assertSame(realpath($newerFile), $cached['path']);
            self::assertSame($connectionId . '-' . $newerVersion . '.webp', $cached['version']);

            $url = $cache->publicUrl($connectionId);
            self::assertIsString($url);
            self::assertStringContainsString($connectionId, $url);
            self::assertStringContainsString($newerVersion, $url);

            // Named route resolution when registered.
            Route::get('/whatsapp-avatar', static fn (): string => 'ok')->name('whatsapp.profile-image');
            Route::getRoutes()->refreshNameLookups();
            $namedUrl = $cache->publicUrl($connectionId);
            self::assertIsString($namedUrl);
            self::assertStringStartsWith('/whatsapp-avatar?', $namedUrl);

            // Untrusted / traversal identifiers are rejected before touching filesystem.
            self::assertNull($cache->find('../invalid'));
            self::assertNull($cache->find('UPPERCASE00000000000000000000000'));
            self::assertNull($cache->publicUrl('../invalid'));
            $cache->forget('../invalid');

            $cache->forget($connectionId);
            self::assertFileDoesNotExist($olderFile);
            self::assertFileDoesNotExist($newerFile);
            self::assertFileExists($ignoredFile);
            self::assertNull($cache->find($connectionId));

            $missingDirCache = new WhatsAppProfilePictureCache($directory . '-nonexistent');
            self::assertNull($missingDirCache->find($connectionId));
            $missingDirCache->forget($connectionId);
        } finally {
            foreach (glob($directory . DIRECTORY_SEPARATOR . '*') ?: [] as $entry) {
                @unlink($entry);
            }
            @rmdir($directory);
        }
    }
}
