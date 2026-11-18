<?php

declare(strict_types=1);

/** Text-only dictionaries. Escaping remains the responsibility of the output layer. */
final class Translation
{
    public const DEFAULT_LOCALE = 'pt-BR';
    public const FALLBACK_LOCALE = 'pt-BR';

    private static string $directory = '';
    private static string $locale = self::DEFAULT_LOCALE;
    /** @var array<string, array<string, mixed>> */
    private static array $catalogues = [];

    public static function boot(string $directory, string $locale = self::DEFAULT_LOCALE): void
    {
        self::$directory = rtrim($directory, '/\\');
        self::$catalogues = [];
        self::setLocale($locale);
    }

    public static function setLocale(string $locale): void
    {
        // Only centrally known identifiers may become catalogue paths.
        self::$locale = LocaleResolver::normalize($locale);
    }

    public static function locale(): string
    {
        return self::$locale;
    }

    /** @param array<string, scalar|null> $parameters */
    public static function text(string $key, array $parameters = []): string
    {
        $value = self::lookup($key);
        return self::interpolate(is_string($value) ? $value : $key, $parameters);
    }

    /** @param array<string, scalar|null> $parameters */
    public static function plural(string $key, int $count, array $parameters = []): string
    {
        $form = $count === 1 ? 'one' : 'other';
        $value = self::lookup($key . '.' . $form);
        $text = is_string($value) ? $value : $key;
        return self::interpolate($text, ['count' => $count] + $parameters);
    }

    /** @param list<string> $keys @return array<string, string> */
    public static function clientMessages(array $keys): array
    {
        $messages = [];
        foreach (array_unique($keys) as $key) {
            $messages[$key] = self::text($key);
        }
        return $messages;
    }

    private static function lookup(string $key): mixed
    {
        // Existing MCP permission identifiers contain camelCase. Keep the module
        // lowercase/path-safe while allowing those exact dictionary segments.
        if (preg_match('/^[a-z][a-z0-9_]*(?:\.[a-zA-Z][a-zA-Z0-9_]*)+$/D', $key) !== 1) {
            return null;
        }
        $segments = explode('.', $key);
        $module = array_shift($segments);
        foreach (array_unique([self::$locale, self::FALLBACK_LOCALE]) as $locale) {
            $catalogueKey = $locale . '/' . $module;
            if (!array_key_exists($catalogueKey, self::$catalogues)) {
                $path = self::$directory . '/' . $catalogueKey . '.php';
                $catalogue = is_file($path) ? require $path : [];
                self::$catalogues[$catalogueKey] = is_array($catalogue) ? $catalogue : [];
            }
            $value = self::$catalogues[$catalogueKey];
            foreach ($segments as $segment) {
                if (!is_array($value) || !array_key_exists($segment, $value)) {
                    $value = null;
                    break;
                }
                $value = $value[$segment];
            }
            if (is_string($value) || is_array($value)) {
                return $value;
            }
        }
        // A missing key is identifiable and cannot break the page.
        return null;
    }

    /** @param array<string, scalar|null> $parameters */
    private static function interpolate(string $text, array $parameters): string
    {
        $replacements = [];
        foreach ($parameters as $name => $value) {
            $replacements[':' . $name] = (string) $value;
        }
        return strtr($text, $replacements);
    }
}

/** @param array<string, scalar|null> $parameters */
function __(string $key, array $parameters = []): string
{
    return Translation::text($key, $parameters);
}

/** @param array<string, scalar|null> $parameters */
function __n(string $key, int $count, array $parameters = []): string
{
    return Translation::plural($key, $count, $parameters);
}
