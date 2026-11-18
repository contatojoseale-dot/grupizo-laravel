<?php

declare(strict_types=1);

namespace App\Support;

/**
 * Tamanho legível em unidades binárias, como nos painéis de hospedagem (antes workerBytes() em settings-workers.php).
 */
final class HumanBytes
{
    private const UNITS = ['B', 'KB', 'MB', 'GB', 'TB'];

    public static function format(int|float|null $bytes): string
    {
        if ($bytes === null) {
            return '—';
        }
        $index = 0;
        while ($bytes >= 1024 && $index < count(self::UNITS) - 1) {
            $bytes /= 1024;
            $index++;
        }

        return number_format((float) $bytes, $index === 0 || $bytes >= 100 ? 0 : 1, ',', '.') . ' ' . self::UNITS[$index];
    }
}
