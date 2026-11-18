<?php

declare(strict_types=1);

namespace App\Domain\Security;

use Illuminate\Support\Facades\Http;
use Stringable;
use Throwable;

final class CaptchaService
{
    public function __construct(
        private readonly AppKeyResolver $keys,
    ) {
    }

    public function authProvider(): string
    {
        return config('grupizo.captcha.provider', 'google') === 'turnstile' ? 'turnstile' : 'google';
    }

    public function enabled(): bool
    {
        return (bool) config('grupizo.captcha.turnstile_enabled', $this->keys->isProduction());
    }

    public function ready(): bool
    {
        return trim((string) config('grupizo.captcha.turnstile_site_key', '')) !== ''
            && trim((string) config('grupizo.captcha.turnstile_secret_key', '')) !== '';
    }

    public function googleEnabled(): bool
    {
        return (bool) config('grupizo.captcha.recaptcha_enabled', $this->keys->isProduction());
    }

    public function googleReady(): bool
    {
        return trim((string) config('grupizo.captcha.recaptcha_site_key', '')) !== ''
            && trim((string) config('grupizo.captcha.recaptcha_secret_key', '')) !== '';
    }

    public function renderAuth(string $action): string
    {
        return $this->authProvider() === 'turnstile' ? $this->renderTurnstile($action) : $this->renderGoogle();
    }

    public function renderTurnstile(string $action): string
    {
        if (!$this->enabled()) {
            return $this->keys->isProduction()
                ? '<p class="form-error" role="alert">' . e(__('auth.captcha.not_configured')) . '</p>'
                : '<p class="captcha-note">' . e(__('auth.captcha.disabled_local')) . '</p>';
        }

        if (!$this->ready()) {
            return '<p class="form-error" role="alert">' . e(__('auth.captcha.not_configured')) . '</p>';
        }

        return '<div class="cf-turnstile" data-sitekey="' . e((string) config('grupizo.captcha.turnstile_site_key', ''))
            . '" data-theme="dark" data-action="' . e($action)
            . '" data-response-field-name="turnstile_token"></div>';
    }

    public function renderGoogle(): string
    {
        if (!$this->googleEnabled()) {
            return $this->keys->isProduction()
                ? '<p class="form-error admin-captcha-error" role="alert">' . e(__('auth.captcha.not_configured')) . '</p>'
                : '<p class="captcha-note admin-captcha-note">' . e(__('auth.captcha.recaptcha_disabled_local')) . '</p>';
        }

        if (!$this->googleReady()) {
            return '<p class="form-error admin-captcha-error" role="alert">' . e(__('auth.captcha.not_configured')) . '</p>';
        }

        return '<div class="google-recaptcha admin-recaptcha"><div class="g-recaptcha" data-sitekey="'
            . e((string) config('grupizo.captcha.recaptcha_site_key', ''))
            . '" data-theme="dark"></div></div>';
    }

    /**
     * @param array<string, mixed> $input
     * @return array{valid: bool, status: string, error_codes: list<string>, hostname: ?string, challenge_timestamp: ?string}
     */
    public function verifyAuthDetailed(array $input, string $action, string $remoteIp = '0.0.0.0'): array
    {
        if ($this->authProvider() !== 'turnstile') {
            return $this->verifyGoogleDetailed($input['g-recaptcha-response'] ?? null, $remoteIp);
        }

        if (!$this->enabled()) {
            return $this->result(!$this->keys->isProduction(), $this->keys->isProduction() ? 'not_configured' : 'disabled');
        }

        if (!$this->ready()) {
            return $this->result(false, 'not_configured', ['missing-configuration']);
        }

        $token = $input['turnstile_token'] ?? null;
        if (!is_string($token) || trim($token) === '') {
            return $this->result(false, 'rejected', ['missing-input-response']);
        }

        return $this->verifyTurnstile($token, $action, $remoteIp)
            ? $this->result(true, 'valid')
            : $this->result(false, 'rejected');
    }

    public function verifyTurnstile(mixed $token, string $action, string $remoteIp = '0.0.0.0'): bool
    {
        if (!$this->enabled()) {
            return !$this->keys->isProduction();
        }

        if (!$this->ready() || !is_string($token) || $token === '' || strlen($token) > 2048) {
            return false;
        }

        $result = $this->postVerification('https://challenges.cloudflare.com/turnstile/v0/siteverify', [
            'secret' => (string) config('grupizo.captcha.turnstile_secret_key', ''),
            'response' => $token,
            'remoteip' => $remoteIp,
            'idempotency_key' => bin2hex(random_bytes(16)),
        ]);

        if (!is_array($result) || ($result['success'] ?? false) !== true) {
            return false;
        }

        if (($result['action'] ?? null) !== $action) {
            return false;
        }

        $expectedHostname = trim((string) config('grupizo.captcha.turnstile_expected_hostname', ''));
        if ($expectedHostname !== '' && !hash_equals($expectedHostname, (string) ($result['hostname'] ?? ''))) {
            return false;
        }

        return true;
    }

    /**
     * @return array{valid: bool, status: string, error_codes: list<string>, hostname: ?string, challenge_timestamp: ?string}
     */
    public function verifyGoogleDetailed(mixed $token, string $remoteIp = '0.0.0.0'): array
    {
        if (!$this->googleEnabled()) {
            return $this->result(!$this->keys->isProduction(), $this->keys->isProduction() ? 'not_configured' : 'disabled');
        }

        if (!$this->googleReady()) {
            return $this->result(false, 'not_configured', ['missing-configuration']);
        }

        if (!is_string($token) || trim($token) === '' || strlen($token) > 4096) {
            return $this->result(false, 'rejected', ['missing-input-response']);
        }

        $result = $this->postVerification('https://www.google.com/recaptcha/api/siteverify', [
            'secret' => (string) config('grupizo.captcha.recaptcha_secret_key', ''),
            'response' => $token,
            'remoteip' => $remoteIp,
        ]);

        $expectedHostname = trim((string) config('grupizo.captcha.recaptcha_expected_hostname', ''));

        return $this->interpretGoogleResponse($result, $expectedHostname);
    }

    /**
     * @param array{valid: bool, status: string, error_codes: list<string>, hostname: ?string, challenge_timestamp: ?string} $result
     * @return array<string, string>
     */
    public function authAuditContext(array $result, string $flow): array
    {
        return [
            'flow' => substr(preg_replace('/[^a-z0-9_.-]/i', '', $flow) ?? '', 0, 40),
            'provider' => $this->authProvider() === 'turnstile' ? 'cloudflare_turnstile' : 'google_recaptcha_v2',
            'status' => substr($result['status'], 0, 32),
            'hostname' => substr((string) ($result['hostname'] ?? ''), 0, 253),
            'error_codes' => substr(implode('|', $result['error_codes']), 0, 500),
            'challenge_timestamp' => substr((string) ($result['challenge_timestamp'] ?? ''), 0, 40),
        ];
    }

    /**
     * @param array<string, string> $payload
     * @return array<string, mixed>|null
     */
    private function postVerification(string $url, array $payload): ?array
    {
        try {
            $response = Http::asForm()
                ->connectTimeout(5)
                ->timeout(10)
                ->post($url, $payload);

            if ($response->status() !== 200) {
                return null;
            }

            $decoded = $response->json();

            return is_array($decoded) ? $decoded : null;
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * @param list<string> $errorCodes
     * @return array{valid: bool, status: string, error_codes: list<string>, hostname: ?string, challenge_timestamp: ?string}
     */
    private function result(
        bool $valid,
        string $status,
        array $errorCodes = [],
        ?string $hostname = null,
        ?string $challengeTimestamp = null,
    ): array {
        return [
            'valid' => $valid,
            'status' => $status,
            'error_codes' => $errorCodes,
            'hostname' => $hostname,
            'challenge_timestamp' => $challengeTimestamp,
        ];
    }

    /**
     * @param array<string, mixed>|null $result
     * @return array{valid: bool, status: string, error_codes: list<string>, hostname: ?string, challenge_timestamp: ?string}
     */
    private function interpretGoogleResponse(?array $result, string $expectedHostname): array
    {
        if (!is_array($result)) {
            return $this->result(false, 'unavailable', ['verification-request-failed']);
        }

        $hostname = $this->safeMetadata($result['hostname'] ?? null, 253);
        $challengeTimestamp = $this->safeMetadata($result['challenge_ts'] ?? null, 40);
        $errorCodes = $this->safeErrorCodes($result['error-codes'] ?? []);

        if (($result['success'] ?? false) !== true) {
            $status = $this->googleProviderUnavailable($errorCodes) ? 'unavailable' : 'rejected';

            return $this->result(false, $status, $errorCodes, $hostname, $challengeTimestamp);
        }

        if ($expectedHostname !== '' && !hash_equals($expectedHostname, (string) $hostname)) {
            return $this->result(false, 'unavailable', ['hostname-mismatch'], $hostname, $challengeTimestamp);
        }

        return $this->result(true, 'valid', [], $hostname, $challengeTimestamp);
    }

    /**
     * @return list<string>
     */
    private function safeErrorCodes(mixed $codes): array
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

    private function safeMetadata(mixed $value, int $limit): ?string
    {
        if (!is_scalar($value) && !$value instanceof Stringable) {
            return null;
        }
        $safe = trim(preg_replace('/[^a-z0-9 _.:@+\/-]/i', '', (string) $value) ?? '');

        return $safe === '' ? null : substr($safe, 0, $limit);
    }

    /**
     * @param list<string> $errorCodes
     */
    private function googleProviderUnavailable(array $errorCodes): bool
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
