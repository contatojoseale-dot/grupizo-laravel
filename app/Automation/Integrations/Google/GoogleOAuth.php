<?php

declare(strict_types=1);

/** OAuth 2.0 server-side do Google com acesso offline para o worker. */
final class GoogleOAuth
{
    public const SCOPES = [
        'openid',
        'email',
        'https://www.googleapis.com/auth/spreadsheets',
        'https://www.googleapis.com/auth/calendar.events',
    ];

    public static function configured(): bool
    {
        return trim((string) Config::get('GOOGLE_CLIENT_ID', '')) !== ''
            && trim((string) Config::get('GOOGLE_CLIENT_SECRET', '')) !== '';
    }

    public static function redirectUri(): string
    {
        return Config::get('GOOGLE_REDIRECT_URI', Config::appUrl() . '/integrations/google/callback.php')
            ?? Config::appUrl() . '/integrations/google/callback.php';
    }

    public static function authorizationUrl(string $state): string
    {
        self::assertConfigured();
        return 'https://accounts.google.com/o/oauth2/v2/auth?' . http_build_query([
            'client_id' => Config::get('GOOGLE_CLIENT_ID'),
            'redirect_uri' => self::redirectUri(),
            'response_type' => 'code',
            'scope' => implode(' ', self::SCOPES),
            'access_type' => 'offline',
            'include_granted_scopes' => 'true',
            'prompt' => 'consent',
            'state' => $state,
        ], '', '&', PHP_QUERY_RFC3986);
    }

    /** @return array<string,mixed> */
    public static function exchangeCode(string $code): array
    {
        self::assertConfigured();
        return self::tokenRequest([
            'code' => $code,
            'client_id' => Config::get('GOOGLE_CLIENT_ID'),
            'client_secret' => Config::get('GOOGLE_CLIENT_SECRET'),
            'redirect_uri' => self::redirectUri(),
            'grant_type' => 'authorization_code',
        ]);
    }

    /** @return array<string,mixed> */
    public static function refresh(string $refreshToken): array
    {
        self::assertConfigured();
        return self::tokenRequest([
            'refresh_token' => $refreshToken,
            'client_id' => Config::get('GOOGLE_CLIENT_ID'),
            'client_secret' => Config::get('GOOGLE_CLIENT_SECRET'),
            'grant_type' => 'refresh_token',
        ]);
    }

    /** @return array<string,mixed> */
    private static function tokenRequest(array $parameters): array
    {
        $form = http_build_query($parameters, '', '&', PHP_QUERY_RFC3986);
        $viaWorker = EgressHttp::request('POST', 'https://oauth2.googleapis.com/token', ['Content-Type' => 'application/x-www-form-urlencoded'], $form, 20, 65536);
        if ($viaWorker !== null) {
            return self::decodeToken($viaWorker['body'], $viaWorker['status']);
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
        return self::decodeToken($body, $status);
    }

    /** @return array<string,mixed> */
    private static function decodeToken(string $body, int $status): array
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

    private static function assertConfigured(): void
    {
        if (!self::configured()) {
            throw new LogicException('Configure GOOGLE_CLIENT_ID e GOOGLE_CLIENT_SECRET antes de conectar o Google.');
        }
    }
}
