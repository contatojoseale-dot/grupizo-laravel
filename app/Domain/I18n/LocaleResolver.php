<?php

declare(strict_types=1);

namespace App\Domain\I18n;

final class LocaleResolver
{
    public const DEFAULT_UI_LOCALE = 'pt-BR';
    public const DEFAULT_APP_LOCALE = 'pt_BR';

    /** @var array<string, string> */
    public const KNOWN = [
        'pt-BR' => 'Português (Brasil)',
        'en-US' => 'English',
        'es-ES' => 'Español',
    ];

    /** @var list<string> */
    public const ENABLED = ['pt-BR', 'en-US', 'es-ES'];

    /** @var array<string, string> */
    private const UI_TO_APP = [
        'pt-BR' => 'pt_BR',
        'en-US' => 'en_US',
        'es-ES' => 'es_ES',
    ];

    /** @var array<string, string> */
    private const APP_TO_UI = [
        'pt_BR' => 'pt-BR',
        'en_US' => 'en-US',
        'es_ES' => 'es-ES',
    ];

    public static function normalize(mixed $locale): string
    {
        if (!is_string($locale)) {
            return self::DEFAULT_UI_LOCALE;
        }

        if (isset(self::APP_TO_UI[$locale])) {
            return self::APP_TO_UI[$locale];
        }

        return isset(self::KNOWN[$locale]) ? $locale : self::DEFAULT_UI_LOCALE;
    }

    public static function enabled(mixed $locale): bool
    {
        if (!is_string($locale)) {
            return false;
        }

        $normalized = self::APP_TO_UI[$locale] ?? $locale;

        return in_array($normalized, self::ENABLED, true);
    }

    public static function toAppLocale(string $locale): string
    {
        $uiLocale = self::normalize($locale);

        return self::UI_TO_APP[$uiLocale] ?? self::DEFAULT_APP_LOCALE;
    }

    public static function toUiLocale(string $appLocale): string
    {
        return self::APP_TO_UI[$appLocale] ?? self::normalize($appLocale);
    }

    /**
     * @param array<string, mixed>|null $user
     */
    public static function resolve(?array $user, mixed $explicit, string $acceptLanguage = ''): string
    {
        if ($user !== null) {
            $saved = $user['locale'] ?? null;

            return self::enabled($saved) && is_string($saved) ? self::normalize($saved) : self::DEFAULT_UI_LOCALE;
        }

        // Even an invalid explicit choice prevents browser autodetection.
        if ($explicit !== null) {
            return self::enabled($explicit) && is_string($explicit) ? self::normalize($explicit) : self::DEFAULT_UI_LOCALE;
        }

        /** @var list<array{tag: string, q: float, index: int}> $languages */
        $languages = [];
        foreach (explode(',', substr($acceptLanguage, 0, 1024)) as $index => $part) {
            if (preg_match('/^\s*([a-z]{2,3}(?:-[a-z0-9]+)*|\*)\s*(?:;\s*q=(0(?:\.\d{1,3})?|1(?:\.0{1,3})?))?\s*$/iD', $part, $match) !== 1) {
                continue;
            }
            $quality = isset($match[2]) ? (float) $match[2] : 1.0;
            if ($quality > 0.0) {
                $languages[] = ['tag' => strtolower($match[1]), 'q' => $quality, 'index' => $index];
            }
        }

        usort(
            $languages,
            static fn (array $a, array $b): int => ($b['q'] <=> $a['q']) ?: ($a['index'] <=> $b['index'])
        );

        foreach ($languages as $language) {
            $prefix = explode('-', $language['tag'])[0];
            $candidate = match ($prefix) {
                'pt' => 'pt-BR',
                'en' => 'en-US',
                'es' => 'es-ES',
                default => null,
            };
            if ($candidate !== null && self::enabled($candidate)) {
                return $candidate;
            }
        }

        return self::DEFAULT_UI_LOCALE;
    }
}
