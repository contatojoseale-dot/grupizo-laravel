<?php

declare(strict_types=1);

namespace App\Domain\Phone;

final class PhoneFormatter
{
    /** @var list<string> */
    private const COUNTRY_CODES = [
        '211', '212', '213', '216', '218', '220', '221', '222', '223', '224', '225', '226', '227', '228', '229',
        '230', '231', '232', '233', '234', '235', '236', '237', '238', '239', '240', '241', '242', '243', '244',
        '245', '246', '247', '248', '249', '250', '251', '252', '253', '254', '255', '256', '257', '258', '260',
        '261', '262', '263', '264', '265', '266', '267', '268', '269', '290', '291', '297', '298', '299', '350',
        '351', '352', '353', '354', '355', '356', '357', '358', '359', '370', '371', '372', '373', '374', '375',
        '376', '377', '378', '379', '380', '381', '382', '383', '385', '386', '387', '389', '420', '421', '423',
        '500', '501', '502', '503', '504', '505', '506', '507', '508', '509', '590', '591', '592', '593', '594',
        '595', '596', '597', '598', '599', '670', '672', '673', '674', '675', '676', '677', '678', '679', '680',
        '681', '682', '683', '685', '686', '687', '688', '689', '690', '691', '692', '800', '808', '850', '852',
        '853', '855', '856', '870', '878', '880', '881', '882', '883', '886', '888', '960', '961', '962', '963',
        '964', '965', '966', '967', '968', '970', '971', '972', '973', '974', '975', '976', '977', '979', '992',
        '993', '994', '995', '996', '998',
        '20', '27', '30', '31', '32', '33', '34', '36', '39', '40', '41', '43', '44', '45', '46', '47', '48', '49',
        '51', '52', '53', '54', '55', '56', '57', '58', '60', '61', '62', '63', '64', '65', '66', '81', '82', '84',
        '86', '90', '91', '92', '93', '94', '95', '98',
        '1', '7',
    ];

    public static function display(?string $value, string $empty = '—'): string
    {
        $digits = preg_replace('/\D+/', '', (string) $value) ?: '';
        if (str_starts_with($digits, '00')) {
            $digits = substr($digits, 2);
        }

        if ($digits === '') {
            return $empty;
        }

        if ((strlen($digits) === 10 || strlen($digits) === 11) && !str_starts_with($digits, '1') && !str_starts_with($digits, '7')) {
            $digits = '55' . $digits;
        }

        if (str_starts_with($digits, '55') && (strlen($digits) === 12 || strlen($digits) === 13)) {
            $areaCode = substr($digits, 2, 2);
            $localNumber = substr($digits, 4);
            $prefixLength = strlen($localNumber) === 9 ? 5 : 4;

            return sprintf(
                '+55 (%s) %s-%s',
                $areaCode,
                substr($localNumber, 0, $prefixLength),
                substr($localNumber, $prefixLength)
            );
        }

        $countryCode = self::countryCode($digits);
        $nationalNumber = substr($digits, strlen($countryCode));
        if ($countryCode === '1' && strlen($nationalNumber) === 10) {
            return sprintf(
                '+1 (%s) %s-%s',
                substr($nationalNumber, 0, 3),
                substr($nationalNumber, 3, 3),
                substr($nationalNumber, 6)
            );
        }

        return '+' . $countryCode . ($nationalNumber === '' ? '' : ' ' . self::groupNationalNumber($nationalNumber));
    }

    private static function countryCode(string $digits): string
    {
        foreach ([3, 2, 1] as $length) {
            $candidate = substr($digits, 0, $length);
            if (in_array($candidate, self::COUNTRY_CODES, true)) {
                return $candidate;
            }
        }

        return substr($digits, 0, min(3, strlen($digits)));
    }

    private static function groupNationalNumber(string $number): string
    {
        $groupSizes = match (strlen($number)) {
            4 => [4],
            5 => [2, 3],
            6 => [3, 3],
            7 => [3, 4],
            8 => [4, 4],
            9 => [3, 3, 3],
            10 => [3, 3, 4],
            11 => [3, 4, 4],
            12 => [4, 4, 4],
            default => [],
        };

        if ($groupSizes === []) {
            return trim(chunk_split($number, 3, ' '));
        }

        $groups = [];
        $offset = 0;
        foreach ($groupSizes as $size) {
            $groups[] = substr($number, $offset, $size);
            $offset += $size;
        }

        return implode(' ', $groups);
    }
}
