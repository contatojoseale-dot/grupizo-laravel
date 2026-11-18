<?php

declare(strict_types=1);

namespace Tests\Unit\Phone;

use App\Domain\Phone\PhoneIdentity;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class PhoneIdentityTest extends TestCase
{
    /** @return iterable<string, array{string, ?string}> */
    public static function normalizations(): iterable
    {
        yield 'formatted Brazilian mobile' => ['+55 (11) 99876-5432', '5511998765432'];
        yield 'national mobile gets the country code' => ['11998765432', '5511998765432'];
        yield 'national landline gets the country code' => ['1132654321', '551132654321'];
        yield 'international prefix 00' => ['0055 11 99876 5432', '5511998765432'];
        yield 'WhatsApp JID with device suffix' => ['5511998765432:12@s.whatsapp.net', '5511998765432'];
        yield 'foreign number is kept' => ['+1 415 555 2671', '14155552671'];
        yield 'too short' => ['12345', null];
        yield 'too long' => ['1234567890123456', null];
        yield 'empty' => ['', null];
    }

    #[DataProvider('normalizations')]
    public function testNormalize(string $input, ?string $expected): void
    {
        self::assertSame($expected, PhoneIdentity::normalize($input));
    }

    public function testMobileWithAndWithoutTheNinthDigitAreEquivalent(): void
    {
        self::assertSame(['5511998765432', '551198765432'], PhoneIdentity::equivalents('5511998765432'));
        self::assertSame(['551198765432', '5511998765432'], PhoneIdentity::equivalents('551198765432'));
        self::assertSame(['5516991234567', '551691234567'], PhoneIdentity::equivalents('5516991234567'));
        self::assertSame(['551691234567', '5516991234567'], PhoneIdentity::equivalents('551691234567'));
        self::assertTrue(PhoneIdentity::equivalent('+55 11 99876-5432', '551198765432'));
        self::assertFalse(PhoneIdentity::equivalent('invalid', '5511998765432'));
        self::assertSame([], PhoneIdentity::equivalents('invalid'));
    }

    public function testLandlinesAndInternationalNumbersNeverGainANinthDigit(): void
    {
        self::assertSame(['551132654321'], PhoneIdentity::equivalents('551132654321'));
        self::assertSame(['551633334444'], PhoneIdentity::equivalents('551633334444'));
        self::assertSame(['12025550123'], PhoneIdentity::equivalents('12025550123'));
        self::assertFalse(PhoneIdentity::equivalent('551132654321', '5511932654321'));
    }

    public function testDeduplicationKeyUsesTheNineDigitForm(): void
    {
        self::assertSame('5511998765432', PhoneIdentity::deduplicationKey('551198765432'));
        self::assertSame('5511998765432', PhoneIdentity::deduplicationKey('5511998765432'));
        self::assertSame(
            PhoneIdentity::deduplicationKey('5516991234567'),
            PhoneIdentity::deduplicationKey('551691234567')
        );
        self::assertNull(PhoneIdentity::deduplicationKey('abc'));
    }

    public function testPreferredCanonicalKeepsTheNineDigitFormAndHandlesFallbacks(): void
    {
        self::assertSame('5511998765432', PhoneIdentity::preferredCanonical('5511998765432', '551198765432'));
        self::assertSame('5511998765432', PhoneIdentity::preferredCanonical('551198765432', '5511998765432'));
        self::assertSame('5521998765432', PhoneIdentity::preferredCanonical('5511998765432', '5521998765432'));
        self::assertSame('551132654321', PhoneIdentity::preferredCanonical('551132654321', '551132654321'));
        self::assertSame('5511998765432', PhoneIdentity::preferredCanonical('5511998765432', 'invalid'));
        self::assertSame('invalid', PhoneIdentity::preferredCanonical('also-invalid', 'invalid'));
    }
}
