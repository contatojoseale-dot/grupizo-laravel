<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Domain\I18n\LocaleResolver;
use PHPUnit\Framework\TestCase;

final class LocaleResolverTest extends TestCase
{
    public function testKnownLocalesNormalizeAndMapBetweenUiAndAppTags(): void
    {
        foreach (['pt-BR' => 'pt_BR', 'en-US' => 'en_US', 'es-ES' => 'es_ES'] as $ui => $app) {
            self::assertSame($ui, LocaleResolver::normalize($ui));
            self::assertSame($ui, LocaleResolver::normalize($app));
            self::assertTrue(LocaleResolver::enabled($ui));
            self::assertTrue(LocaleResolver::enabled($app));
            self::assertSame($app, LocaleResolver::toAppLocale($ui));
            self::assertSame($ui, LocaleResolver::toUiLocale($app));
        }
    }

    public function testUntrustedInputsNeverEscapeKnownCatalogues(): void
    {
        foreach ([null, '', '../../.env', 'de-DE', ['pt-BR'], 123] as $invalid) {
            self::assertFalse(LocaleResolver::enabled($invalid));
            self::assertSame('pt-BR', LocaleResolver::normalize($invalid));
            self::assertSame('pt-BR', LocaleResolver::resolve(['locale' => $invalid], null, 'en-US'));
        }
    }

    public function testResolutionPrecedenceMatchesReferenceBehaviour(): void
    {
        foreach (['pt-BR', 'en-US', 'es-ES'] as $locale) {
            self::assertSame($locale, LocaleResolver::resolve(null, $locale, 'pt-BR'));
        }

        self::assertSame('pt-BR', LocaleResolver::resolve(null, 'de-DE', 'en-US'), 'Invalid explicit choice prevents browser autodetect');
        self::assertSame('en-US', LocaleResolver::resolve(null, null, 'en-US;q=0.9,pt-BR;q=0.8'));
        self::assertSame('es-ES', LocaleResolver::resolve(null, null, 'es-ES'));
        self::assertSame('pt-BR', LocaleResolver::resolve(null, null, 'de-DE'));
        self::assertSame('pt-BR', LocaleResolver::resolve(['locale' => 'pt-BR'], 'en-US', 'es-ES'), 'Authenticated user locale wins');
        self::assertSame('en-US', LocaleResolver::resolve(['locale' => 'en-US'], null));
    }
}
