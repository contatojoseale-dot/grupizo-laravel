<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Domain\Accounts\AccountService;
use App\Domain\Media\ManagedMedia;
use App\Domain\Media\PrivateImageResponder;
use App\Domain\Security\IdentityDocumentValidator;
use App\Domain\Security\PersonalData;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\File;
use LogicException;
use Symfony\Component\Process\ExecutableFinder;
use Tests\TestCase;

final class IdentityDocumentAndManagedMediaTest extends TestCase
{
    use RefreshDatabase;

    private string $tempMediaRoot;

    protected function setUp(): void
    {
        parent::setUp();
        $this->tempMediaRoot = storage_path('framework/testing/managed-media-' . bin2hex(random_bytes(6)));
        config(['grupizo.media.storage_root' => $this->tempMediaRoot]);
    }

    protected function tearDown(): void
    {
        if (is_dir($this->tempMediaRoot)) {
            File::deleteDirectory($this->tempMediaRoot);
        }
        parent::tearDown();
    }

    public function testIdentityDocumentValidatorValidatesCpfCnpjAndPhones(): void
    {
        $validator = new IdentityDocumentValidator();

        self::assertSame('52998224725', $validator->normalizeDocument('529.982.247-25'));
        self::assertTrue($validator->isValidCpf('52998224725'));
        self::assertTrue($validator->isValidCpfOrCnpj('52998224725'));
        self::assertFalse($validator->isValidCpf('11111111111'));
        self::assertFalse($validator->isValidCpf('52998224720'));

        self::assertSame('11222333000181', $validator->normalizeDocument('11.222.333/0001-81'));
        self::assertTrue($validator->isValidCnpj('11222333000181'));
        self::assertTrue($validator->isValidCpfOrCnpj('11222333000181'));
        self::assertFalse($validator->isValidCnpj('00000000000000'));
        self::assertFalse($validator->isValidCnpj('11222333000180'));
        self::assertFalse($validator->isValidCpfOrCnpj('12345'));

        self::assertSame('5511987654321', $validator->normalizePhone('+55 (11) 98765-4321'));
        self::assertTrue($validator->isValidPhone('5511987654321'));
        self::assertTrue($validator->isValidPhone('11987654321'));
        self::assertFalse($validator->isValidPhone('01198765432'));
        self::assertFalse($validator->isValidPhone('12345'));
    }

    public function testManagedMediaStagesValidPngRejectsSpoofedFilesAndServesWithEtag(): void
    {
        $media = app(ManagedMedia::class);
        $responder = app(PrivateImageResponder::class);

        // Minimal valid 1x1 transparent PNG.
        $pngBytes = (string) base64_decode(
            'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNkYAAAAAYAAjCB0C8AAAAASUVORK5CYII=',
            true
        );

        $staged = $media->stageImageBytes($pngBytes, 'profile-images');
        self::assertFileExists($staged);
        self::assertSame($staged, $media->resolveStoredPath($staged, 'profile-images'));
        self::assertSame($staged, $media->resolveStoredPath('/var/legacy/' . basename($staged), 'profile-images'));

        // Path traversal must never resolve outside the managed directory.
        self::assertNull($media->resolveStoredPath('../outside.png', 'profile-images'));
        self::assertNull($media->resolveStoredPath($staged, 'company-logos'));

        // Spoofed upload with .png extension containing PHP/HTML text must be rejected.
        $spoofed = UploadedFile::fake()->createWithContent('avatar.png', '<?php echo 1; ?>');
        try {
            $media->stageUploadedImage($spoofed, 'profile-images', 'foto de perfil');
            self::fail('Expected spoofed non-image upload to be rejected.');
        } catch (LogicException $e) {
            self::assertStringContainsString('JPG, PNG ou WEBP', $e->getMessage());
        }

        // Private image response sets private cache headers, ETag, and 304 Not Modified.
        $initialRequest = Request::create('/settings/profile-image?v=1', 'GET');
        $response = $responder->respond($initialRequest, $staged);
        self::assertSame(200, $response->getStatusCode());
        self::assertSame('image/png', $response->headers->get('Content-Type'));
        self::assertStringContainsString('immutable', (string) $response->headers->get('Cache-Control'));

        $etag = (string) $response->headers->get('ETag');
        self::assertNotSame('', $etag);

        $conditionalRequest = Request::create('/settings/profile-image?v=1', 'GET', [], [], [], [
            'HTTP_IF_NONE_MATCH' => $etag,
        ]);
        $notModified = $responder->respond($conditionalRequest, $staged);
        self::assertSame(304, $notModified->getStatusCode());
        self::assertSame('', $notModified->getContent());
    }

    public function testFirstVoiceNoteCreatesStorageAndConvertsWavToOpus(): void
    {
        $ffmpeg = (new ExecutableFinder())->find('ffmpeg');
        if ($ffmpeg === null) {
            self::markTestSkipped('FFmpeg is required to convert voice notes.');
        }
        config(['grupizo.media.ffmpeg_binary' => $ffmpeg]);

        $samples = str_repeat("\0", 32000);
        $wav = 'RIFF' . pack('V', 36 + strlen($samples)) . 'WAVEfmt '
            . pack('VvvVVvv', 16, 1, 1, 16000, 32000, 2, 16)
            . 'data' . pack('V', strlen($samples)) . $samples;
        $media = app(ManagedMedia::class);
        $directory = $media->directoryPath('campaign-voice-note-uploads');
        self::assertDirectoryDoesNotExist($directory);

        $path = $media->stageVoiceNoteBytes($wav, 'voice.wav');

        self::assertSame(realpath($path), $media->resolveStoredPath($path, 'campaign-voice-note-uploads'));
        self::assertStringContainsString('OpusHead', (string) file_get_contents($path));
        self::assertSame(['.', '..', basename($path)], scandir($directory));
    }

    public function testAccountServiceUpdatesProfileAndEncryptedCompanyData(): void
    {
        $accounts = app(AccountService::class);
        $personalData = app(PersonalData::class);

        $owner = User::factory()->create([
            'email' => 'dono@empresa.test',
            'first_name' => 'Antigo',
            'last_name' => 'Nome',
            'session_version' => 1,
        ]);
        $ctx = $accounts->ensureForUser($owner);

        $unchangedEmail = $accounts->updateProfile(
            $owner->id,
            'Novo',
            'Sobrenome',
            'dono@empresa.test',
            '5511987654321',
            'America/Manaus',
            '/tmp/avatar.png'
        );
        self::assertFalse($unchangedEmail);

        $profile = $accounts->profile($owner->id);
        self::assertSame('Novo', $profile['first_name']);
        self::assertSame('America/Manaus', $profile['timezone']);
        self::assertSame(1, $profile['session_version']);

        $changedEmail = $accounts->updateProfile(
            $owner->id,
            'Novo',
            'Sobrenome',
            'atualizado@empresa.test',
            '5511987654321',
            'America/Recife',
            null
        );
        self::assertTrue($changedEmail);
        self::assertSame(2, $accounts->profile($owner->id)['session_version']);
        self::assertSame('/tmp/avatar.png', $accounts->profile($owner->id)['profile_image_path']);

        $accounts->updateCompany(
            $ctx->organizationId,
            'Grupizo Operações',
            'Grupizo Operações LTDA',
            '11222333000181',
            'adm@empresa.test',
            '5511999998888',
            '/tmp/logo.png'
        );

        $company = $accounts->company($ctx->organizationId);
        self::assertSame('Grupizo Operações', $company['name']);
        self::assertSame('Grupizo Operações LTDA', $company['legal_name']);
        self::assertNotNull($company['document_encrypted']);
        self::assertStringNotContainsString('11222333000181', (string) $company['document_encrypted']);
        self::assertSame('11222333000181', $personalData->decrypt((string) $company['document_encrypted']));
        self::assertSame($personalData->documentHash('pj', '11222333000181'), $company['document_hash']);
    }
}
