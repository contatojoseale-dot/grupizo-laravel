<?php

declare(strict_types=1);

use BaconQrCode\Renderer\Image\SvgImageBackEnd;
use BaconQrCode\Renderer\ImageRenderer;
use BaconQrCode\Renderer\RendererStyle\RendererStyle;
use BaconQrCode\Writer;

/**
 * Two-step verification with authenticator apps (Google Authenticator, Microsoft Authenticator, Authy, 2FAS,
 * Bitwarden...): TOTP per RFC 6238, SHA-1, 6 digits, 30-second steps. No SMS and no external API: the app and
 * Grupizo share a secret once (QR code) and each computes the codes on its own.
 */
final class TwoFactor
{
    private const PERIOD = 30;
    private const DIGITS = 6;
    private const DRIFT_STEPS = 1;
    private const RECOVERY_CODES = 10;
    private const TRUST_SECONDS = 30 * 86400;
    private const TRUST_COOKIE = 'grupizo_2fa_trust';
    private const BASE32 = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';

    public static function generateSecret(): string
    {
        return self::base32Encode(random_bytes(20));
    }

    /** Code for a time step (exposed for tests). */
    public static function codeAt(string $secret, int $step): string
    {
        $hash = hash_hmac('sha1', pack('J', $step), self::base32Decode($secret), true);
        $offset = ord($hash[19]) & 0x0F;
        $value = ((ord($hash[$offset]) & 0x7F) << 24) | (ord($hash[$offset + 1]) << 16) | (ord($hash[$offset + 2]) << 8) | ord($hash[$offset + 3]);
        return str_pad((string) ($value % (10 ** self::DIGITS)), self::DIGITS, '0', STR_PAD_LEFT);
    }

    public static function currentStep(?int $time = null): int
    {
        return intdiv($time ?? time(), self::PERIOD);
    }

    /** Matching time step (±30 s of clock drift), never one already used. */
    public static function matchStep(string $secret, string $code, ?int $lastStep, ?int $time = null): ?int
    {
        $code = preg_replace('/\s+/', '', $code) ?? '';
        if (preg_match('/^\d{6}$/D', $code) !== 1) {
            return null;
        }
        $now = self::currentStep($time);
        for ($step = $now - self::DRIFT_STEPS; $step <= $now + self::DRIFT_STEPS; $step++) {
            if ($lastStep !== null && $step <= $lastStep) {
                continue;
            }
            if (hash_equals(self::codeAt($secret, $step), $code)) {
                return $step;
            }
        }
        return null;
    }

    public static function provisioningUri(string $secret, string $email): string
    {
        $issuer = 'Grupizo';
        $host = (string) parse_url(Config::appUrl(), PHP_URL_HOST);
        $label = rawurlencode($issuer . ($host !== '' ? ' (' . $host . ')' : '') . ':' . $email);
        return 'otpauth://totp/' . $label . '?' . http_build_query(['secret' => $secret, 'issuer' => $issuer,
            'algorithm' => 'SHA1', 'digits' => self::DIGITS, 'period' => self::PERIOD], '', '&', PHP_QUERY_RFC3986);
    }

    /** QR code as inline SVG (no external request, nothing leaves the server). */
    public static function qrSvg(string $uri): string
    {
        require_once APP_ROOT . '/vendor/autoload.php'; // Composer is loaded only where a library is needed.
        $svg = (new Writer(new ImageRenderer(new RendererStyle(232, 1), new SvgImageBackEnd())))->writeString($uri);
        return preg_replace('/^<\?xml[^>]*>\s*/', '', $svg) ?? $svg;
    }

    public static function formatSecret(string $secret): string
    {
        return trim(chunk_split($secret, 4, ' '));
    }

    // ---- account state --------------------------------------------------------------------------------

    /** @param array<string,mixed> $user */
    public static function isEnabled(array $user): bool
    {
        return !empty($user['totp_enabled_at']) && !empty($user['totp_secret_ciphertext']);
    }

    /** Verifies a code for an enabled account and consumes its time step (a code works only once). */
    public static function verifyForUser(int $userId, string $code): bool
    {
        $pdo = Database::connection();
        $select = $pdo->prepare('SELECT totp_secret_ciphertext, totp_last_step FROM users WHERE id = :id AND totp_enabled_at IS NOT NULL');
        $select->execute(['id' => $userId]);
        $row = $select->fetch();
        if (!is_array($row) || !is_string($row['totp_secret_ciphertext'])) {
            return false;
        }
        $step = self::matchStep(
            PersonalData::decrypt($row['totp_secret_ciphertext']),
            $code,
            $row['totp_last_step'] === null ? null : (int) $row['totp_last_step']
        );
        if ($step === null) {
            return false;
        }
        $mark = $pdo->prepare('UPDATE users SET totp_last_step = :step WHERE id = :id AND (totp_last_step IS NULL OR totp_last_step < :previous)');
        $mark->execute(['step' => $step, 'id' => $userId, 'previous' => $step]);
        return $mark->rowCount() === 1;
    }

    /** Turns verification on after the first code was confirmed; returns the recovery codes (shown once). @return list<string> */
    public static function enable(int $userId, string $secret, int $confirmedStep): array
    {
        $pdo = Database::connection();
        $pdo->beginTransaction();
        try {
            $pdo->prepare('UPDATE users SET totp_secret_ciphertext = :secret, totp_enabled_at = :now, totp_last_step = :step WHERE id = :id')
                ->execute(['secret' => PersonalData::encrypt($secret), 'now' => gmdate('Y-m-d H:i:s'), 'step' => $confirmedStep, 'id' => $userId]);
            $codes = self::replaceRecoveryCodes($pdo, $userId);
            $pdo->commit();
            return $codes;
        } catch (Throwable $exception) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $exception;
        }
    }

    public static function disable(int $userId): void
    {
        $pdo = Database::connection();
        $pdo->beginTransaction();
        try {
            $pdo->prepare('UPDATE users SET totp_secret_ciphertext = NULL, totp_enabled_at = NULL, totp_last_step = NULL WHERE id = :id')->execute(['id' => $userId]);
            $pdo->prepare('DELETE FROM user_recovery_codes WHERE user_id = :id')->execute(['id' => $userId]);
            $pdo->commit();
        } catch (Throwable $exception) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $exception;
        }
    }

    /** @return list<string> */
    public static function regenerateRecoveryCodes(int $userId): array
    {
        $pdo = Database::connection();
        $pdo->beginTransaction();
        try {
            $codes = self::replaceRecoveryCodes($pdo, $userId);
            $pdo->commit();
            return $codes;
        } catch (Throwable $exception) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $exception;
        }
    }

    public static function remainingRecoveryCodes(int $userId): int
    {
        $statement = Database::connection()->prepare('SELECT COUNT(*) FROM user_recovery_codes WHERE user_id = :id AND used_at IS NULL');
        $statement->execute(['id' => $userId]);
        return (int) $statement->fetchColumn();
    }

    /** Each recovery code signs in once. */
    public static function consumeRecoveryCode(int $userId, string $code): bool
    {
        $normalized = strtolower(preg_replace('/[^A-Za-z0-9]/', '', $code) ?? '');
        if (strlen($normalized) !== 10) {
            return false;
        }
        $statement = Database::connection()->prepare('UPDATE user_recovery_codes SET used_at = :now WHERE user_id = :id AND code_hash = :hash AND used_at IS NULL');
        $statement->execute(['now' => gmdate('Y-m-d H:i:s'), 'id' => $userId, 'hash' => self::recoveryHash($normalized)]);
        return $statement->rowCount() === 1;
    }

    // ---- "remember this browser for 30 days" ------------------------------------------------------------

    /** @param array<string,mixed> $user */
    public static function isTrustedBrowser(array $user): bool
    {
        $value = $_COOKIE[self::TRUST_COOKIE] ?? null;
        if (!is_string($value) || preg_match('/^(\d{10})\.([A-Za-z0-9_-]{16})\.([a-f0-9]{64})$/D', $value, $match) !== 1) {
            return false;
        }
        $issued = (int) $match[1];
        return $issued > time() - self::TRUST_SECONDS && $issued <= time() + 60
            && hash_equals(self::trustSignature($user, $issued, $match[2]), $match[3]);
    }

    /** @param array<string,mixed> $user */
    public static function trustBrowser(array $user): void
    {
        $issued = time();
        $nonce = rtrim(strtr(base64_encode(random_bytes(12)), '+/', '-_'), '=');
        setcookie(self::TRUST_COOKIE, $issued . '.' . $nonce . '.' . self::trustSignature($user, $issued, $nonce), [
            'expires' => $issued + self::TRUST_SECONDS, 'path' => '/', 'httponly' => true, 'samesite' => 'Lax',
            'secure' => Config::isProduction() || Security::isHttpsRequest(),
        ]);
    }

    /** Bound to the account, when verification was enabled and the session version: disabling, re-enabling or changing the password invalidates it. @param array<string,mixed> $user */
    private static function trustSignature(array $user, int $issued, string $nonce): string
    {
        return hash_hmac('sha256', '2fa-trust|' . (int) $user['id'] . '|' . (string) ($user['totp_enabled_at'] ?? '') . '|'
            . (int) ($user['session_version'] ?? 1) . '|' . $issued . '|' . $nonce, Config::appKey());
    }

    // ---- helpers ------------------------------------------------------------------------------------------

    /** @return list<string> */
    private static function replaceRecoveryCodes(PDO $pdo, int $userId): array
    {
        $pdo->prepare('DELETE FROM user_recovery_codes WHERE user_id = :id')->execute(['id' => $userId]);
        $insert = $pdo->prepare('INSERT INTO user_recovery_codes (user_id, code_hash) VALUES (:id, :hash)');
        $codes = [];
        while (count($codes) < self::RECOVERY_CODES) {
            $raw = strtolower(substr(self::base32Encode(random_bytes(8)), 0, 10));
            if (isset($codes[$raw])) {
                continue;
            }
            $insert->execute(['id' => $userId, 'hash' => self::recoveryHash($raw)]);
            $codes[$raw] = substr($raw, 0, 5) . '-' . substr($raw, 5);
        }
        return array_values($codes);
    }

    private static function recoveryHash(string $normalized): string
    {
        return hash_hmac('sha256', 'recovery|' . $normalized, Config::appKey());
    }

    private static function base32Encode(string $bytes): string
    {
        $bits = '';
        foreach (str_split($bytes) as $byte) {
            $bits .= str_pad(decbin(ord($byte)), 8, '0', STR_PAD_LEFT);
        }
        $out = '';
        foreach (str_split($bits, 5) as $chunk) {
            $out .= self::BASE32[bindec(str_pad($chunk, 5, '0'))];
        }
        return $out;
    }

    private static function base32Decode(string $text): string
    {
        $text = strtoupper(preg_replace('/[\s=]+/', '', $text) ?? '');
        $bits = '';
        foreach (str_split($text) as $char) {
            $value = strpos(self::BASE32, $char);
            if ($value === false) {
                throw new InvalidArgumentException('Chave de verificação inválida.');
            }
            $bits .= str_pad(decbin($value), 5, '0', STR_PAD_LEFT);
        }
        $out = '';
        foreach (str_split($bits, 8) as $chunk) {
            if (strlen($chunk) === 8) {
                $out .= chr(bindec($chunk));
            }
        }
        return $out;
    }
}
