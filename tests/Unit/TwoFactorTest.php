<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Domain\Auth\TwoFactorService;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

final class TwoFactorTest extends TestCase
{
    /** RFC 6238 appendix B secret ("12345678901234567890") in base32. */
    private const RFC_SECRET = 'GEZDGNBVGY3TQOJQGEZDGNBVGY3TQOJQ';

    /**
     * @return iterable<string, array{int, string}>
     */
    public static function rfcVectors(): iterable
    {
        yield 'T=59' => [59, '287082'];
        yield 'T=1111111109' => [1111111109, '081804'];
        yield 'T=1234567890' => [1234567890, '005924'];
        yield 'T=2000000000' => [2000000000, '279037'];
    }

    #[DataProvider('rfcVectors')]
    public function testCodesMatchTheRfcVectors(int $time, string $expected): void
    {
        self::assertSame($expected, TwoFactorService::codeAt(self::RFC_SECRET, TwoFactorService::currentStep($time)));
    }

    public function testThirtySecondsOfClockDriftAreAccepted(): void
    {
        $now = 1_800_000_000;
        $step = TwoFactorService::currentStep($now);

        self::assertSame(
            $step - 1,
            TwoFactorService::matchStep(self::RFC_SECRET, TwoFactorService::codeAt(self::RFC_SECRET, $step - 1), null, $now)
        );
        self::assertSame(
            $step + 1,
            TwoFactorService::matchStep(self::RFC_SECRET, TwoFactorService::codeAt(self::RFC_SECRET, $step + 1), null, $now)
        );
    }

    public function testOlderCodesAreRefused(): void
    {
        $now = 1_800_000_000;
        $step = TwoFactorService::currentStep($now);

        self::assertNull(
            TwoFactorService::matchStep(self::RFC_SECRET, TwoFactorService::codeAt(self::RFC_SECRET, $step - 2), null, $now)
        );
    }

    public function testACodeCannotBeUsedTwice(): void
    {
        $now = 1_800_000_000;
        $step = TwoFactorService::currentStep($now);
        $code = TwoFactorService::codeAt(self::RFC_SECRET, $step);

        self::assertSame($step, TwoFactorService::matchStep(self::RFC_SECRET, $code, null, $now));
        self::assertNull(TwoFactorService::matchStep(self::RFC_SECRET, $code, $step, $now));
        self::assertNull(
            TwoFactorService::matchStep(self::RFC_SECRET, TwoFactorService::codeAt(self::RFC_SECRET, $step - 1), $step, $now)
        );
    }

    public function testMalformedCodesAndInvalidSecretsAreRefused(): void
    {
        foreach (['', '12345', '1234567', 'abcdef', '12 345'] as $code) {
            self::assertNull(TwoFactorService::matchStep(self::RFC_SECRET, $code, null, 59), "Accepted {$code}");
        }

        $this->expectException(InvalidArgumentException::class);
        TwoFactorService::codeAt('INVALID!SECRET!0189', 1);
    }

    public function testGeneratedSecretsProvisioningUriQrSvgAndFormattedSecret(): void
    {
        $first = TwoFactorService::generateSecret();
        $second = TwoFactorService::generateSecret();

        self::assertMatchesRegularExpression('/^[A-Z2-7]{32}$/', $first);
        self::assertNotSame($first, $second);

        $uri = TwoFactorService::provisioningUri(self::RFC_SECRET, 'dono@example.test');
        self::assertStringStartsWith('otpauth://totp/', $uri);
        self::assertStringContainsString('secret=' . self::RFC_SECRET, $uri);
        self::assertStringContainsString('issuer=Grupizo', $uri);

        $svg = TwoFactorService::qrSvg($uri);
        self::assertStringStartsNotWith('<?xml', $svg);
        self::assertStringContainsString('<svg', $svg);

        $formatted = TwoFactorService::formatSecret(self::RFC_SECRET);
        self::assertSame(self::RFC_SECRET, str_replace(' ', '', $formatted));
        self::assertStringContainsString(' ', $formatted);
    }
}
