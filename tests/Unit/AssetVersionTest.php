<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Support\AssetVersion;
use LogicException;
use RuntimeException;
use Tests\TestCase;

final class AssetVersionTest extends TestCase
{
    public function testStylesheetScriptAndIconHelpersReturnCacheBustedUrls(): void
    {
        $urls = AssetVersion::stylesheetUrls(['base.css', 'pages/dashboard.css', 'base.css']);

        self::assertCount(2, $urls);
        self::assertStringStartsWith('/assets/css/base.css?v=', $urls[0]);
        self::assertStringStartsWith('/assets/css/pages/dashboard.css?v=', $urls[1]);
        self::assertStringStartsWith('/assets/js/i18n.js?v=', AssetVersion::scriptUrl('i18n.js'));
        self::assertStringContainsString('<svg', AssetVersion::projectIconSvg('automacao.svg'));
        self::assertSame('', AssetVersion::projectIconSvg('missing-icon.svg'));
    }

    public function testStylesheetHelperRejectsUnsafePaths(): void
    {
        $this->expectException(LogicException::class);
        AssetVersion::stylesheetUrls(['../secret.css']);
    }

    public function testStylesheetHelperThrowsWhenFileDoesNotExist(): void
    {
        $this->expectException(RuntimeException::class);
        AssetVersion::stylesheetUrls(['pages/nonexistent-page.css']);
    }
}
