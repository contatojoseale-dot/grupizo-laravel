<?php

declare(strict_types=1);

namespace App\Support;

use App\Domain\I18n\LocaleResolver;
use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;
use Throwable;

/**
 * Formatação regional de números, percentuais, durações e datas segundo o idioma ativo (pt-BR, en-US, es-ES).
 */
final class LocaleFormat
{
    public static function locale(?string $locale = null): string
    {
        if ($locale !== null) {
            return LocaleResolver::normalize($locale);
        }

        try {
            $active = function_exists('app') && app()->bound('config')
                ? app()->getLocale()
                : LocaleResolver::DEFAULT_UI_LOCALE;
        } catch (Throwable) {
            $active = LocaleResolver::DEFAULT_UI_LOCALE;
        }

        return LocaleResolver::normalize($active);
    }

    public static function number(int|float $value, int $decimals = 0, ?string $locale = null): string
    {
        $resolved = self::locale($locale);
        $decimalSeparator = $resolved === 'en-US' ? '.' : ',';
        $thousandsSeparator = $resolved === 'en-US' ? ',' : '.';

        return number_format((float) $value, $decimals, $decimalSeparator, $thousandsSeparator);
    }

    public static function percent(int|float $value, int $decimals = 0, ?string $locale = null): string
    {
        return self::number($value, $decimals, $locale) . '%';
    }

    public static function durationMs(int|float|null $milliseconds, int $secondsDecimals = 1, ?string $locale = null): string
    {
        if ($milliseconds === null) {
            return '—';
        }

        if ($milliseconds < 1000) {
            return self::number($milliseconds, 0, $locale) . ' ms';
        }

        return self::number($milliseconds / 1000, $secondsDecimals, $locale) . ' s';
    }

    public static function date(
        DateTimeInterface|int|string|null $value,
        ?string $locale = null,
        ?string $timezone = null,
    ): string {
        $parsed = self::parseDateTime($value, $timezone);
        if ($parsed === null) {
            return '—';
        }

        $format = self::locale($locale) === 'en-US' ? 'm/d/Y' : 'd/m/Y';

        return $parsed->format($format);
    }

    public static function time(
        DateTimeInterface|int|string|null $value,
        bool $withSeconds = false,
        ?string $locale = null,
        ?string $timezone = null,
    ): string {
        $parsed = self::parseDateTime($value, $timezone);
        if ($parsed === null) {
            return '—';
        }

        $format = self::locale($locale) === 'en-US'
            ? ($withSeconds ? 'g:i:s A' : 'g:i A')
            : ($withSeconds ? 'H:i:s' : 'H:i');

        return $parsed->format($format);
    }

    public static function dateTime(
        DateTimeInterface|int|string|null $value,
        bool $withSeconds = false,
        ?string $locale = null,
        ?string $timezone = null,
        string $separator = ' ',
    ): string {
        $parsed = self::parseDateTime($value, $timezone);
        if ($parsed === null) {
            return '—';
        }

        return self::date($parsed, $locale) . $separator . self::time($parsed, $withSeconds, $locale);
    }

    public static function dateTimeWithPreposition(
        DateTimeInterface|int|string|null $value,
        ?string $locale = null,
        ?string $timezone = null,
    ): string {
        $parsed = self::parseDateTime($value, $timezone);
        if ($parsed === null) {
            return '—';
        }

        $separator = match (self::locale($locale)) {
            'en-US' => ' at ',
            'es-ES' => ' a las ',
            default => ' às ',
        };

        return self::date($parsed, $locale) . $separator . self::time($parsed, false, $locale);
    }

    private static function parseDateTime(
        DateTimeInterface|int|string|null $value,
        ?string $timezone = null,
    ): ?DateTimeImmutable {
        if ($value === null || $value === '' || $value === 0) {
            return null;
        }

        try {
            if ($value instanceof DateTimeImmutable) {
                $parsed = $value;
            } elseif ($value instanceof DateTimeInterface) {
                $parsed = DateTimeImmutable::createFromInterface($value);
            } elseif (is_int($value)) {
                $parsed = (new DateTimeImmutable())->setTimestamp($value);
            } else {
                $trimmed = trim($value);
                if ($trimmed === '') {
                    return null;
                }
                if (ctype_digit($trimmed)) {
                    $parsed = (new DateTimeImmutable())->setTimestamp((int) $trimmed);
                } else {
                    $parsed = new DateTimeImmutable($trimmed);
                }
            }

            return $timezone !== null
                ? $parsed->setTimezone(new DateTimeZone($timezone))
                : $parsed;
        } catch (Throwable) {
            return null;
        }
    }
}
