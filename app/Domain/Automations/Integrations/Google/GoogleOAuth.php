<?php

declare(strict_types=1);

namespace App\Domain\Automations\Integrations\Google;

use App\Domain\Workers\EgressHttp;
use App\Support\LegacyConfig;
use JsonException;
use LogicException;
use RuntimeException;

/** OAuth 2.0 server-side do Google com acesso offline para o worker. */
final class GoogleOAuth
{
    public const SCOPES = [
        'openid',
        'email',
        'https://www.googleapis.com/auth/spreadsheets',
        'https://www.googleapis.com/auth/calendar.events',
    ];

    public function configured(): bool
    {
        return trim((string) LegacyConfig::get('GOOGLE_CLIENT_ID', '')) !== ''
            && trim((string) LegacyConfig::get('GOOGLE_CLIENT_SECRET', '')) !== '';
    }

    public function redirectUri(): string
    {
        return LegacyConfig::get('GOOGLE_REDIRECT_URI', LegacyConfig::appUrl() . '/integrations/google/callback.php')
            ?? LegacyConfig::appUrl() . '/integrations/google/callback.php';
    }

    public function authorizationUrl(string $state): string
    {
        $this->assertConfigured();
        return 'https://accounts.google.com/o/oauth2/v2/auth?' . http_build_query([
            'client_id' => LegacyConfig::get('GOOGLE_CLIENT_ID'),
            'redirect_uri' => $this->redirectUri(),
            'response_type' => 'code',
            'scope' => implode(' ', self::SCOPES),
            'access_type' => 'offline',
            'include_granted_scopes' => 'true',
            'prompt' => 'consent',
            'state' => $state,
        ], '', '&', PHP_QUERY_RFC3986);
    }

    /** @return array<string,mixed> */
    public function exchangeCode(string $code): array
    {
        $this->assertConfigured();
        return $this->tokenRequest([
            'code' => $code,
            'client_id' => LegacyConfig::get('GOOGLE_CLIENT_ID'),
            'client_secret' => LegacyConfig::get('GOOGLE_CLIENT_SECRET'),
            'redirect_uri' => $this->redirectUri(),
            'grant_type' => 'authorization_code',
        ]);
    }

    /** @return array<string,mixed> */
    public function refresh(string $refreshToken): array
    {
        $this->assertConfigured();
        return $this->tokenRequest([
            'refresh_token' => $refreshToken,
            'client_id' => LegacyConfig::get('GOOGLE_CLIENT_ID'),
            'client_secret' => LegacyConfig::get('GOOGLE_CLIENT_SECRET'),
            'grant_type' => 'refresh_token',
        ]);
    }

    /**
     * @return array<string,mixed>
     * @param array<mixed> $parameters
     */
    private function tokenRequest(array $parameters): array
    {
        $form = http_build_query($parameters, '', '&', PHP_QUERY_RFC3986);
        $viaWorker = app(EgressHttp::class)->request('POST', 'https://oauth2.googleapis.com/token', ['Content-Type' => 'application/x-www-form-urlencoded'], $form, 20, 65536);
        if ($viaWorker !== null) {
            return $this->decodeToken($viaWorker['body'], $viaWorker['status']);
        }
        $curl = curl_init('https://oauth2.googleapis.com/token');
        if ($curl === false) {
            throw new RuntimeException('Não foi possível iniciar a conexão com o Google.');
        }
        curl_setopt_array($curl, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $form,
            CURLOPT_HTTPHEADER => ['Content-Type: application/x-www-form-urlencoded'],
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 8,
            CURLOPT_TIMEOUT => 20,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
        ]);
        $body = curl_exec($curl);
        $status = (int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
        $error = curl_error($curl);
        curl_close($curl);
        if (!is_string($body)) {
            throw new RuntimeException('O Google não respondeu: ' . ($error !== '' ? $error : 'falha de conexão') . '.');
        }
        return $this->decodeToken($body, $status);
    }

    /** @return array<string,mixed> */
    private function decodeToken(string $body, int $status): array
    {
        try {
            $decoded = json_decode($body, true, 16, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw new RuntimeException('O Google retornou uma resposta inválida.');
        }
        if ($status < 200 || $status >= 300 || !is_array($decoded)) {
            throw new RuntimeException('O Google recusou a autorização. Conecte a conta novamente.');
        }
        return $decoded;
    }

    private function assertConfigured(): void
    {
        if (!$this->configured()) {
            throw new LogicException('Configure GOOGLE_CLIENT_ID e GOOGLE_CLIENT_SECRET antes de conectar o Google.');
        }
    }
}
