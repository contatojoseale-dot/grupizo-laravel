<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Domain\Security\AppKeyResolver;
use App\Domain\Security\PersonalData;
use RuntimeException;
use Tests\TestCase;
use Throwable;

final class PersonalDataTest extends TestCase
{
    public function testEncryptedDataRoundTrips(): void
    {
        $service = app(PersonalData::class);
        $payload = $service->encrypt('123.456.789-09');

        self::assertNotSame('123.456.789-09', $payload);
        self::assertStringNotContainsString('123.456.789', $payload);
        self::assertSame('123.456.789-09', $service->decrypt($payload));
    }

    public function testEachEncryptionUsesAFreshNonce(): void
    {
        $service = app(PersonalData::class);

        self::assertNotSame($service->encrypt('same value'), $service->encrypt('same value'));
    }

    public function testTamperedPayloadsAreRejected(): void
    {
        $service = app(PersonalData::class);
        $payload = $service->encrypt('segredo');
        $raw = base64_decode(preg_replace('/^[^:]*:/', '', $payload) ?? '', true);
        self::assertIsString($raw);
        $raw[strlen($raw) - 1] = chr(ord($raw[strlen($raw) - 1]) ^ 1);
        $prefixPos = strpos($payload, ':');
        $tampered = ($prefixPos !== false ? substr($payload, 0, $prefixPos + 1) : '') . base64_encode($raw);

        $this->expectException(Throwable::class);
        $service->decrypt($tampered);
    }

    public function testGcmPayloadsDecryptAndRejectTampering(): void
    {
        $keys = app(AppKeyResolver::class);
        $service = app(PersonalData::class);
        $key = $keys->dataEncryptionKey();

        $iv = random_bytes(12);
        $tag = '';
        $ciphertext = openssl_encrypt('cpf-gcm-999', 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag);
        self::assertIsString($ciphertext);
        $gcmPayload = 'gcm:' . base64_encode($iv . $tag . $ciphertext);

        self::assertSame('cpf-gcm-999', $service->decrypt($gcmPayload));

        $this->expectException(RuntimeException::class);
        $service->decrypt('gcm:bad');
    }

    public function testDocumentHashIsKeyedAndStable(): void
    {
        $service = app(PersonalData::class);
        $hash = $service->documentHash('pf', '12345678909');

        self::assertSame($hash, $service->documentHash('pf', '12345678909'));
        self::assertNotSame($hash, $service->documentHash('pf', '12345678900'));
        self::assertNotSame($hash, $service->documentHash('pj', '12345678909'));
        self::assertNotSame(hash('sha256', 'pf|12345678909'), $hash);
    }

    public function testProductionRequiresExplicitAppAndDataKeys(): void
    {
        config([
            'app.env' => 'production',
            'app.key' => '',
            'grupizo.personal_data_key' => '',
        ]);

        $keys = new AppKeyResolver();

        try {
            $keys->appKey();
            self::fail('Expected missing APP_KEY in production to fail.');
        } catch (RuntimeException $exception) {
            self::assertStringContainsString('segurança', $exception->getMessage());
        }

        $this->expectException(RuntimeException::class);
        $keys->dataEncryptionKey();
    }
}
