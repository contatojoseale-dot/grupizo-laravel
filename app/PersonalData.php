<?php

declare(strict_types=1);

final class PersonalData
{
    public static function encrypt(string $plaintext): string
    {
        $key = Config::dataEncryptionKey();
        if (function_exists('sodium_crypto_secretbox')) {
            $nonce = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
            $ciphertext = sodium_crypto_secretbox($plaintext, $nonce, $key);
            return 'sodium:' . base64_encode($nonce . $ciphertext);
        }

        if (function_exists('openssl_encrypt')) {
            $iv = random_bytes(12);
            $tag = '';
            $ciphertext = openssl_encrypt($plaintext, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag);
            if (!is_string($ciphertext) || strlen($tag) !== 16) {
                throw new RuntimeException('Não foi possível criptografar os dados pessoais.');
            }
            return 'gcm:' . base64_encode($iv . $tag . $ciphertext);
        }

        if (!Config::isProduction()) {
            $nonce = random_bytes(24);
            $ciphertext = self::xorStream($plaintext, $key, $nonce);
            $tag = hash_hmac('sha256', $nonce . $ciphertext, $key, true);
            return 'dev-auth:' . base64_encode($nonce . $tag . $ciphertext);
        }

        throw new RuntimeException('Extensão de criptografia indisponível.');
    }

    /**
     * Reverte somente valores produzidos por encrypt(). É usada por
     * integrações server-side para manter refresh tokens fora do texto puro.
     */
    public static function decrypt(string $payload): string
    {
        $key = Config::dataEncryptionKey();
        if (str_starts_with($payload, 'sodium:') && function_exists('sodium_crypto_secretbox_open')) {
            $decoded = base64_decode(substr($payload, 7), true);
            if (!is_string($decoded) || strlen($decoded) <= SODIUM_CRYPTO_SECRETBOX_NONCEBYTES) {
                throw new RuntimeException('Credencial criptografada inválida.');
            }
            $nonce = substr($decoded, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
            $plaintext = sodium_crypto_secretbox_open(substr($decoded, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES), $nonce, $key);
            if (!is_string($plaintext)) {
                throw new RuntimeException('Não foi possível abrir a credencial criptografada.');
            }
            return $plaintext;
        }

        if (str_starts_with($payload, 'gcm:') && function_exists('openssl_decrypt')) {
            $decoded = base64_decode(substr($payload, 4), true);
            if (!is_string($decoded) || strlen($decoded) <= 28) {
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

        if (str_starts_with($payload, 'dev-auth:') && !Config::isProduction()) {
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
            return self::xorStream($ciphertext, $key, $nonce);
        }

        throw new RuntimeException('Formato de credencial criptografada não reconhecido.');
    }

    public static function documentHash(string $personType, string $document): string
    {
        return hash_hmac('sha256', $personType . '|' . $document, Config::appKey());
    }

    private static function xorStream(string $value, string $key, string $nonce): string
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
