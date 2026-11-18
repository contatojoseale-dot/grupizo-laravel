<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Domain\Preferences\ThemeResolver;
use PHPUnit\Framework\TestCase;

final class ThemeResolverTest extends TestCase
{
    public function testKnownThemesAreEnabledAndNormalized(): void
    {
        self::assertTrue(ThemeResolver::enabled('dark'));
        self::assertTrue(ThemeResolver::enabled('sky'));
        self::assertSame('dark', ThemeResolver::normalize('dark'));
        self::assertSame('sky', ThemeResolver::normalize('sky'));
    }

    public function testInvalidThemesFallBackToDark(): void
    {
        foreach ([null, '', 'solarized', '../dark', ['sky'], 42] as $invalid) {
            self::assertFalse(ThemeResolver::enabled($invalid));
            self::assertSame('dark', ThemeResolver::normalize($invalid));
        }
    }
}
