<?php

declare(strict_types=1);

namespace App\Domain\Auth;

use App\Domain\Security\AppKeyResolver;
use App\Domain\Security\RequestFingerprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cookie;
use Symfony\Component\HttpFoundation\Cookie as HttpFoundationCookie;

/**
 * Smart escalating brute-force protection modeled on Microsoft Entra / Amazon Cognito:
 * 1. Account + IP: from the 5th failure, escalating locks of 5, 15, 30 and 60 minutes.
 * 2. Account from unfamiliar devices: 20 failures lock the account for unfamiliar devices only,
 *    sparing the owner's familiar browser (signed cookie).
 * 3. IP across accounts: 30 failures lock the IP (escalating) against password spraying.
 */
final class LoginThrottle
{
    public const DEVICE_COOKIE = 'grupizo_device';

    private const ACCOUNT_IP_THRESHOLD = 5;
    private const ACCOUNT_IP_LADDER = [300, 900, 1800, 3600];
    private const ACCOUNT_THRESHOLD = 20;
    private const ACCOUNT_LADDER = [3600, 7200, 14400];
    private const IP_THRESHOLD = 30;
    private const IP_LADDER = [900, 1800, 3600];
    private const QUIET_SECONDS = 86400;
    private const DEVICE_TTL = 180 * 86400;

    public function __construct(
        private readonly RateLimiter $limiter,
        private readonly AppKeyResolver $keys,
        private readonly RequestFingerprint $fingerprint,
    ) {
    }

    public function blockedFor(string $scope, string $email, ?Request $request = null): int
    {
        $wait = max(
            $this->limiter->lockRemaining($scope, $this->accountIpKey($scope, $email, $request)),
            $this->limiter->lockRemaining($scope . '_ip', $this->ipKey($scope, $request)),
        );

        if (!$this->isFamiliarDevice($scope, $email, $request)) {
            $wait = max($wait, $this->limiter->lockRemaining($scope . '_acct', $this->accountKey($scope, $email)));
        }

        return $wait;
    }

    public function failure(string $scope, string $email, ?Request $request = null): void
    {
        $this->limiter->registerEscalatingFailure(
            $scope,
            $this->accountIpKey($scope, $email, $request),
            self::ACCOUNT_IP_THRESHOLD,
            self::ACCOUNT_IP_LADDER,
            self::QUIET_SECONDS
        );
        $this->limiter->registerEscalatingFailure(
            $scope . '_ip',
            $this->ipKey($scope, $request),
            self::IP_THRESHOLD,
            self::IP_LADDER,
            self::QUIET_SECONDS
        );

        if (!$this->isFamiliarDevice($scope, $email, $request)) {
            $this->limiter->registerEscalatingFailure(
                $scope . '_acct',
                $this->accountKey($scope, $email),
                self::ACCOUNT_THRESHOLD,
                self::ACCOUNT_LADDER,
                self::QUIET_SECONDS
            );
        }
    }

    public function captchaFailure(string $scope, string $email, ?Request $request = null): void
    {
        $this->limiter->registerEscalatingFailure(
            $scope,
            $this->accountIpKey($scope, $email, $request),
            self::ACCOUNT_IP_THRESHOLD,
            self::ACCOUNT_IP_LADDER,
            self::QUIET_SECONDS
        );
        $this->limiter->registerEscalatingFailure(
            $scope . '_ip',
            $this->ipKey($scope, $request),
            self::IP_THRESHOLD,
            self::IP_LADDER,
            self::QUIET_SECONDS
        );
    }

    public function success(
        string $scope,
        string $email,
        bool $rememberDevice = true,
        ?Request $request = null,
    ): ?HttpFoundationCookie {
        $this->limiter->clear($scope, $this->accountIpKey($scope, $email, $request));
        if (!$rememberDevice) {
            return null;
        }

        $cookie = Cookie::make(
            name: self::DEVICE_COOKIE,
            value: $this->issueDeviceToken($scope, $email),
            minutes: intdiv(self::DEVICE_TTL, 60),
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

    public function reset(string $scope, string $email, ?Request $request = null): void
    {
        $this->limiter->clear($scope, $this->accountIpKey($scope, $email, $request));
        $this->limiter->clear($scope . '_acct', $this->accountKey($scope, $email));
    }

    public function waitMessage(int $seconds): string
    {
        return __('common.errors.too_many_attempts_wait', [
            'minutes' => (string) max(1, (int) ceil($seconds / 60)),
        ]);
    }

    public function issueDeviceToken(string $scope, string $email, ?int $issuedAt = null): string
    {
        $issued = $issuedAt ?? time();
        $nonce = rtrim(strtr(base64_encode(random_bytes(12)), '+/', '-_'), '=');

        return $issued . '.' . $nonce . '.' . $this->deviceSignature($scope, $email, $issued, $nonce);
    }

    public function isFamiliarDevice(string $scope, string $email, ?Request $request = null): bool
    {
        $resolved = $request ?? request();
        $value = $resolved->cookie(self::DEVICE_COOKIE);
        if (!is_string($value) || preg_match('/^(\d{10})\.([A-Za-z0-9_-]{16})\.([a-f0-9]{64})$/D', $value, $match) !== 1) {
            return false;
        }

        $issued = (int) $match[1];

        return $issued > time() - self::DEVICE_TTL
            && $issued <= time() + 60
            && hash_equals($this->deviceSignature($scope, $email, $issued, $match[2]), $match[3]);
    }

    private function deviceSignature(string $scope, string $email, int $issued, string $nonce): string
    {
        $normalizedScope = $scope === 'login_2fa' ? 'login' : $scope;

        return hash_hmac(
            'sha256',
            'login-device|' . $normalizedScope . '|' . $email . '|' . $issued . '|' . $nonce,
            $this->keys->appKey()
        );
    }

    private function accountIpKey(string $scope, string $email, ?Request $request = null): string
    {
        return $this->limiter->key($scope, $email, $request);
    }

    private function accountKey(string $scope, string $email): string
    {
        return hash_hmac('sha256', $scope . '|account|' . $email, $this->keys->appKey());
    }

    private function ipKey(string $scope, ?Request $request = null): string
    {
        return hash_hmac('sha256', $scope . '|ip|' . $this->fingerprint->ip($request), $this->keys->appKey());
    }
}
