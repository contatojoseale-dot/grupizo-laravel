<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Domain\Auth\LoginThrottle;
use App\Domain\Auth\RateLimiter;
use App\Domain\Auth\TwoFactorService;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

final class ThrottleAndTwoFactorTest extends TestCase
{
    use RefreshDatabase;

    public function testLoginThrottleEscalatesSparesFamiliarBrowsersStopsSprayingAndResets(): void
    {
        $throttle = app(LoginThrottle::class);
        $victim = 'dono@example.test';
        $from = static fn (string $ip, array $cookies = []): Request => Request::create(
            '/login',
            'POST',
            [],
            $cookies,
            [],
            ['REMOTE_ADDR' => $ip]
        );
        $expireLocks = static fn (): int => DB::table('auth_throttles')->update(['locked_until' => '2000-01-01 00:00:00']);

        // 1. Account + IP: 4 failures pass, 5th locks 5m, escalates 15m, 30m, 60m, 60m.
        $reqA = $from('203.0.113.10');
        for ($i = 1; $i <= 4; $i++) {
            $throttle->failure('login', $victim, $reqA);
        }
        self::assertSame(0, $throttle->blockedFor('login', $victim, $reqA));

        $throttle->failure('login', $victim, $reqA);
        $wait = $throttle->blockedFor('login', $victim, $reqA);
        self::assertGreaterThan(280, $wait);
        self::assertLessThanOrEqual(300, $wait);
        self::assertStringContainsString('5', $throttle->waitMessage($wait));

        foreach ([900, 1800, 3600, 3600] as $expected) {
            $expireLocks();
            $throttle->failure('login', $victim, $reqA);
            $escalated = $throttle->blockedFor('login', $victim, $reqA);
            self::assertGreaterThan($expected - 20, $escalated);
            self::assertLessThanOrEqual($expected, $escalated);
        }

        // Same account from another IP is not locked by Account + IP lock.
        self::assertSame(0, $throttle->blockedFor('login', $victim, $from('198.51.100.20')));

        // 2. Distributed attack: 20 failures from distinct IPs lock unfamiliar browsers only.
        DB::table('auth_throttles')->delete();
        for ($i = 1; $i <= 20; $i++) {
            $throttle->failure('login', $victim, $from('192.0.2.' . $i));
        }
        self::assertGreaterThanOrEqual(3500, $throttle->blockedFor('login', $victim, $from('192.0.2.200')));

        $ownerCookie = [LoginThrottle::DEVICE_COOKIE => $throttle->issueDeviceToken('login', $victim)];
        self::assertSame(0, $throttle->blockedFor('login', $victim, $from('192.0.2.200', $ownerCookie)));

        $otherCookie = [LoginThrottle::DEVICE_COOKIE => $throttle->issueDeviceToken('login', 'outra@example.test')];
        self::assertGreaterThan(0, $throttle->blockedFor('login', $victim, $from('192.0.2.200', $otherCookie)));

        $forgedCookie = [LoginThrottle::DEVICE_COOKIE => '1.forged0123456789.' . str_repeat('a', 64)];
        self::assertGreaterThan(0, $throttle->blockedFor('login', $victim, $from('192.0.2.200', $forgedCookie)));

        // Typos on familiar browser do not count towards global account lock.
        DB::table('auth_throttles')->delete();
        for ($i = 1; $i <= 25; $i++) {
            $throttle->failure('login', $victim, $from('192.0.2.' . $i, $ownerCookie));
        }
        self::assertSame(0, $throttle->blockedFor('login', $victim, $from('192.0.2.201')));

        // Two-step verification honours sign-in's familiar browser.
        DB::table('auth_throttles')->delete();
        for ($i = 1; $i <= 20; $i++) {
            $throttle->failure('login_2fa', $victim, $from('192.0.2.' . $i));
        }
        self::assertGreaterThan(0, $throttle->blockedFor('login_2fa', $victim, $from('192.0.2.240')));
        self::assertSame(0, $throttle->blockedFor('login_2fa', $victim, $from('192.0.2.240', $ownerCookie)));

        // 3. Password spraying: 30 failures from 1 IP across accounts lock that IP.
        DB::table('auth_throttles')->delete();
        $sprayReq = $from('203.0.113.99');
        for ($i = 1; $i <= 30; $i++) {
            $throttle->failure('login', "user{$i}@example.test", $sprayReq);
        }
        self::assertGreaterThanOrEqual(880, $throttle->blockedFor('login', 'nova@example.test', $sprayReq));
        self::assertSame(0, $throttle->blockedFor('login', 'nova@example.test', $from('203.0.113.100')));

        // 4. Captcha failures throttle IP/Account+IP without locking account globally.
        DB::table('auth_throttles')->delete();
        for ($i = 1; $i <= 22; $i++) {
            $throttle->captchaFailure('login', $victim, $from('198.18.0.' . $i));
        }
        self::assertSame(0, $throttle->blockedFor('login', $victim, $from('198.18.1.99')));

        // 5. Success clears Account+IP counter; password reset lifts global account lock.
        DB::table('auth_throttles')->delete();
        for ($i = 1; $i <= 4; $i++) {
            $throttle->failure('login', $victim, $reqA);
        }
        $cookie = $throttle->success('login', $victim, true, $reqA);
        self::assertNotNull($cookie);
        self::assertSame(LoginThrottle::DEVICE_COOKIE, $cookie->getName());
        $throttle->failure('login', $victim, $reqA);
        self::assertSame(0, $throttle->blockedFor('login', $victim, $reqA));

        for ($i = 1; $i <= 20; $i++) {
            $throttle->failure('login', $victim, $from('192.0.2.' . $i));
        }
        self::assertGreaterThan(0, $throttle->blockedFor('login', $victim, $from('192.0.2.250')));
        $throttle->reset('login', $victim, $from('192.0.2.250'));
        self::assertSame(0, $throttle->blockedFor('login', $victim, $from('192.0.2.250')));

        // 6. Unknown emails are throttled identically (no enumeration).
        $unknownReq = $from('203.0.113.50');
        for ($i = 1; $i <= 5; $i++) {
            $throttle->failure('login', 'ninguem@example.test', $unknownReq);
        }
        self::assertGreaterThan(0, $throttle->blockedFor('login', 'ninguem@example.test', $unknownReq));
    }

    public function testWindowedRateLimiterEnforcesLimitAndClears(): void
    {
        $limiter = app(RateLimiter::class);
        $request = Request::create('/forgot-password', 'POST', [], [], [], ['REMOTE_ADDR' => '198.51.100.44']);
        $key = $limiter->key('forgot_password', 'user@example.test', $request);

        self::assertTrue($limiter->isAllowed('forgot_password', $key));
        $limiter->registerFailure('forgot_password', $key, 2, 3600, 900);
        self::assertTrue($limiter->isAllowed('forgot_password', $key));
        $limiter->registerFailure('forgot_password', $key, 2, 3600, 900);
        self::assertFalse($limiter->isAllowed('forgot_password', $key));

        $limiter->clear('forgot_password', $key);
        self::assertTrue($limiter->isAllowed('forgot_password', $key));
    }

    public function testTwoFactorLifecycleSingleUseRecoveryCodesAndTrustedBrowser(): void
    {
        $service = app(TwoFactorService::class);
        $user = User::factory()->create(['email' => 'dono@example.test', 'session_version' => 1]);

        $secret = TwoFactorService::generateSecret();
        $codes = $service->enable($user->id, $secret, TwoFactorService::currentStep() - 5);

        $fresh = $user->fresh();
        self::assertInstanceOf(User::class, $fresh);
        self::assertTrue($service->isEnabled($fresh));
        self::assertSame(2, $fresh->session_version);
        self::assertStringNotContainsString($secret, (string) $fresh->totp_secret_ciphertext);
        self::assertCount(10, $codes);
        self::assertCount(10, array_unique($codes));

        // Valid code signs in once; replay is rejected.
        $currentCode = TwoFactorService::codeAt($secret, TwoFactorService::currentStep());
        self::assertTrue($service->verifyForUser($fresh->id, $currentCode));
        self::assertFalse($service->verifyForUser($fresh->id, $currentCode));

        // Recovery codes: accepted once, case-insensitive, with or without dash.
        self::assertTrue($service->consumeRecoveryCode($fresh->id, strtoupper(str_replace('-', '', $codes[0]))));
        self::assertFalse($service->consumeRecoveryCode($fresh->id, $codes[0]));
        self::assertSame(9, $service->remainingRecoveryCodes($fresh->id));

        $renewed = $service->regenerateRecoveryCodes($fresh->id);
        self::assertFalse($service->consumeRecoveryCode($fresh->id, $codes[1]));
        self::assertTrue($service->consumeRecoveryCode($fresh->id, $renewed[0]));

        // Trusted browser: bound to account id, totp_enabled_at, and session_version.
        $trustCookie = $service->trustBrowser($fresh);
        $trustedRequest = Request::create('/login', 'POST', [], [
            TwoFactorService::TRUST_COOKIE => (string) $trustCookie->getValue(),
        ]);
        self::assertTrue($service->isTrustedBrowser($fresh, $trustedRequest));

        $bumpedUser = [
            'id' => $fresh->id,
            'totp_enabled_at' => $fresh->totp_enabled_at,
            'session_version' => $fresh->session_version + 1,
        ];
        self::assertFalse($service->isTrustedBrowser($bumpedUser, $trustedRequest));

        $otherAccount = [
            'id' => $fresh->id + 999,
            'totp_enabled_at' => $fresh->totp_enabled_at,
            'session_version' => $fresh->session_version,
        ];
        self::assertFalse($service->isTrustedBrowser($otherAccount, $trustedRequest));

        $forgedRequest = Request::create('/login', 'POST', [], [
            TwoFactorService::TRUST_COOKIE => '1000000000.abcdefghijklmnop.' . str_repeat('0', 64),
        ]);
        self::assertFalse($service->isTrustedBrowser($fresh, $forgedRequest));

        // Disabling clears secret, recovery codes, and bumps session_version.
        $service->disable($fresh->id);
        $disabled = $fresh->fresh();
        self::assertInstanceOf(User::class, $disabled);
        self::assertFalse($service->isEnabled($disabled));
        self::assertSame(3, $disabled->session_version);
        self::assertSame(0, $service->remainingRecoveryCodes($disabled->id));
    }
}
