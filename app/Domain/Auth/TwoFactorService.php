<?php

declare(strict_types=1);

namespace App\Domain\Auth;

use App\Domain\Security\AppKeyResolver;
use App\Domain\Security\PersonalData;
use App\Domain\Security\RequestFingerprint;
use App\Models\User;
use BaconQrCode\Renderer\Image\SvgImageBackEnd;
use BaconQrCode\Renderer\ImageRenderer;
use BaconQrCode\Renderer\RendererStyle\RendererStyle;
use BaconQrCode\Writer;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cookie;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Symfony\Component\HttpFoundation\Cookie as HttpFoundationCookie;

/**
 * Two-step verification with authenticator apps: TOTP per RFC 6238 (SHA-1, 6 digits, 30s steps),
 * single-use step tracking, 10 single-use recovery codes, and 30-day HMAC-signed trusted browser cookie.
 */
final class TwoFactorService
{
    public const TRUST_COOKIE = 'grupizo_2fa_trust';

    private const PERIOD = 30;
    private const DIGITS = 6;
    private const DRIFT_STEPS = 1;
    private const RECOVERY_CODES = 10;
    private const TRUST_SECONDS = 30 * 86400;
    private const BASE32 = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';

    public function __construct(
        private readonly PersonalData $personalData,
        private readonly AppKeyResolver $keys,
        private readonly RequestFingerprint $fingerprint,
    ) {
    }

    public static function generateSecret(): string
    {
        return self::base32Encode(random_bytes(20));
    }

    public static function codeAt(string $secret, int $step): string
    {
        $hash = hash_hmac('sha1', pack('J', $step), self::base32Decode($secret), true);
        $offset = ord($hash[19]) & 0x0F;
        $value = ((ord($hash[$offset]) & 0x7F) << 24)
            | (ord($hash[$offset + 1]) << 16)
            | (ord($hash[$offset + 2]) << 8)
            | ord($hash[$offset + 3]);

        return str_pad((string) ($value % (10 ** self::DIGITS)), self::DIGITS, '0', STR_PAD_LEFT);
    }

    public static function currentStep(?int $time = null): int
    {
        return intdiv($time ?? time(), self::PERIOD);
    }

    public static function matchStep(string $secret, string $code, ?int $lastStep, ?int $time = null): ?int
    {
        $normalizedCode = preg_replace('/\s+/', '', $code) ?? '';
        if (preg_match('/^\d{6}$/D', $normalizedCode) !== 1) {
            return null;
        }

        $now = self::currentStep($time);
        for ($step = $now - self::DRIFT_STEPS; $step <= $now + self::DRIFT_STEPS; $step++) {
            if ($lastStep !== null && $step <= $lastStep) {
                continue;
            }
            if (hash_equals(self::codeAt($secret, $step), $normalizedCode)) {
                return $step;
            }
        }

        return null;
    }

    public static function provisioningUri(string $secret, string $email): string
    {
        $issuer = 'Grupizo';
        $appUrl = rtrim((string) config('app.url', 'http://localhost:8080'), '/');
        $host = (string) (parse_url($appUrl, PHP_URL_HOST) ?? '');
        $label = rawurlencode($issuer . ($host !== '' ? ' (' . $host . ')' : '') . ':' . $email);

        return 'otpauth://totp/' . $label . '?' . http_build_query([
            'secret' => $secret,
            'issuer' => $issuer,
            'algorithm' => 'SHA1',
            'digits' => self::DIGITS,
            'period' => self::PERIOD,
        ], '', '&', PHP_QUERY_RFC3986);
    }

    public static function qrSvg(string $uri): string
    {
        $svg = (new Writer(new ImageRenderer(new RendererStyle(232, 1), new SvgImageBackEnd())))->writeString($uri);

        return preg_replace('/^<\?xml[^>]*>\s*/', '', $svg) ?? $svg;
    }

    public static function formatSecret(string $secret): string
    {
        return trim(chunk_split($secret, 4, ' '));
    }

    /**
     * @param User|array<string, mixed> $user
     */
    public function isEnabled(User|array $user): bool
    {
        if ($user instanceof User) {
            return $user->totp_enabled_at !== null
                && is_string($user->totp_secret_ciphertext)
                && $user->totp_secret_ciphertext !== '';
        }

        return !empty($user['totp_enabled_at']) && !empty($user['totp_secret_ciphertext']);
    }

    public function verifyForUser(int $userId, string $code, ?int $time = null): bool
    {
        $row = DB::table('users')
            ->where('id', $userId)
            ->whereNotNull('totp_enabled_at')
            ->first(['totp_secret_ciphertext', 'totp_last_step']);

        if ($row === null || !is_string($row->totp_secret_ciphertext) || $row->totp_secret_ciphertext === '') {
            return false;
        }

        $lastStep = $row->totp_last_step === null ? null : (int) $row->totp_last_step;
        $step = self::matchStep(
            $this->personalData->decrypt($row->totp_secret_ciphertext),
            $code,
            $lastStep,
            $time
        );
        if ($step === null) {
            return false;
        }

        $updated = DB::table('users')
            ->where('id', $userId)
            ->where(static function ($query) use ($step): void {
                $query->whereNull('totp_last_step')
                    ->orWhere('totp_last_step', '<', $step);
            })
            ->update(['totp_last_step' => $step]);

        return $updated === 1;
    }

    /**
     * @return list<string>
     */
    public function enable(int $userId, string $secret, int $confirmedStep): array
    {
        return DB::transaction(function () use ($userId, $secret, $confirmedStep): array {
            DB::table('users')
                ->where('id', $userId)
                ->update([
                    'totp_secret_ciphertext' => $this->personalData->encrypt($secret),
                    'totp_enabled_at' => gmdate('Y-m-d H:i:s'),
                    'totp_last_step' => $confirmedStep,
                    'session_version' => DB::raw('session_version + 1'),
                ]);

            return $this->replaceRecoveryCodes($userId);
        });
    }

    public function disable(int $userId): void
    {
        DB::transaction(static function () use ($userId): void {
            DB::table('users')
                ->where('id', $userId)
                ->update([
                    'totp_secret_ciphertext' => null,
                    'totp_enabled_at' => null,
                    'totp_last_step' => null,
                    'session_version' => DB::raw('session_version + 1'),
                ]);

            DB::table('user_recovery_codes')->where('user_id', $userId)->delete();
        });
    }

    /**
     * @return list<string>
     */
    public function regenerateRecoveryCodes(int $userId): array
    {
        return DB::transaction(fn (): array => $this->replaceRecoveryCodes($userId));
    }

    public function remainingRecoveryCodes(int $userId): int
    {
        return DB::table('user_recovery_codes')
            ->where('user_id', $userId)
            ->whereNull('used_at')
            ->count();
    }

    public function consumeRecoveryCode(int $userId, string $code): bool
    {
        $normalized = strtolower(preg_replace('/[^A-Za-z0-9]/', '', $code) ?? '');
        if (strlen($normalized) !== 10) {
            return false;
        }

        $updated = DB::table('user_recovery_codes')
            ->where('user_id', $userId)
            ->where('code_hash', $this->recoveryHash($normalized))
            ->whereNull('used_at')
            ->update(['used_at' => gmdate('Y-m-d H:i:s')]);

        return $updated === 1;
    }

    /**
     * @param User|array<string, mixed> $user
     */
    public function isTrustedBrowser(User|array $user, ?Request $request = null): bool
    {
        $resolved = $request ?? request();
        $value = $resolved->cookie(self::TRUST_COOKIE);
        if (!is_string($value) || preg_match('/^(\d{10})\.([A-Za-z0-9_-]{16})\.([a-f0-9]{64})$/D', $value, $match) !== 1) {
            return false;
        }

        $issued = (int) $match[1];

        return $issued > time() - self::TRUST_SECONDS
            && $issued <= time() + 60
            && hash_equals($this->trustSignature($user, $issued, $match[2]), $match[3]);
    }

    /**
     * @param User|array<string, mixed> $user
     */
    public function trustBrowser(User|array $user, ?Request $request = null): HttpFoundationCookie
    {
        $cookie = Cookie::make(
            name: self::TRUST_COOKIE,
            value: $this->issueTrustToken($user),
            minutes: intdiv(self::TRUST_SECONDS, 60),
            path: '/',
            domain: null,
            secure: $this->keys->isProduction() || $this->fingerprint->isHttps($request),
            httpOnly: true,
            raw: false,
            sameSite: 'lax',
        );

        Cookie::queue($cookie);

        return $cookie;
    }

    /**
     * @param User|array<string, mixed> $user
     */
    public function issueTrustToken(User|array $user, ?int $issuedAt = null): string
    {
        $issued = $issuedAt ?? time();
        $nonce = rtrim(strtr(base64_encode(random_bytes(12)), '+/', '-_'), '=');

        return $issued . '.' . $nonce . '.' . $this->trustSignature($user, $issued, $nonce);
    }

    /**
     * @param User|array<string, mixed> $user
     */
    private function trustSignature(User|array $user, int $issued, string $nonce): string
    {
        $userId = $user instanceof User ? (int) $user->id : (int) ($user['id'] ?? 0);
        $sessionVersion = $user instanceof User ? (int) $user->session_version : (int) ($user['session_version'] ?? 1);
        $rawEnabledAt = $user instanceof User ? $user->totp_enabled_at : ($user['totp_enabled_at'] ?? null);
        $enabledAt = $this->normalizeTimestamp($rawEnabledAt);

        return hash_hmac(
            'sha256',
            '2fa-trust|' . $userId . '|' . $enabledAt . '|' . $sessionVersion . '|' . $issued . '|' . $nonce,
            $this->keys->appKey()
        );
    }

    private function normalizeTimestamp(mixed $value): string
    {
        if ($value instanceof DateTimeInterface) {
            return CarbonImmutable::instance($value)->utc()->format('Y-m-d H:i:s');
        }
        if (is_string($value) && trim($value) !== '') {
            return CarbonImmutable::parse($value, 'UTC')->utc()->format('Y-m-d H:i:s');
        }

        return '';
    }

    /**
     * @return list<string>
     */
    private function replaceRecoveryCodes(int $userId): array
    {
        DB::table('user_recovery_codes')->where('user_id', $userId)->delete();

        $codes = [];
        $rows = [];
        $now = gmdate('Y-m-d H:i:s');
        while (count($codes) < self::RECOVERY_CODES) {
            $raw = strtolower(substr(self::base32Encode(random_bytes(8)), 0, 10));
            if (isset($codes[$raw])) {
                continue;
            }
            $codes[$raw] = substr($raw, 0, 5) . '-' . substr($raw, 5);
            $rows[] = [
                'user_id' => $userId,
                'code_hash' => $this->recoveryHash($raw),
                'used_at' => null,
                'created_at' => $now,
            ];
        }

        DB::table('user_recovery_codes')->insert($rows);

        return array_values($codes);
    }

    private function recoveryHash(string $normalized): string
    {
        return hash_hmac('sha256', 'recovery|' . $normalized, $this->keys->appKey());
    }

    private static function base32Encode(string $bytes): string
    {
        $bits = '';
        foreach (str_split($bytes) as $byte) {
            $bits .= str_pad(decbin(ord($byte)), 8, '0', STR_PAD_LEFT);
        }

        $out = '';
        foreach (str_split($bits, 5) as $chunk) {
            $out .= self::BASE32[(int) bindec(str_pad($chunk, 5, '0'))];
        }

        return $out;
    }

    private static function base32Decode(string $text): string
    {
        $normalized = strtoupper(preg_replace('/[\s=]+/', '', $text) ?? '');
        $bits = '';
        foreach (str_split($normalized) as $char) {
            if ($char === '') {
                continue;
            }
            $value = strpos(self::BASE32, $char);
            if ($value === false) {
                throw new InvalidArgumentException('Chave de verificação inválida.');
            }
            $bits .= str_pad(decbin($value), 5, '0', STR_PAD_LEFT);
        }

        $out = '';
        foreach (str_split($bits, 8) as $chunk) {
            if (strlen($chunk) === 8) {
                $out .= chr((int) bindec($chunk));
            }
        }

        return $out;
    }
}
