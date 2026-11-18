<?php

declare(strict_types=1);

final class LocaleResolver
{
    public const KNOWN = ['pt-BR' => 'Português (Brasil)', 'en-US' => 'English', 'es-ES' => 'Español'];
    public const ENABLED = ['pt-BR', 'en-US', 'es-ES'];

    public static function normalize(mixed $locale): string
    {
        return is_string($locale) && isset(self::KNOWN[$locale]) ? $locale : 'pt-BR';
    }

    public static function enabled(mixed $locale): bool
    {
        return is_string($locale) && in_array($locale, self::ENABLED, true);
    }

    public static function resolve(?array $user, mixed $explicit, string $acceptLanguage = '', bool $admin = false): string
    {
        if ($admin) {
            return 'pt-BR';
        }
        if ($user !== null) {
            return self::enabled($user['locale'] ?? null) ? $user['locale'] : 'pt-BR';
        }
        // Even an invalid explicit choice prevents browser autodetection.
        if ($explicit !== null) {
            return self::enabled($explicit) ? $explicit : 'pt-BR';
        }
        $languages = [];
        foreach (explode(',', substr($acceptLanguage, 0, 1024)) as $index => $part) {
            if (!preg_match('/^\s*([a-z]{2,3}(?:-[a-z0-9]+)*|\*)\s*(?:;\s*q=(0(?:\.\d{1,3})?|1(?:\.0{1,3})?))?\s*$/iD', $part, $match)) {
                continue;
            }
            $quality = isset($match[2]) ? (float) $match[2] : 1.0;
            if ($quality > 0) {
                $languages[] = ['tag' => strtolower($match[1]), 'q' => $quality, 'index' => $index];
            }
        }
        usort($languages, static fn (array $a, array $b): int => ($b['q'] <=> $a['q']) ?: ($a['index'] <=> $b['index']));
        foreach ($languages as $language) {
            $locale = match (explode('-', $language['tag'])[0]) {
                'pt' => 'pt-BR', 'en' => 'en-US', 'es' => 'es-ES', default => null
            };
            if (self::enabled($locale)) {
                return $locale;
            }
        }
        return 'pt-BR';
    }

    public static function initializeRequest(): void
    {
        $path = (string) parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH);
        $admin = defined('APP_ADMIN_REQUEST') || $path === '/admin' || str_starts_with($path, '/admin/');
        $user = null;
        if (!$admin && Auth::check()) {
            $candidate = UserRepository::findById((int) $_SESSION['auth']['id']);
            if (is_array($candidate) && $candidate['email_verified_at'] !== null
                && (int) $candidate['session_version'] === (int) $_SESSION['auth']['session_version']) {
                $user = $candidate;
            }
        }
        Translation::setLocale(self::resolve($user, $_COOKIE['grupizo_locale'] ?? $_SESSION['locale'] ?? null, (string) ($_SERVER['HTTP_ACCEPT_LANGUAGE'] ?? ''), $admin));
    }

    public static function remember(string $locale): void
    {
        if (!self::enabled($locale)) {
            throw new InvalidArgumentException('Disabled locale.');
        }
        setcookie('grupizo_locale', $locale, [
            'expires' => time() + 365 * 86400, 'path' => '/',
            'secure' => Config::isProduction() || Security::isHttpsRequest(),
            'httponly' => true, 'samesite' => 'Lax',
        ]);
        $_SESSION['locale'] = $locale;
    }
}
