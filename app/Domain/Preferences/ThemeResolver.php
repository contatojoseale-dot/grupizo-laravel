<?php

declare(strict_types=1);

namespace App\Domain\Preferences;

final class ThemeResolver
{
    public const DEFAULT = 'dark';

    /** @var list<string> */
    public const KNOWN = ['dark', 'sky'];

    public static function normalize(mixed $theme): string
    {
        return is_string($theme) && in_array($theme, self::KNOWN, true) ? $theme : self::DEFAULT;
    }

    public static function enabled(mixed $theme): bool
    {
        return is_string($theme) && in_array($theme, self::KNOWN, true);
    }
}
