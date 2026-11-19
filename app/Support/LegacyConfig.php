<?php

declare(strict_types=1);

namespace App\Support;

use App\Domain\Security\AppKeyResolver;

/**
 * As leituras de configuração do original (antes a classe Config), para os domínios portados de automações e MCP.
 *
 * Os valores vêm de config('grupizo.legacy_env'), preenchido a partir do .env em config/grupizo.php: assim continuam
 * valendo com o cache de configuração do Laravel (env() fora dos arquivos de config volta vazio com o cache ativo).
 */
final class LegacyConfig
{
    public static function get(string $key, ?string $default = null): ?string
    {
        $value = config('grupizo.legacy_env.' . $key);
        if ($value === null || $value === '') {
            return $default;
        }

        return is_scalar($value) ? (string) $value : $default;
    }

    public static function bool(string $key, bool $default = false): bool
    {
        $value = config('grupizo.legacy_env.' . $key);
        if ($value === null || $value === '') {
            return $default;
        }
        if (is_bool($value)) {
            return $value;
        }

        return in_array(strtolower(trim((string) (is_scalar($value) ? $value : ''))), ['1', 'true', 'yes', 'on'], true);
    }

    public static function appUrl(): string
    {
        return rtrim((string) config('app.url', ''), '/');
    }

    public static function appKey(): string
    {
        return app(AppKeyResolver::class)->appKey();
    }

    public static function dataEncryptionKey(): string
    {
        return app(AppKeyResolver::class)->dataEncryptionKey();
    }
}
