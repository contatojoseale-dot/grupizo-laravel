<?php

declare(strict_types=1);

namespace Tests\Unit\Phone;

use App\Domain\Phone\PhoneFormatter;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class PhoneFormatterTest extends TestCase
{
    /** @return iterable<string, array{?string, string}> */
    public static function formattedPhones(): iterable
    {
        yield 'Brazilian 13-digit mobile' => ['5511999999999', '+55 (11) 99999-9999'];
        yield 'Brazilian 12-digit landline' => ['551133334444', '+55 (11) 3333-4444'];
        yield 'Brazilian national 11-digit mobile' => ['21988887777', '+55 (21) 98888-7777'];
        yield 'Brazilian national 10-digit landline' => ['2133334444', '+55 (21) 3333-4444'];
        yield 'International 00 prefix' => ['005516991234567', '+55 (16) 99123-4567'];
        yield 'NANP +1 number' => ['12025550123', '+1 (202) 555-0123'];
        yield 'Portugal 3-digit country code with 9-digit national' => ['351912345678', '+351 912 345 678'];
        yield 'UK 2-digit country code with 10-digit national' => ['447911123456', '+44 791 112 3456'];
        yield '4-digit national number' => ['3511234', '+351 1234'];
        yield '5-digit national number' => ['35112345', '+351 12 345'];
        yield '6-digit national number' => ['351123456', '+351 123 456'];
        yield '7-digit national number' => ['491234567', '+49 123 4567'];
        yield '8-digit national number' => ['712345678', '+7 1234 5678'];
        yield '11-digit national number' => ['4915112345678', '+49 151 1234 5678'];
        yield '12-digit national number' => ['49151123456789', '+49 1511 2345 6789'];
        yield '13-digit fallback chunking' => ['491511234567890', '+49 151 123 456 789 0'];
        yield 'Unlisted prefix falls back to 3-digit code' => ['999123456789', '+999 123 456 789'];
        yield 'Country code only' => ['351', '+351'];
        yield 'Null returns default placeholder' => [null, '—'];
        yield 'Blank returns default placeholder' => ['   ', '—'];
    }

    #[DataProvider('formattedPhones')]
    public function testDisplay(?string $input, string $expected): void
    {
        self::assertSame($expected, PhoneFormatter::display($input));
    }

    public function testCustomEmptyPlaceholderIsRespected(): void
    {
        self::assertSame('N/A', PhoneFormatter::display('', 'N/A'));
        self::assertSame('N/A', PhoneFormatter::display('00', 'N/A'));
    }
}
