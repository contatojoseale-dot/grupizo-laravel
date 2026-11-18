<?php

declare(strict_types=1);

final class Config
{
    /** @var array<string, string> */
    private static array $values = [];

    public static function boot(string $root): void
    {
        self::$values = self::readEnvFile($root . DIRECTORY_SEPARATOR . '.env');
    }

    public static function get(string $key, ?string $default = null): ?string
    {
        $runtimeValue = getenv($key);
        if ($runtimeValue !== false && $runtimeValue !== '') {
            return $runtimeValue;
        }

        return self::$values[$key] ?? $default;
    }

    public static function bool(string $key, bool $default = false): bool
    {
        $value = self::get($key);
        if ($value === null || $value === '') {
            return $default;
        }

        return filter_var($value, FILTER_VALIDATE_BOOL, FILTER_NULL_ON_FAILURE) ?? $default;
    }

    public static function environment(): string
    {
        return strtolower(self::get('APP_ENV', 'local') ?? 'local');
    }

    public static function isProduction(): bool
    {
        return self::environment() === 'production';
    }

    public static function appUrl(): string
    {
        return rtrim(self::get('APP_URL', 'http://localhost:8080') ?? 'http://localhost:8080', '/');
    }

    public static function appKey(): string
    {
        $value = self::get('APP_KEY', '') ?? '';
        if (str_starts_with($value, 'base64:')) {
            $decoded = base64_decode(substr($value, 7), true);
            if ($decoded !== false && strlen($decoded) >= 32) {
                return $decoded;
            }
        }

        if (self::isProduction()) {
            throw new RuntimeException('Configuração de segurança incompleta.');
        }

        // Chave exclusivamente para a prévia local. Nunca é aceita em produção.
        return hash('sha256', 'grupizo-local-development-key', true);
    }

    public static function dataEncryptionKey(): string
    {
        $value = self::get('DATA_ENCRYPTION_KEY', '') ?? '';
        if (str_starts_with($value, 'base64:')) {
            $decoded = base64_decode(substr($value, 7), true);
            if ($decoded !== false && strlen($decoded) === 32) {
                return $decoded;
            }
        }

        if (self::isProduction()) {
            throw new RuntimeException('Configuração de proteção de dados incompleta.');
        }

        return hash('sha256', 'grupizo-local-data-encryption-key', true);
    }

    /** @return array<string, string> */
    private static function readEnvFile(string $path): array
    {
        if (!is_readable($path)) {
            return [];
        }

        $values = [];
        foreach (file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
            $line = trim($line);
            if ($line === '' || str_starts_with($line, '#') || !str_contains($line, '=')) {
                continue;
            }

            [$key, $value] = explode('=', $line, 2);
            $key = trim($key);
            $value = trim($value);
            if ($key === '') {
                continue;
            }

            if ((str_starts_with($value, '"') && str_ends_with($value, '"'))
                || (str_starts_with($value, "'") && str_ends_with($value, "'"))) {
                $value = substr($value, 1, -1);
            }

            $values[$key] = $value;
        }

        return $values;
    }
}
