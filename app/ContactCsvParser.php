<?php

declare(strict_types=1);

/** Parser compartilhado pelo upload do painel e pelo conteúdo CSV enviado ao MCP. */
final class ContactCsvParser
{
    /** @param resource $handle @return list<array{name:?string,phone:string}> */
    public static function parse($handle, int $maxRows = 20000): array
    {
        if (!is_resource($handle) || $maxRows < 1 || $maxRows > 20000) {
            throw new InvalidArgumentException('Arquivo CSV inválido.');
        }
        $firstLine = fgets($handle);
        rewind($handle);
        $delimiter = is_string($firstLine) && substr_count($firstLine, ';') > substr_count($firstLine, ',') ? ';' : ',';
        $rows = [];
        $rowNumber = 0;
        while (($columns = fgetcsv($handle, 4096, $delimiter, '"', '\\')) !== false) {
            $rowNumber++;
            if ($rowNumber > $maxRows + 1) {
                throw new LogicException(__('contacts.errors.csv_limit'));
            }
            $first = trim((string) ($columns[0] ?? ''));
            $second = trim((string) ($columns[1] ?? ''));
            if ($rowNumber === 1 && preg_match('/telefone|phone|celular/i', $first . ' ' . $second) === 1) {
                continue;
            }
            $phone = $second !== '' ? $second : $first;
            $name = $second !== '' ? $first : null;
            if ($phone !== '') {
                $rows[] = ['name' => $name, 'phone' => $phone];
                if (count($rows) > $maxRows) {
                    throw new LogicException(__('contacts.errors.csv_limit'));
                }
            }
        }
        if ($rows === []) {
            throw new LogicException(__('contacts.errors.csv_empty'));
        }
        return $rows;
    }
}
