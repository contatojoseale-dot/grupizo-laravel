<?php

declare(strict_types=1);

namespace Tests\Unit\Support;

use App\Support\HumanBytes;
use App\Support\LocaleFormat;
use DateTimeImmutable;
use DateTimeZone;
use Tests\TestCase;

final class LocaleFormatTest extends TestCase
{
    public function testFormatsNumbersPercentagesAndDurationsPerLocale(): void
    {
        self::assertSame('1.234', LocaleFormat::number(1234, 0, 'pt-BR'));
        self::assertSame('1,234', LocaleFormat::number(1234, 0, 'en-US'));
        self::assertSame('1.234', LocaleFormat::number(1234, 0, 'es-ES'));

        self::assertSame('0,0%', LocaleFormat::percent(0.0, 1, 'pt-BR'));
        self::assertSame('0.0%', LocaleFormat::percent(0.0, 1, 'en-US'));
        self::assertSame('0,0%', LocaleFormat::percent(0.0, 1, 'es-ES'));

        self::assertSame('12,5%', LocaleFormat::percent(12.5, 1, 'pt-BR'));
        self::assertSame('12.5%', LocaleFormat::percent(12.5, 1, 'en-US'));

        self::assertSame('2,4 s', LocaleFormat::durationMs(2400, 1, 'pt-BR'));
        self::assertSame('2.4 s', LocaleFormat::durationMs(2400, 1, 'en-US'));
        self::assertSame('2,4 s', LocaleFormat::durationMs(2400, 1, 'es-ES'));
        self::assertSame('—', LocaleFormat::durationMs(null, 1, 'en-US'));

        app()->setLocale('en_US');
        self::assertSame('1.5 KB', HumanBytes::format(1536));
        app()->setLocale('pt_BR');
        self::assertSame('1,5 KB', HumanBytes::format(1536));
    }

    public function testFormatsDatesAndTimesPerLocale(): void
    {
        $moment = new DateTimeImmutable('2026-11-27 23:23:05', new DateTimeZone('America/Sao_Paulo'));

        self::assertSame('27/11/2026', LocaleFormat::date($moment, 'pt-BR'));
        self::assertSame('11/27/2026', LocaleFormat::date($moment, 'en-US'));
        self::assertSame('27/11/2026', LocaleFormat::date($moment, 'es-ES'));

        self::assertSame('23:23', LocaleFormat::time($moment, false, 'pt-BR'));
        self::assertSame('11:23 PM', LocaleFormat::time($moment, false, 'en-US'));
        self::assertSame('23:23', LocaleFormat::time($moment, false, 'es-ES'));

        self::assertSame('27/11/2026 23:23:05', LocaleFormat::dateTime($moment, true, 'pt-BR'));
        self::assertSame('11/27/2026 11:23:05 PM', LocaleFormat::dateTime($moment, true, 'en-US'));
        self::assertSame('27/11/2026 23:23:05', LocaleFormat::dateTime($moment, true, 'es-ES'));

        self::assertSame('27/11/2026 às 23:23', LocaleFormat::dateTimeWithPreposition($moment, 'pt-BR'));
        self::assertSame('11/27/2026 at 11:23 PM', LocaleFormat::dateTimeWithPreposition($moment, 'en-US'));
        self::assertSame('27/11/2026 a las 23:23', LocaleFormat::dateTimeWithPreposition($moment, 'es-ES'));

        self::assertSame('—', LocaleFormat::date(null, 'en-US'));
        self::assertSame('—', LocaleFormat::dateTime('', false, 'en-US'));
    }
}
