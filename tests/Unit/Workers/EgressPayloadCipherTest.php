<?php

declare(strict_types=1);

namespace Tests\Unit\Workers;

use App\Domain\Workers\EgressPayloadCipher;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class EgressPayloadCipherTest extends TestCase
{
    public function testEncryptAndDecryptRoundTripWithLocalFallbackKey(): void
    {
        $cipher = new EgressPayloadCipher(configuredKey: '', production: false);

        $encrypted = $cipher->encrypt('{"secret":"smtp-password-123"}');

        self::assertStringStartsWith('sodium:', $encrypted);
        self::assertStringNotContainsString('smtp-password-123', $encrypted);
        self::assertSame('{"secret":"smtp-password-123"}', $cipher->decrypt($encrypted));
    }

    public function testEncryptAndDecryptWithExplicitBase64KeyInProductionMode(): void
    {
        $rawKey = random_bytes(32);
        $cipher = new EgressPayloadCipher(
            configuredKey: 'base64:' . base64_encode($rawKey),
            production: true,
        );

        $encrypted = $cipher->encrypt('sensitive-payload');

        self::assertSame('sensitive-payload', $cipher->decrypt($encrypted));
    }

    public function testDecryptOpensAes256GcmCompatibilityEnvelope(): void
    {
        $rawKey = random_bytes(32);
        $iv = random_bytes(12);
        $tag = '';
        $ciphertext = openssl_encrypt('legacy-gcm-payload', 'aes-256-gcm', $rawKey, OPENSSL_RAW_DATA, $iv, $tag);
        self::assertIsString($ciphertext);

        $envelope = 'gcm:' . base64_encode($iv . $tag . $ciphertext);
        $cipher = new EgressPayloadCipher(
            configuredKey: 'base64:' . base64_encode($rawKey),
            production: true,
        );

        self::assertSame('legacy-gcm-payload', $cipher->decrypt($envelope));
    }

    public function testProductionWithoutValidKeyThrowsRuntimeException(): void
    {
        $cipher = new EgressPayloadCipher(configuredKey: 'invalid', production: true);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Configuração de proteção de dados incompleta.');

        $cipher->encrypt('blocked');
    }

    public function testTamperedSodiumEnvelopeFailsAuthentication(): void
    {
        $cipher = new EgressPayloadCipher(configuredKey: '', production: false);
        $encrypted = $cipher->encrypt('authentic-payload');
        $raw = base64_decode(substr($encrypted, 7), true);
        self::assertIsString($raw);
        $tampered = 'sodium:' . base64_encode(substr($raw, 0, -1) . (~substr($raw, -1)));

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Não foi possível abrir a credencial criptografada.');

        $cipher->decrypt($tampered);
    }

    public function testMalformedAndUnknownEnvelopesAreRejected(): void
    {
        $cipher = new EgressPayloadCipher(configuredKey: '', production: false);

        try {
            $cipher->decrypt('sodium:short');
            self::fail('Expected short sodium envelope to fail.');
        } catch (RuntimeException $exception) {
            self::assertSame('Credencial criptografada inválida.', $exception->getMessage());
        }

        try {
            $cipher->decrypt('gcm:short');
            self::fail('Expected short gcm envelope to fail.');
        } catch (RuntimeException $exception) {
            self::assertSame('Credencial criptografada inválida.', $exception->getMessage());
        }

        try {
            $cipher->decrypt('gcm:' . base64_encode(str_repeat('a', 40)));
            self::fail('Expected invalid gcm tag to fail.');
        } catch (RuntimeException $exception) {
            self::assertSame('Não foi possível abrir a credencial criptografada.', $exception->getMessage());
        }

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Formato de credencial criptografada não reconhecido.');
        $cipher->decrypt('plain:abc');
    }
}
