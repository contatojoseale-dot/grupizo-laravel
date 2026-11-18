<?php

declare(strict_types=1);

final class Captcha
{
    public static function enabled(): bool
    {
        return Config::bool('TURNSTILE_ENABLED', Config::isProduction());
    }

    public static function ready(): bool
    {
        return (Config::get('TURNSTILE_SITE_KEY', '') ?? '') !== ''
            && (Config::get('TURNSTILE_SECRET_KEY', '') ?? '') !== '';
    }

    public static function render(string $action): string
    {
        if (!self::enabled()) {
            return Config::isProduction()
                ? '<p class="form-error" role="alert">' . Security::escape(__('auth.captcha.not_configured')) . '</p>'
                : '<p class="captcha-note">' . Security::escape(__('auth.captcha.disabled_local')) . '</p>';
        }

        if (!self::ready()) {
            return '<p class="form-error" role="alert">' . Security::escape(__('auth.captcha.not_configured')) . '</p>';
        }

        return '<div class="cf-turnstile" data-sitekey="' . Security::escape(Config::get('TURNSTILE_SITE_KEY'))
            . '" data-theme="dark" data-action="' . Security::escape($action)
            . '" data-response-field-name="turnstile_token"></div>';
    }

    public static function verify(mixed $token, string $action): bool
    {
        if (!self::enabled()) {
            return !Config::isProduction();
        }

        if (!self::ready() || !is_string($token) || $token === '' || strlen($token) > 2048) {
            return false;
        }

        $payload = http_build_query([
            'secret' => Config::get('TURNSTILE_SECRET_KEY'),
            'response' => $token,
            'remoteip' => Security::requestIp(),
            'idempotency_key' => bin2hex(random_bytes(16)),
        ]);

        $result = self::siteVerify($payload);
        if (!is_array($result) || ($result['success'] ?? false) !== true) {
            return false;
        }

        if (($result['action'] ?? null) !== $action) {
            return false;
        }

        $expectedHostname = Config::get('TURNSTILE_EXPECTED_HOSTNAME', '') ?? '';
        if ($expectedHostname !== '' && !hash_equals($expectedHostname, (string) ($result['hostname'] ?? ''))) {
            return false;
        }

        return true;
    }

    public static function googleEnabled(): bool
    {
        return Config::bool('GOOGLE_RECAPTCHA_ENABLED', Config::isProduction());
    }

    public static function googleReady(): bool
    {
        return trim((string) (Config::get('GOOGLE_RECAPTCHA_SITE_KEY', '') ?? '')) !== ''
            && trim((string) (Config::get('GOOGLE_RECAPTCHA_SECRET_KEY', '') ?? '')) !== '';
    }

    public static function renderGoogle(): string
    {
        if (!self::googleEnabled()) {
            return Config::isProduction()
                ? '<p class="form-error admin-captcha-error" role="alert">' . Security::escape(__('auth.captcha.not_configured')) . '</p>'
                : '<p class="captcha-note admin-captcha-note">' . Security::escape(__('auth.captcha.recaptcha_disabled_local')) . '</p>';
        }

        if (!self::googleReady()) {
            return '<p class="form-error admin-captcha-error" role="alert">' . Security::escape(__('auth.captcha.not_configured')) . '</p>';
        }

        return '<div class="google-recaptcha admin-recaptcha"><div class="g-recaptcha" data-sitekey="'
            . Security::escape(Config::get('GOOGLE_RECAPTCHA_SITE_KEY'))
            . '" data-theme="dark"></div></div>';
    }

    public static function verifyGoogle(mixed $token): bool
    {
        return (bool) self::verifyGoogleDetailed($token)['valid'];
    }

    /** @return array{valid:bool,status:string,error_codes:list<string>,hostname:?string,challenge_timestamp:?string} */
    public static function verifyGoogleDetailed(mixed $token): array
    {
        if (!self::googleEnabled()) {
            return self::googleResult(!Config::isProduction(), Config::isProduction() ? 'not_configured' : 'disabled');
        }

        if (!self::googleReady()) {
            return self::googleResult(false, 'not_configured', ['missing-configuration']);
        }

        if (!is_string($token) || trim($token) === '' || strlen($token) > 4096) {
            return self::googleResult(false, 'rejected', ['missing-input-response']);
        }

        $payload = http_build_query([
            'secret' => Config::get('GOOGLE_RECAPTCHA_SECRET_KEY'),
            'response' => $token,
            'remoteip' => Security::requestIp(),
        ]);

        $result = self::postVerification('https://www.google.com/recaptcha/api/siteverify', $payload);
        $expectedHostname = trim((string) (Config::get('GOOGLE_RECAPTCHA_EXPECTED_HOSTNAME', '') ?? ''));
        return self::interpretGoogleResponse($result, $expectedHostname);
    }

    /** @param array{valid:bool,status:string,error_codes:list<string>,hostname:?string,challenge_timestamp:?string} $result @return array<string,string> */
    public static function googleAuditContext(array $result, string $flow): array
    {
        return [
            'flow' => substr(preg_replace('/[^a-z0-9_.-]/i', '', $flow) ?? '', 0, 40),
            'provider' => 'google_recaptcha_v2',
            'status' => substr((string) ($result['status'] ?? 'unknown'), 0, 32),
            'hostname' => substr((string) ($result['hostname'] ?? ''), 0, 253),
            'error_codes' => substr(implode('|', (array) ($result['error_codes'] ?? [])), 0, 500),
            'challenge_timestamp' => substr((string) ($result['challenge_timestamp'] ?? ''), 0, 40),
        ];
    }

    /**
     * Provider for the login, registration, password reset and admin login forms.
     * Self-hosted installations opt into Turnstile explicitly; legacy deployments keep reCAPTCHA.
     */
    public static function authProvider(): string
    {
        return Config::get('ANTIAUTOMATION_PROVIDER', '') === 'turnstile' ? 'turnstile' : 'google';
    }

    public static function renderAuth(string $action): string
    {
        return self::authProvider() === 'turnstile' ? self::render($action) : self::renderGoogle();
    }

    /** @param array<string,mixed> $input @return array{valid:bool,status:string,error_codes:list<string>,hostname:?string,challenge_timestamp:?string} */
    public static function verifyAuthDetailed(array $input, string $action): array
    {
        if (self::authProvider() !== 'turnstile') {
            return self::verifyGoogleDetailed($input['g-recaptcha-response'] ?? null);
        }
        if (!self::enabled()) {
            return self::googleResult(!Config::isProduction(), Config::isProduction() ? 'not_configured' : 'disabled');
        }
        if (!self::ready()) {
            return self::googleResult(false, 'not_configured', ['missing-configuration']);
        }
        $token = $input['turnstile_token'] ?? null;
        if (!is_string($token) || trim($token) === '') {
            return self::googleResult(false, 'rejected', ['missing-input-response']);
        }
        return self::verify($token, $action) ? self::googleResult(true, 'valid') : self::googleResult(false, 'rejected');
    }

    /** @param array{valid:bool,status:string,error_codes:list<string>,hostname:?string,challenge_timestamp:?string} $result @return array<string,string> */
    public static function authAuditContext(array $result, string $flow): array
    {
        $context = self::googleAuditContext($result, $flow);
        if (self::authProvider() === 'turnstile') {
            $context['provider'] = 'cloudflare_turnstile';
        }
        return $context;
    }

    /** @return array<string, mixed>|null */
    private static function siteVerify(string $payload): ?array
    {
        return self::postVerification('https://challenges.cloudflare.com/turnstile/v0/siteverify', $payload);
    }

    /** @return array<string, mixed>|null */
    private static function postVerification(string $url, string $payload): ?array
    {
        try {
            if (function_exists('curl_init')) {
                $handle = curl_init($url);
                curl_setopt_array($handle, [
                    CURLOPT_POST => true,
                    CURLOPT_POSTFIELDS => $payload,
                    CURLOPT_RETURNTRANSFER => true,
                    CURLOPT_TIMEOUT => 10,
                    CURLOPT_CONNECTTIMEOUT => 5,
                    CURLOPT_HTTPHEADER => ['Content-Type: application/x-www-form-urlencoded'],
                    CURLOPT_SSL_VERIFYPEER => true,
                    CURLOPT_SSL_VERIFYHOST => 2,
                ]);
                $body = curl_exec($handle);
                $status = (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
                curl_close($handle);

                if (!is_string($body) || $status !== 200) {
                    return null;
                }
            } else {
                $context = stream_context_create(['http' => [
                    'method' => 'POST',
                    'header' => "Content-Type: application/x-www-form-urlencoded\r\n",
                    'content' => $payload,
                    'timeout' => 10,
                    'ignore_errors' => true,
                ]]);
                $body = file_get_contents($url, false, $context);
                if (!is_string($body)) {
                    return null;
                }
            }

            $decoded = json_decode($body, true, 512, JSON_THROW_ON_ERROR);
            return is_array($decoded) ? $decoded : null;
        } catch (Throwable) {
            return null;
        }
    }

    /** @param list<string> $errorCodes @return array{valid:bool,status:string,error_codes:list<string>,hostname:?string,challenge_timestamp:?string} */
    private static function googleResult(bool $valid, string $status, array $errorCodes = [], ?string $hostname = null, ?string $challengeTimestamp = null): array
    {
        return [
            'valid' => $valid,
            'status' => $status,
            'error_codes' => $errorCodes,
            'hostname' => $hostname,
            'challenge_timestamp' => $challengeTimestamp,
        ];
    }

    /** @param array<string,mixed>|null $result @return array{valid:bool,status:string,error_codes:list<string>,hostname:?string,challenge_timestamp:?string} */
    private static function interpretGoogleResponse(?array $result, string $expectedHostname): array
    {
        if (!is_array($result)) {
            return self::googleResult(false, 'unavailable', ['verification-request-failed']);
        }

        $hostname = self::safeGoogleMetadata($result['hostname'] ?? null, 253);
        $challengeTimestamp = self::safeGoogleMetadata($result['challenge_ts'] ?? null, 40);
        $errorCodes = self::safeGoogleErrorCodes($result['error-codes'] ?? []);
        if (($result['success'] ?? false) !== true) {
            $status = self::googleProviderUnavailable($errorCodes) ? 'unavailable' : 'rejected';
            return self::googleResult(false, $status, $errorCodes, $hostname, $challengeTimestamp);
        }

        if ($expectedHostname !== '' && !hash_equals($expectedHostname, (string) $hostname)) {
            return self::googleResult(false, 'unavailable', ['hostname-mismatch'], $hostname, $challengeTimestamp);
        }

        return self::googleResult(true, 'valid', [], $hostname, $challengeTimestamp);
    }

    /** @return list<string> */
    private static function safeGoogleErrorCodes(mixed $codes): array
    {
        $result = [];
        foreach ((array) $codes as $code) {
            if (!is_scalar($code) && !$code instanceof Stringable) {
                continue;
            }
            $safe = trim(preg_replace('/[^a-z0-9 _.:@\/-]/i', '', (string) $code) ?? '');
            if ($safe !== '') {
                $result[] = substr($safe, 0, 180);
            }
            if (count($result) >= 8) {
                break;
            }
        }
        return $result;
    }

    private static function safeGoogleMetadata(mixed $value, int $limit): ?string
    {
        if (!is_scalar($value) && !$value instanceof Stringable) {
            return null;
        }
        $safe = trim(preg_replace('/[^a-z0-9 _.:@+\/-]/i', '', (string) $value) ?? '');
        return $safe === '' ? null : substr($safe, 0, $limit);
    }

    /** @param list<string> $errorCodes */
    private static function googleProviderUnavailable(array $errorCodes): bool
    {
        foreach ($errorCodes as $code) {
            $normalized = strtolower($code);
            if (in_array($normalized, ['missing-input-secret', 'invalid-input-secret', 'bad-request'], true)) {
                return true;
            }
            if (preg_match('/(?:permission|consumer|project|suspend|configur|secret)/i', $normalized) === 1) {
                return true;
            }
        }
        return false;
    }
}
