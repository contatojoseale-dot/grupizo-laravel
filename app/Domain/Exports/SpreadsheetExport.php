<?php

declare(strict_types=1);

namespace App\Domain\Exports;

use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Exportações em CSV ou XLS (tabela HTML que o Excel abre), como AdminExport do original. Valores digitados por
 * usuários continuam texto quando a planilha abre: nada que comece com =, +, - ou @ vira fórmula.
 */
final class SpreadsheetExport
{
    public const FORMATS = ['csv', 'xls'];

    public static function format(mixed $requested): string
    {
        $format = is_string($requested) ? strtolower(trim($requested)) : '';

        return in_array($format, self::FORMATS, true) ? $format : 'csv';
    }

    public function safeCell(mixed $value): string
    {
        $text = is_scalar($value) ? (string) $value : '';
        if (preg_match('/^(?:[\x00-\x20\x7F\x{00A0}\x{FEFF}]*[=+\-@]|[\t\r\n])/u', $text) === 1) {
            return "'" . $text;
        }

        return $text;
    }

    /**
     * @param list<string> $columns
     * @param list<list<string|int>> $rows
     */
    public function download(string $format, string $filename, string $title, array $columns, array $rows, ?string $caption = null): StreamedResponse
    {
        $headers = [
            'Content-Disposition' => 'attachment; filename="' . $filename . '"',
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'private, no-store, max-age=0',
        ];
        if ($format === 'csv') {
            return new StreamedResponse(function () use ($columns, $rows): void {
                $stream = fopen('php://output', 'wb');
                if ($stream === false) {
                    return;
                }
                fwrite($stream, "\xEF\xBB\xBF");
                foreach ([$columns, ...$rows] as $row) {
                    fputcsv($stream, array_map($this->safeCell(...), $row), ';', '"', '');
                }
                fclose($stream);
            }, 200, $headers + ['Content-Type' => 'text/csv; charset=UTF-8']);
        }

        return new StreamedResponse(function () use ($title, $columns, $rows, $caption): void {
            $escape = static fn (string $text): string => htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
            echo "\xEF\xBB\xBF<!doctype html><html><head><meta charset=\"UTF-8\"><title>" . $escape($title) . '</title></head><body><table border="1">';
            if ($caption !== null) {
                echo '<caption>' . $escape($caption) . '</caption>';
            }
            echo '<thead><tr>';
            foreach ($columns as $column) {
                echo '<th>' . $escape($column) . '</th>';
            }
            echo '</tr></thead><tbody>';
            foreach ($rows as $row) {
                echo '<tr>';
                foreach ($row as $cell) {
                    echo '<td style=\'mso-number-format:"\\@"\'>' . $escape($this->safeCell($cell)) . '</td>';
                }
                echo '</tr>';
            }
            echo '</tbody></table></body></html>';
        }, 200, $headers + ['Content-Type' => 'application/vnd.ms-excel; charset=UTF-8']);
    }
}
