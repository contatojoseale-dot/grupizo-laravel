<?php

declare(strict_types=1);

namespace Tests\Feature\Email;

use App\Domain\Email\LocalEmailAssetStorage;
use Illuminate\Database\DatabaseManager;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

final class PublicEmailAssetTest extends TestCase
{
    use RefreshDatabase;

    private const NAME = 'email_0123456789abcdef0123456789abcdef.png';

    private const PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+jYa0AAAAASUVORK5CYII=';

    public function testServesOnlyRegisteredImagesWithoutSession(): void
    {
        $directory = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'grupizo-public-email-' . bin2hex(random_bytes(8));
        self::assertTrue(mkdir($directory, 0700));
        $file = $directory . DIRECTORY_SEPARATOR . self::NAME;
        $this->app->instance(LocalEmailAssetStorage::class, new LocalEmailAssetStorage(app(DatabaseManager::class), $directory));
        try {
            file_put_contents($file, (string) base64_decode(self::PNG, true));
            $url = '/email-asset.php?file=' . self::NAME;
            $this->get($url)->assertNotFound();
            DB::table('email_assets')->insert([
                'original_name' => 'sample.png', 'display_name' => 'Sample', 'stored_name' => self::NAME,
                'mime_type' => 'image/png', 'file_size' => filesize($file), 'storage_disk' => 'local',
                'storage_path' => 'ignored.png', 'public_url' => 'https://painel.example.test' . $url,
            ]);
            $response = $this->get($url)->assertOk()->assertHeader('Content-Type', 'image/png')
                ->assertHeader('Cross-Origin-Resource-Policy', 'cross-origin')
                ->assertHeader('X-Content-Type-Options', 'nosniff')
                ->assertHeader('Content-Security-Policy', "default-src 'none'; sandbox")
                ->assertHeaderMissing('Set-Cookie');
            self::assertStringContainsString('immutable', (string) $response->headers->get('Cache-Control'));
            $this->get('/email-asset.php?file[]=anything')->assertNotFound();
            $this->get('/email-asset.php?file=' . rawurlencode('../' . self::NAME))->assertNotFound();
            file_put_contents($file, '<html>not an image</html>');
            $this->get($url)->assertNotFound();
            unlink($file);
            $this->get($url)->assertNotFound();
        } finally {
            if (is_file($file)) {
                unlink($file);
            }
            rmdir($directory);
        }
    }
}
