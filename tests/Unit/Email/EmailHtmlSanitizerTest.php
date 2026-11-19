<?php

declare(strict_types=1);

namespace Tests\Unit\Email;

use App\Domain\Email\EmailHtmlSanitizer;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** E-mail templates are written by organization members and sent to contacts: nothing executable may survive. */
final class EmailHtmlSanitizerTest extends TestCase
{
    /** @return iterable<string, array{string, string}> */
    public static function dangerousInput(): iterable
    {
        yield 'script tag' => ['<p>Oi</p><script>alert(1)</script>', 'alert'];
        yield 'inline event handler' => ['<img src="https://example.test/a.png" onerror="alert(1)">', 'onerror'];
        yield 'javascript link' => ['<a href="javascript:alert(1)">x</a>', 'javascript'];
        yield 'javascript link with whitespace' => ["<a href=\"java\tscript:alert(1)\">x</a>", 'script:'];
        yield 'iframe' => ['<iframe src="https://evil.test"></iframe>', 'iframe'];
        yield 'form' => ['<form action="https://evil.test"><input name="password"></form>', 'password'];
        yield 'svg with script' => ['<svg><script>alert(1)</script></svg>', 'alert'];
        yield 'css expression' => ['<p style="width: expression(alert(1))">x</p>', 'expression'];
        yield 'css url' => ['<p style="background: url(https://evil.test/track)">x</p>', 'url('];
        yield 'data URL image' => ['<img src="data:text/html;base64,PHNjcmlwdD4=">', 'data:'];
    }

    #[DataProvider('dangerousInput')]
    public function testDangerousContentIsRemoved(string $html, string $forbidden): void
    {
        self::assertStringNotContainsStringIgnoringCase($forbidden, EmailHtmlSanitizer::clean($html));
    }

    public function testSafeFormattingIsKept(): void
    {
        $clean = EmailHtmlSanitizer::clean('<p style="color: #333"><strong>Olá</strong> <a href="https://grupizo.test">site</a></p>');

        self::assertStringContainsString('<strong>Olá</strong>', $clean);
        self::assertStringContainsString('href="https://grupizo.test"', $clean);
        self::assertStringContainsString('style="color: #333"', $clean);
    }

    public function testUnknownTagsKeepTheirText(): void
    {
        self::assertSame('<p>texto</p>', EmailHtmlSanitizer::clean('<section><p>texto</p></section>'));
    }

    public function testLinksOpeningANewTabCannotReachTheOpener(): void
    {
        self::assertStringContainsString('rel="noopener noreferrer"', EmailHtmlSanitizer::clean('<a href="https://grupizo.test" target="_blank">x</a>'));
    }

    public function testTemplateVariablesInLinksSurvive(): void
    {
        self::assertStringContainsString('href="{{link}}"', EmailHtmlSanitizer::clean('<a href="{{link}}">x</a>'));
    }

    public function testOversizedHtmlIsRejected(): void
    {
        $this->expectException(LogicException::class);
        EmailHtmlSanitizer::clean(str_repeat('a', 60001));
    }

    public function testEmptyInputReturnsEmptyHtml(): void
    {
        self::assertSame('', EmailHtmlSanitizer::clean(" \0 \n"));
    }

    public function testLimitCountsUtf8CharactersRatherThanBytes(): void
    {
        $html = str_repeat('á', 60000);

        self::assertSame($html, EmailHtmlSanitizer::clean($html));
    }
}
