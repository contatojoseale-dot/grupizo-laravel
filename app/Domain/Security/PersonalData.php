<?php

declare(strict_types=1);

namespace App\Domain\Security;

use RuntimeException;

final class PersonalData
{
    public function __construct(
        private readonly AppKeyResolver $keys,
    ) {
    }

    public function encrypt(string $plaintext): string
    {
        $key = $this->keys->dataEncryptionKey();
        if (function_exists('sodium_crypto_secretbox')) {
            /** @var non-empty-string $key */
            $nonce = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
            $ciphertext = sodium_crypto_secretbox($plaintext, $nonce, $key);

            return 'sodium:' . base64_encode($nonce . $ciphertext);
        }

        if (function_exists('openssl_encrypt')) {
            $iv = random_bytes(12);
            $tag = '';
            $ciphertext = openssl_encrypt($plaintext, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag);
            if (!is_string($ciphertext) || !is_string($tag) || strlen($tag) !== 16) {
                throw new RuntimeException('Não foi possível criptografar os dados pessoais.');
            }

            return 'gcm:' . base64_encode($iv . $tag . $ciphertext);
        }

        throw new RuntimeException('Extensão de criptografia indisponível.');
    }

    /**
     * Decrypts only authenticated ciphertexts produced by encrypt().
     */
    public function decrypt(string $payload): string
    {
        $key = $this->keys->dataEncryptionKey();
        if (str_starts_with($payload, 'sodium:') && function_exists('sodium_crypto_secretbox_open')) {
            /** @var non-empty-string $key */
            $decoded = base64_decode(substr($payload, 7), true);
            if (!is_string($decoded) || strlen($decoded) <= SODIUM_CRYPTO_SECRETBOX_NONCEBYTES) {
                throw new RuntimeException('Credencial criptografada inválida.');
            }
            $nonce = substr($decoded, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
            /** @var non-empty-string $nonce */
            $plaintext = sodium_crypto_secretbox_open(substr($decoded, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES), $nonce, $key);
            if (!is_string($plaintext)) {
                throw new RuntimeException('Não foi possível abrir a credencial criptografada.');
            }

            return $plaintext;
        }

        if (str_starts_with($payload, 'gcm:') && function_exists('openssl_decrypt')) {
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

        if (str_starts_with($payload, 'dev-auth:') && !$this->keys->isProduction()) {
            $decoded = base64_decode(substr($payload, 9), true);
            if (!is_string($decoded) || strlen($decoded) < 56) {
                throw new RuntimeException('Credencial criptografada inválida.');
            }
            $nonce = substr($decoded, 0, 24);
            $tag = substr($decoded, 24, 32);
            $ciphertext = substr($decoded, 56);
            if (!hash_equals($tag, hash_hmac('sha256', $nonce . $ciphertext, $key, true))) {
                throw new RuntimeException('Credencial criptografada inválida.');
            }

            return $this->xorStream($ciphertext, $key, $nonce);
        }

        throw new RuntimeException('Formato de credencial criptografada não reconhecido.');
    }

    public function documentHash(string $personType, string $document): string
    {
        return hash_hmac('sha256', $personType . '|' . $document, $this->keys->appKey());
    }

    private function xorStream(string $value, string $key, string $nonce): string
    {
        $output = '';
        $length = strlen($value);
        for ($offset = 0, $counter = 0; $offset < $length; $offset += 32, $counter++) {
            $block = hash_hmac('sha256', $nonce . pack('N', $counter), $key, true);
            $chunk = substr($value, $offset, 32);
            $output .= $chunk ^ substr($block, 0, strlen($chunk));
        }

        return $output;
    }
}
