<?php

declare(strict_types=1);

namespace App\Domain\Workers;

use App\Domain\Workers\Contracts\EgressPayloadCipherInterface;
use RuntimeException;

/**
 * Authenticated encryption compatible with PersonalData envelopes ("sodium:" and "gcm:")
 * so transient egress job credentials and responses never sit in plaintext in PostgreSQL.
 */
final class EgressPayloadCipher implements EgressPayloadCipherInterface
{
    public function __construct(
        private readonly ?string $configuredKey = null,
        private readonly ?bool $production = null,
    ) {
    }

    public function encrypt(string $plaintext): string
    {
        $key = $this->resolveKey();
        $nonce = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
        $ciphertext = sodium_crypto_secretbox($plaintext, $nonce, $key);

        return 'sodium:' . base64_encode($nonce . $ciphertext);
    }

    public function decrypt(string $payload): string
    {
        $key = $this->resolveKey();

        if (str_starts_with($payload, 'sodium:')) {
            $decoded = base64_decode(substr($payload, 7), true);
            if (!is_string($decoded) || strlen($decoded) <= SODIUM_CRYPTO_SECRETBOX_NONCEBYTES) {
                throw new RuntimeException('Credencial criptografada inválida.');
            }
            $nonce = substr($decoded, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
            $plaintext = sodium_crypto_secretbox_open(
                substr($decoded, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES),
                $nonce,
                $key,
            );
            if (!is_string($plaintext)) {
                throw new RuntimeException('Não foi possível abrir a credencial criptografada.');
            }

            return $plaintext;
        }

        if (str_starts_with($payload, 'gcm:')) {
            $decoded = base64_decode(substr($payload, 4), true);
            if (!is_string($decoded) || strlen($decoded) < 28) {
                throw new RuntimeException('Credencial criptografada inválida.');
            }
            $iv = substr($decoded, 0, 12);
            $tag = substr($decoded, 12, 16);
            $plaintext = openssl_decrypt(substr($decoded, 28), 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag);
            if (!is_string($plaintext)) {
                throw new RuntimeException('Não foi possível abrir a credencial criptografada.');
            }

            return $plaintext;
        }

        throw new RuntimeException('Formato de credencial criptografada não reconhecido.');
    }

    private function resolveKey(): string
    {
        $raw = $this->configuredKey ?? (is_string(config('grupizo.personal_data_key')) ? (string) config('grupizo.personal_data_key') : '');
        if (str_starts_with($raw, 'base64:')) {
            $decoded = base64_decode(substr($raw, 7), true);
            if (is_string($decoded) && strlen($decoded) === 32) {
                return $decoded;
            }
        } elseif (strlen($raw) === 32) {
            return $raw;
        }

        $isProduction = $this->production ?? (strtolower((string) config('app.env', 'local')) === 'production');
        if ($isProduction) {
            throw new RuntimeException('Configuração de proteção de dados incompleta.');
        }

        return hash('sha256', 'grupizo-local-data-encryption-key', true);
    }
}
