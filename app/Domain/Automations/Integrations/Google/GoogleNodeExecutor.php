<?php

declare(strict_types=1);

namespace App\Domain\Automations\Integrations\Google;

use DateTimeImmutable;
use DateTimeZone;
use JsonException;
use LogicException;
use Throwable;

/** Traduz configurações já interpoladas do workflow para chamadas Google. */
final class GoogleNodeExecutor
{
    /**
     * @param array<string,mixed> $config
     * @return array<mixed>
     */
    public function execute(string $type, int $clientId, array $config): array
    {
        $connectionId = max(0, (int) ($config['connection_id'] ?? 0));
        if ($type === 'google.sheets_add_row') {
            $mapping = is_array($config['column_mapping'] ?? null) ? $config['column_mapping'] : [];
            if ($mapping !== []) {
                $values = [];
                foreach ($mapping as $row) {
                    if (is_array($row) && trim((string) ($row['name'] ?? '')) !== '') {
                        $values[] = $row['value'] ?? null;
                    }
                }
            } else {
                $rawValues = (string) ($config['values_json'] ?? '[]');
                try {
                    $values = json_decode($rawValues, true, 12, JSON_THROW_ON_ERROR);
                } catch (JsonException) {
                    throw new LogicException('Os valores do Google Sheets precisam ser um array JSON válido.');
                }
            }
            if (!is_array($values) || !array_is_list($values)) {
                throw new LogicException('Informe os valores do Google Sheets como uma lista JSON.');
            }
            $result = app(GoogleApiClient::class)->appendSheetRow(
                $clientId,
                $connectionId,
                trim((string) ($config['spreadsheet_id'] ?? '')),
                trim((string) ($config['range'] ?? 'Página1!A:Z')),
                array_slice($values, 0, 100),
            );
            return ['output' => ['spreadsheet_id' => (string) ($result['spreadsheetId'] ?? ''), 'updates' => $result['updates'] ?? []]];
        }

        if ($type === 'google.calendar_create_event') {
            $timezoneName = trim((string) ($config['timezone'] ?? 'America/Sao_Paulo')) ?: 'America/Sao_Paulo';
            try {
                $timezone = new DateTimeZone($timezoneName);
                $start = new DateTimeImmutable((string) ($config['start'] ?? ''), $timezone);
                $end = new DateTimeImmutable((string) ($config['end'] ?? ''), $timezone);
            } catch (Throwable) {
                throw new LogicException('As datas do evento do Google Calendar são inválidas.');
            }
            if ($end <= $start) {
                throw new LogicException('O término do evento deve ocorrer depois do início.');
            }
            $result = app(GoogleApiClient::class)->createCalendarEvent($clientId, $connectionId, [
                'calendar_id' => (string) ($config['calendar_id'] ?? 'primary'),
                'summary' => (string) ($config['summary'] ?? ''),
                'description' => (string) ($config['description'] ?? ''),
                'location' => (string) ($config['location'] ?? ''),
                'start' => $start->format(DATE_RFC3339),
                'end' => $end->format(DATE_RFC3339),
                'timezone' => $timezoneName,
                'attendees' => array_values(array_filter(array_map('trim', preg_split('/[,;\n]+/', (string) ($config['attendees'] ?? '')) ?: []), fn (string $email): bool => filter_var($email, FILTER_VALIDATE_EMAIL) !== false)),
                'notification' => (string) ($config['notification'] ?? 'default'),
            ]);
            return ['output' => ['event_id' => (string) ($result['id'] ?? ''), 'html_link' => (string) ($result['htmlLink'] ?? ''), 'status' => (string) ($result['status'] ?? '')]];
        }

        throw new LogicException('Este node Google não possui executor.');
    }
}
