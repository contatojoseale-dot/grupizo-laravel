<?php

declare(strict_types=1);

/**
 * Centraliza a identidade telefônica sem confundir o telefone canônico com
 * representações legadas que o WhatsApp ainda pode usar internamente.
 */
final class PhoneIdentity
{
    public static function normalize(string $value): ?string
    {
        $value = preg_replace('/@.*$/', '', trim($value)) ?? '';
        $value = preg_replace('/:\d+$/', '', $value) ?? $value;
        $digits = preg_replace('/\D+/', '', $value) ?? '';
        if (str_starts_with($digits, '00')) {
            $digits = substr($digits, 2);
        }
        $isBrazilianNationalNumber = strlen($digits) === 10
            || (strlen($digits) === 11 && preg_match('/^[1-9]\d9\d{8}$/', $digits) === 1);
        if ($isBrazilianNationalNumber) {
            $digits = '55' . $digits;
        }

        return strlen($digits) >= 10 && strlen($digits) <= 15 ? $digits : null;
    }

    public static function isBrazilianMobileWithNinthDigit(string $phone): bool
    {
        return preg_match('/^55[1-9]\d9\d{8}$/', $phone) === 1;
    }

    /**
     * A forma inversa só é considerada para faixas historicamente móveis
     * (assinante iniciado por 6, 7, 8 ou 9). Telefones fixos não recebem 9.
     */
    public static function isBrazilianMobileWithoutNinthDigit(string $phone): bool
    {
        return preg_match('/^55[1-9]\d[6-9]\d{7}$/', $phone) === 1;
    }

    /** @return list<string> Número recebido primeiro, equivalente legado depois. */
    public static function equivalents(string $value): array
    {
        $phone = self::normalize($value);
        if ($phone === null) {
            return [];
        }

        $equivalents = [$phone];
        if (self::isBrazilianMobileWithNinthDigit($phone)) {
            $equivalents[] = substr($phone, 0, 4) . substr($phone, 5);
        } elseif (self::isBrazilianMobileWithoutNinthDigit($phone)) {
            $equivalents[] = substr($phone, 0, 4) . '9' . substr($phone, 4);
        }

        return array_values(array_unique($equivalents));
    }

    public static function equivalent(string $left, string $right): bool
    {
        $leftNormalized = self::normalize($left);
        $rightNormalized = self::normalize($right);
        if ($leftNormalized === null || $rightNormalized === null) {
            return false;
        }

        return in_array($rightNormalized, self::equivalents($leftNormalized), true);
    }

    public static function deduplicationKey(string $value): ?string
    {
        $phone = self::normalize($value);
        if ($phone === null) {
            return null;
        }
        if (self::isBrazilianMobileWithoutNinthDigit($phone)) {
            return substr($phone, 0, 4) . '9' . substr($phone, 4);
        }

        return $phone;
    }

    /**
     * Preserva a representação brasileira atual com nove dígitos quando ela
     * já estiver cadastrada ou chegar explicitamente pela aplicação.
     */
    public static function preferredCanonical(string $existing, string $incoming): string
    {
        $existingNormalized = self::normalize($existing);
        $incomingNormalized = self::normalize($incoming);
        if ($incomingNormalized === null) {
            return $existingNormalized ?? $incoming;
        }
        if ($existingNormalized === null || !self::equivalent($existingNormalized, $incomingNormalized)) {
            return $incomingNormalized;
        }
        if (self::isBrazilianMobileWithNinthDigit($incomingNormalized)) {
            return $incomingNormalized;
        }
        if (self::isBrazilianMobileWithNinthDigit($existingNormalized)) {
            return $existingNormalized;
        }

        return $incomingNormalized;
    }
}
