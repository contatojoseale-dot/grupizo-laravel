<?php

declare(strict_types=1);

namespace App\Domain\Mcp;

use App\Support\LegacyConfig;
use RuntimeException;

final class McpOAuthMaterial
{
    private const PRIVATE_KEY = 'private.pem';
    private const PUBLIC_KEY = 'public.pem';
    private const ENCRYPTION_KEY = 'encryption.key';

    /** @return array{private: string, public: string, encryption: ?string} */
    public function settings(): array
    {
        $private = LegacyConfig::get('MCP_OAUTH_PRIVATE_KEY_PATH');
        $public = LegacyConfig::get('MCP_OAUTH_PUBLIC_KEY_PATH');
        $encryption = LegacyConfig::get('MCP_OAUTH_ENCRYPTION_KEY');
        if ($private === null && $public === null && $encryption === null) {
            $directory = $this->root() . '/managed';

            return ['private' => $directory . '/' . self::PRIVATE_KEY, 'public' => $directory . '/' . self::PUBLIC_KEY, 'encryption' => null];
        }
        if ($private === null || $public === null || $encryption === null) {
            throw new RuntimeException('MCP OAuth requires all three explicit settings or none of them.');
        }

        return ['private' => $private, 'public' => $public, 'encryption' => $encryption];
    }

    public function encryptionKey(#[\SensitiveParameter] ?string $configured): string
    {
        $value = $configured ?? $this->readManaged(self::ENCRYPTION_KEY);
        if (str_starts_with($value, 'base64:')) {
            $value = substr($value, 7);
        }
        $key = base64_decode($value, true);
        if ($key === false || strlen($key) !== 32) {
            throw new RuntimeException('MCP OAuth encryption key must contain 32 base64-encoded bytes.');
        }

        return $key;
    }

    public function readManagedSigningKey(bool $private): string
    {
        return $this->readManaged($private ? self::PRIVATE_KEY : self::PUBLIC_KEY);
    }

    public function provision(): void
    {
        $settings = $this->settings();
        if ($settings['encryption'] !== null) {
            $this->validatePair($this->readExplicitKey($settings['private']), $this->readExplicitKey($settings['public']));
            $this->encryptionKey($settings['encryption']);

            return;
        }

        $root = $this->root();
        if (!is_dir($root) && !@mkdir($root, 0700) && !is_dir($root)) {
            throw new RuntimeException('Cannot create the private MCP OAuth directory in storage.');
        }
        $this->requirePrivateDirectory($root);
        $lockPath = $root . '/.bootstrap.lock';
        if (is_link($lockPath) || (file_exists($lockPath) && !is_file($lockPath))) {
            throw new RuntimeException('Unexpected MCP OAuth lock file.');
        }
        $oldMask = umask(0077);
        try {
            $lock = @fopen($lockPath, 'c');
        } finally {
            umask($oldMask);
        }
        if ($lock === false) {
            throw new RuntimeException('Cannot open the MCP OAuth installation lock.');
        }
        try {
            if (!flock($lock, LOCK_EX)) {
                throw new RuntimeException('Cannot acquire the MCP OAuth installation lock.');
            }
            $this->provisionManaged($root);
        } finally {
            fclose($lock);
        }
    }

    private function provisionManaged(string $root): void
    {
        clearstatcache();
        foreach ([self::PRIVATE_KEY, self::PUBLIC_KEY, self::ENCRYPTION_KEY] as $name) {
            if (file_exists($root . '/' . $name) || is_link($root . '/' . $name)) {
                throw new RuntimeException('Existing MCP OAuth files require explicit configuration. They were preserved.');
            }
        }
        $managed = $root . '/managed';
        if (file_exists($managed) || is_link($managed)) {
            $this->validatePair($this->readManagedSigningKey(true), $this->readManagedSigningKey(false));
            $this->encryptionKey(null);

            return;
        }

        $key = @openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_RSA, 'private_key_bits' => 2048]);
        $private = '';
        if ($key === false || !@openssl_pkey_export($key, $private) || ($details = openssl_pkey_get_details($key)) === false) {
            throw new RuntimeException('Cannot generate MCP OAuth signing keys using OpenSSL.');
        }
        $stage = $root . '/.pending-' . bin2hex(random_bytes(16));
        if (!@mkdir($stage, 0700)) {
            throw new RuntimeException('Cannot stage the MCP OAuth installation files.');
        }
        try {
            $this->write($stage . '/' . self::PRIVATE_KEY, $private);
            $this->write($stage . '/' . self::PUBLIC_KEY, $details['key']);
            $this->write($stage . '/' . self::ENCRYPTION_KEY, base64_encode(random_bytes(32)));
            if (!@rename($stage, $managed)) {
                throw new RuntimeException('Cannot publish the MCP OAuth installation files.');
            }
        } finally {
            if (is_dir($stage)) {
                foreach ([self::PRIVATE_KEY, self::PUBLIC_KEY, self::ENCRYPTION_KEY] as $name) {
                    if (is_file($stage . '/' . $name)) {
                        unlink($stage . '/' . $name);
                    }
                }
                rmdir($stage);
            }
        }
    }

    private function write(string $path, #[\SensitiveParameter] string $value): void
    {
        $mask = umask(0077);
        try {
            if (@file_put_contents($path, $value) !== strlen($value) || !@chmod($path, 0600)) {
                throw new RuntimeException('Cannot write a private MCP OAuth installation file.');
            }
        } finally {
            umask($mask);
        }
    }

    private function readManaged(string $name): string
    {
        $root = $this->root();
        $directory = $root . '/managed';
        $this->requirePrivateDirectory($root);
        $this->requirePrivateDirectory($directory);
        $path = $directory . '/' . $name;
        if (is_link($path) || !is_file($path) || (PHP_OS_FAMILY !== 'Windows' && (fileperms($path) & 0777) !== 0600)) {
            throw new RuntimeException('MCP OAuth managed files are incomplete or have unsafe permissions.');
        }

        return $this->read($path);
    }

    private function requirePrivateDirectory(string $directory): void
    {
        if (is_link($directory) || !is_dir($directory) || !is_readable($directory)
            || (PHP_OS_FAMILY !== 'Windows' && (fileperms($directory) & 0777) !== 0700)) {
            throw new RuntimeException('MCP OAuth requires private directories with mode 0700.');
        }
    }

    private function readExplicitKey(string $path): string
    {
        $contents = $this->read($path);
        if (PHP_OS_FAMILY !== 'Windows' && !in_array(fileperms($path) & 0777, [0400, 0440, 0600, 0640, 0660], true)) {
            throw new RuntimeException('Explicit MCP OAuth signing keys require restricted file permissions.');
        }

        return $contents;
    }

    private function read(string $path): string
    {
        $contents = is_file($path) ? @file_get_contents($path) : false;
        if (!is_string($contents) || $contents === '') {
            throw new RuntimeException('An MCP OAuth file is missing, empty or unreadable.');
        }

        return $contents;
    }

    private function validatePair(#[\SensitiveParameter] string $private, string $public): void
    {
        $signingKey = @openssl_pkey_get_private($private);
        $verificationKey = @openssl_pkey_get_public($public);
        $signing = $signingKey === false ? false : openssl_pkey_get_details($signingKey);
        $verification = $verificationKey === false ? false : openssl_pkey_get_details($verificationKey);
        if ($signing === false || $verification === false || $signing['type'] !== OPENSSL_KEYTYPE_RSA
            || $signing['bits'] < 2048 || !hash_equals($signing['key'], $verification['key'])) {
            throw new RuntimeException('MCP OAuth requires a matching RSA signing pair of at least 2048 bits.');
        }
    }

    private function root(): string
    {
        return storage_path('mcp-oauth');
    }
}
