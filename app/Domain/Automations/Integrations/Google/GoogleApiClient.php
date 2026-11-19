<?php

declare(strict_types=1);

namespace App\Domain\Automations\Integrations\Google;

use App\Domain\Security\PersonalData;
use App\Domain\Workers\EgressHttp;
use JsonException;
use LogicException;
use RuntimeException;

/** Cliente REST restrito exclusivamente aos endpoints Google usados pelos nodes. */
final class GoogleApiClient
{
    /**
     * @return array<string,mixed>
     * @param array<mixed> $values
     */
    public function appendSheetRow(int $clientId, int $connectionId, string $spreadsheetId, string $range, array $values): array
    {
        if (preg_match('/^[A-Za-z0-9_-]{20,200}$/', $spreadsheetId) !== 1 || $range === '' || strlen($range) > 200 || count($values) > 100) {
            throw new LogicException('Revise a planilha, o intervalo e os valores do Google Sheets.');
        }
        $url = 'https://sheets.googleapis.com/v4/spreadsheets/' . rawurlencode($spreadsheetId)
            . '/values/' . rawurlencode($range) . ':append?valueInputOption=RAW&insertDataOption=INSERT_ROWS';
        return $this->request($clientId, $connectionId, 'POST', $url, ['majorDimension' => 'ROWS', 'values' => [array_values($values)]]);
    }

    /**
     * @return array<string,mixed>
     * @param array<mixed> $event
     */
    public function createCalendarEvent(int $clientId, int $connectionId, array $event): array
    {
        $calendarId = trim((string) ($event['calendar_id'] ?? 'primary')) ?: 'primary';
        if (strlen($calendarId) > 254 || preg_match('/[\x00-\x1F]/', $calendarId) === 1) {
            throw new LogicException('O calendário informado é inválido.');
        }
        $payload = [
            'summary' => mb_substr(trim((string) ($event['summary'] ?? '')), 0, 300),
            'description' => mb_substr((string) ($event['description'] ?? ''), 0, 8000),
            'location' => mb_substr((string) ($event['location'] ?? ''), 0, 500),
            'start' => ['dateTime' => (string) $event['start'], 'timeZone' => (string) $event['timezone']],
            'end' => ['dateTime' => (string) $event['end'], 'timeZone' => (string) $event['timezone']],
        ];
        if (is_array($event['attendees'] ?? null) && $event['attendees'] !== []) {
            $payload['attendees'] = array_map(fn (string $email): array => ['email' => $email], array_slice($event['attendees'], 0, 100));
        }
        return $this->request(
            $clientId,
            $connectionId,
            'POST',
            'https://www.googleapis.com/calendar/v3/calendars/' . rawurlencode($calendarId) . '/events' . (($event['notification'] ?? 'default') === 'none' ? '?sendUpdates=none' : ''),
            $payload
        );
    }

    /** @return array<string,mixed> */
    public function userInfo(string $accessToken): array
    {
        return $this->rawRequest('GET', 'https://openidconnect.googleapis.com/v1/userinfo', $accessToken, null);
    }

    /**
     * @return array<string,mixed>
     * @param array<mixed> $payload
     */
    private function request(int $clientId, int $connectionId, string $method, string $url, array $payload): array
    {
        $connection = app(GoogleConnectionRepository::class)->findForExecution($clientId, $connectionId);
        if (!is_array($connection)) {
            throw new LogicException('Conecte uma conta Google válida para executar esta etapa.');
        }
        $accessToken = app(PersonalData::class)->decrypt((string) $connection['access_token_encrypted']);
        $expiresAt = strtotime((string) $connection['expires_at'] . ' UTC') ?: 0;
        if ($expiresAt <= time() + 60) {
            $tokens = app(GoogleOAuth::class)->refresh(app(PersonalData::class)->decrypt((string) $connection['refresh_token_encrypted']));
            $accessToken = trim((string) ($tokens['access_token'] ?? ''));
            if ($accessToken === '') {
                throw new RuntimeException('Não foi possível renovar a conexão com o Google.');
            }
            app(GoogleConnectionRepository::class)->updateAccessToken((int) $connection['id'], $clientId, $accessToken, (int) ($tokens['expires_in'] ?? 3600));
        }
        return $this->rawRequest($method, $url, $accessToken, $payload);
    }

    /**
     * @return array<string,mixed>
     * @param null|array<mixed> $payload
     */
    private function rawRequest(string $method, string $url, string $accessToken, ?array $payload): array
    {
        $body = $payload === null ? null : json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        $viaWorker = app(EgressHttp::class)->request($method, $url, ['Accept' => 'application/json', 'Authorization' => 'Bearer ' . $accessToken]
            + ($body !== null ? ['Content-Type' => 'application/json'] : []), $body, 25, 4 * 1024 * 1024);
        if ($viaWorker !== null) {
            return $this->decode($viaWorker['body'], $viaWorker['status']);
        }
        $curl = curl_init($url);
        if ($curl === false) {
            throw new RuntimeException('Não foi possível preparar a requisição ao Google.');
        }
        $headers = ['Accept: application/json', 'Authorization: Bearer ' . $accessToken];
        if ($body !== null) {
            $headers[] = 'Content-Type: application/json';
        }
        curl_setopt_array($curl, [
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_POSTFIELDS => $body,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_CONNECTTIMEOUT => 8,
            CURLOPT_TIMEOUT => 25,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
        ]);
        $response = curl_exec($curl);
        $status = (int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
        curl_close($curl);
        if (!is_string($response)) {
            throw new RuntimeException('A API do Google não respondeu.');
        }
        return $this->decode($response, $status);
    }

    /** @return array<string,mixed> */
    private function decode(string $response, int $status): array
    {
        try {
            $decoded = json_decode($response, true, 24, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw new RuntimeException('A API do Google retornou uma resposta inválida.');
        }
        if ($status < 200 || $status >= 300 || !is_array($decoded)) {
            $reason = is_array($decoded) ? (string) ($decoded['error']['message'] ?? '') : '';
            throw new RuntimeException($reason !== '' ? 'Google: ' . mb_substr($reason, 0, 300) : 'O Google recusou a operação.');
        }
        return $decoded;
    }
}
