<?php

declare(strict_types=1);

/**
 * Brute-force protection for password sign-in, modeled on Microsoft Entra smart lockout and Amazon Cognito:
 *
 * 1. Account + IP: from the 5th failure, escalating locks of 5, 15, 30 and 60 minutes. Stops guessing one
 *    password from one place, and only locks that place out.
 * 2. Account from unfamiliar devices: 20 failures from browsers that never signed in to it lock the account
 *    for unfamiliar devices only. A distributed attack stops, while the owner, on a browser where they already
 *    signed in (signed cookie), keeps getting in. A stranger therefore cannot lock the owner out.
 * 3. IP across accounts: 30 failures lock the IP (escalating), against password spraying.
 *
 * Counters reset after 24 hours without failures, or with a successful sign-in / password reset. Unknown
 * e-mails are counted the same way, so the responses never reveal whether an account exists.
 */
final class LoginThrottle
{
    private const ACCOUNT_IP_THRESHOLD = 5;
    private const ACCOUNT_IP_LADDER = [300, 900, 1800, 3600];
    private const ACCOUNT_THRESHOLD = 20;
    private const ACCOUNT_LADDER = [3600, 7200, 14400];
    private const IP_THRESHOLD = 30;
    private const IP_LADDER = [900, 1800, 3600];
    private const QUIET_SECONDS = 86400;
    private const DEVICE_TTL = 180 * 86400;

    /** Seconds the caller must wait before trying again (0 = allowed). */
    public static function blockedFor(string $scope, string $email): int
    {
        $wait = max(
            RateLimiter::lockRemaining($scope, self::accountIpKey($scope, $email)),
            RateLimiter::lockRemaining($scope . '_ip', self::ipKey($scope)),
        );
        if (!self::isFamiliarDevice($scope, $email)) {
            $wait = max($wait, RateLimiter::lockRemaining($scope . '_acct', self::accountKey($scope, $email)));
        }
        return $wait;
    }

    public static function failure(string $scope, string $email): void
    {
        RateLimiter::registerEscalatingFailure($scope, self::accountIpKey($scope, $email), self::ACCOUNT_IP_THRESHOLD, self::ACCOUNT_IP_LADDER, self::QUIET_SECONDS);
        RateLimiter::registerEscalatingFailure($scope . '_ip', self::ipKey($scope), self::IP_THRESHOLD, self::IP_LADDER, self::QUIET_SECONDS);
        // Typos on a browser the owner already uses never count towards locking the account for everyone else.
        if (!self::isFamiliarDevice($scope, $email)) {
            RateLimiter::registerEscalatingFailure($scope . '_acct', self::accountKey($scope, $email), self::ACCOUNT_THRESHOLD, self::ACCOUNT_LADDER, self::QUIET_SECONDS);
        }
    }

    /** Successful sign-in: clears this place's counter and (unless told otherwise) remembers this browser as familiar. */
    public static function success(string $scope, string $email, bool $rememberDevice = true): void
    {
        RateLimiter::clear($scope, self::accountIpKey($scope, $email));
        if (!$rememberDevice) {
            return;
        }
        $issued = time();
        $nonce = rtrim(strtr(base64_encode(random_bytes(12)), '+/', '-_'), '=');
        $value = $issued . '.' . $nonce . '.' . self::deviceSignature($scope, $email, $issued, $nonce);
        setcookie(self::deviceCookie($scope), $value, [
            'expires' => $issued + self::DEVICE_TTL, 'path' => '/', 'httponly' => true, 'samesite' => 'Lax',
            'secure' => Config::isProduction() || Security::isHttpsRequest(),
        ]);
    }

    /** A password reset proves ownership: lift the account-wide lock and this place's lock. */
    public static function reset(string $scope, string $email): void
    {
        RateLimiter::clear($scope, self::accountIpKey($scope, $email));
        RateLimiter::clear($scope . '_acct', self::accountKey($scope, $email));
    }

    public static function waitMessage(int $seconds): string
    {
        return __('common.errors.too_many_attempts_wait', ['minutes' => (string) max(1, (int) ceil($seconds / 60))]);
    }

    private static function isFamiliarDevice(string $scope, string $email): bool
    {
        $value = $_COOKIE[self::deviceCookie($scope)] ?? null;
        if (!is_string($value) || preg_match('/^(\d{10})\.([A-Za-z0-9_-]{16})\.([a-f0-9]{64})$/D', $value, $match) !== 1) {
            return false;
        }
        $issued = (int) $match[1];
        return $issued > time() - self::DEVICE_TTL && $issued <= time() + 60
            && hash_equals(self::deviceSignature($scope, $email, $issued, $match[2]), $match[3]);
    }

    private static function deviceSignature(string $scope, string $email, int $issued, string $nonce): string
    {
        // The two-step code shares the sign-in's familiar browser, so knowing the password is not enough to lock
        // the owner out of the second step from elsewhere.
        $scope = $scope === 'login_2fa' ? 'login' : $scope;
        return hash_hmac('sha256', 'login-device|' . $scope . '|' . $email . '|' . $issued . '|' . $nonce, Config::appKey());
    }

    private static function deviceCookie(string $scope): string
    {
        return $scope === 'admin_login' ? 'grupizo_admin_device' : 'grupizo_device';
    }

    private static function accountIpKey(string $scope, string $email): string
    {
        return RateLimiter::key($scope, $email);
    }

    private static function accountKey(string $scope, string $email): string
    {
        return hash_hmac('sha256', $scope . '|account|' . $email, Config::appKey());
    }

    private static function ipKey(string $scope): string
    {
        return hash_hmac('sha256', $scope . '|ip|' . Security::requestIp(), Config::appKey());
    }
}
