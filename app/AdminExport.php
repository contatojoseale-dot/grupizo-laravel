<?php

declare(strict_types=1);

final class AdminExport
{
    public static function assertRowLimit(int $count, int $limit = 10000): void
    {
        if ($count > $limit) {
            throw new LogicException('A exportação contém mais de ' . number_format($limit, 0, ',', '.') . ' registros. Reduza o período ou aplique filtros para exportar todos os resultados selecionados.');
        }
    }

    /** Keep user-controlled values as text when a spreadsheet opens an export. */
    public static function safeCell(mixed $value): string
    {
        $text = (string) ($value ?? '');
        if (preg_match('/^(?:[\x00-\x20\x7F\x{00A0}\x{FEFF}]*[=+\-@]|[\t\r\n])/u', $text) === 1) {
            return "'" . $text;
        }
        return $text;
    }

    /** @param resource $stream @param list<mixed> $values */
    public static function writeCsvRow($stream, array $values): void
    {
        fputcsv($stream, array_map(self::safeCell(...), $values), ';', '"', '');
    }

    public static function excelCell(mixed $value): string
    {
        return '<td style=\'mso-number-format:"\\@"\'>'
            . htmlspecialchars(self::safeCell($value), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8')
            . '</td>';
    }
}
