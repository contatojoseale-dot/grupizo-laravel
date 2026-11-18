<?php

declare(strict_types=1);

namespace Tests\Unit\Support;

use App\Support\HumanBytes;
use PHPUnit\Framework\TestCase;

final class HumanBytesTest extends TestCase
{
    public function testFormatsLikeTheOriginalWorkerPanel(): void
    {
        self::assertSame('—', HumanBytes::format(null));
        self::assertSame('0 B', HumanBytes::format(0));
        self::assertSame('512 B', HumanBytes::format(512));
        self::assertSame('1,5 KB', HumanBytes::format(1536));
        self::assertSame('150 MB', HumanBytes::format(150 * 1024 * 1024));
        self::assertSame('4,0 GB', HumanBytes::format(4294967296));
        self::assertSame('2.048 TB', HumanBytes::format(2048.0 * 1024 ** 4));
    }
}
