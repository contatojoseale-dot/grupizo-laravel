<?php

declare(strict_types=1);

final class ThemeResolver
{
    public const DEFAULT = 'dark';
    public const KNOWN = ['dark', 'sky'];

    private static string $theme = self::DEFAULT;

    public static function normalize(mixed $theme): string
    {
        return is_string($theme) && in_array($theme, self::KNOWN, true) ? $theme : self::DEFAULT;
    }

    public static function enabled(mixed $theme): bool
    {
        return is_string($theme) && in_array($theme, self::KNOWN, true);
    }

    public static function initializeRequest(): void
    {
        $theme = $_COOKIE['grupizo_theme'] ?? $_SESSION['appearance_theme'] ?? null;
        if (Auth::check()) {
            try {
                $theme = AccountRepository::appearanceTheme((int) $_SESSION['auth']['id']);
            } catch (Throwable) {
                // A preferência local mantém a aplicação disponível durante deploys graduais.
            }
        }
        self::$theme = self::normalize($theme);
    }

    public static function current(): string
    {
        return self::$theme;
    }

    public static function remember(string $theme): void
    {
        if (!self::enabled($theme)) {
            throw new InvalidArgumentException('Disabled theme.');
        }
        setcookie('grupizo_theme', $theme, [
            'expires' => time() + 365 * 86400,
            'path' => '/',
            'secure' => Config::isProduction() || Security::isHttpsRequest(),
            'httponly' => true,
            'samesite' => 'Lax',
        ]);
        $_SESSION['appearance_theme'] = $theme;
        self::$theme = $theme;
    }
}
