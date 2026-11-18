<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Domain\Security\AuditCatalog;
use App\Domain\Security\AuditLogger;
use App\Domain\Security\CaptchaService;
use App\Domain\Security\PasswordBreachCheck;
use App\Domain\Security\PasswordPolicy;
use App\Domain\Security\RequestFingerprint;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

final class SecurityPrimitivesTest extends TestCase
{
    use RefreshDatabase;

    public function testPasswordPolicyEnforcesComplexitySequencesEmailAndHashing(): void
    {
        $policy = app(PasswordPolicy::class);

        self::assertSame('ana@empresa.com', $policy->normalizeEmail('  ANA@Empresa.COM '));
        self::assertTrue($policy->isValidEmail('ana@empresa.com'));
        self::assertFalse($policy->isValidEmail('not-an-email'));

        self::assertNotNull($policy->error('Curta1!', 'ana@empresa.com'));
        self::assertNotNull($policy->error('apenasminusculas', 'ana@empresa.com'));
        self::assertNotNull($policy->error('AnaSegura99!', 'ana@empresa.com'));
        self::assertNotNull($policy->error('Segura1234!', 'ana@empresa.com'));
        self::assertNotNull($policy->error('password123!', 'ana@empresa.com'));
        self::assertNull($policy->error('Cedar!Ridge72*Atlas', 'ana@empresa.com'));

        $emptyStrength = $policy->strength('');
        self::assertSame(0, $emptyStrength['score']);

        $weakStrength = $policy->strength('weakpass');
        self::assertSame(1, $weakStrength['score']);
        self::assertSame(__('auth.password.weak'), $policy->strength('weak')['label']);

        $strongStrength = $policy->strength('Cedar!Ridge72*Atlas', 'ana@empresa.com');
        self::assertSame(4, $strongStrength['score']);

        $hash = $policy->hash('Cedar!Ridge72*Atlas');
        self::assertTrue($policy->verify('Cedar!Ridge72*Atlas', $hash));
        self::assertFalse($policy->verify('Wrong!Ridge72*Atlas', $hash));
        self::assertTrue($policy->timingSafeVerify($hash, 'Cedar!Ridge72*Atlas'));
        self::assertFalse($policy->timingSafeVerify(null, 'Cedar!Ridge72*Atlas'));
        self::assertFalse($policy->needsRehash($hash));
    }

    public function testPasswordBreachCheckUsesKAnonymityRangeApi(): void
    {
        $password = 'Cedar!Ridge72*Atlas';
        $sha1 = strtoupper(sha1($password));
        $prefix = substr($sha1, 0, 5);
        $suffix = substr($sha1, 5);

        config(['grupizo.passwords.pwned_enabled' => true]);

        Http::fake([
            'https://api.pwnedpasswords.com/range/' . $prefix => Http::response(
                "00000000000000000000000000000000000:2\r\n{$suffix}:42\r\n",
                200
            ),
            'https://api.pwnedpasswords.com/range/*' => Http::response(
                "00000000000000000000000000000000000:1\r\n",
                200
            ),
        ]);

        $checker = app(PasswordBreachCheck::class);
        self::assertSame(42, $checker->exposureCount($password));
        self::assertSame(0, $checker->exposureCount('Another!Unique88#Pass'));
    }

    public function testCaptchaServiceVerifiesTurnstileAndRecaptchaModes(): void
    {
        $captcha = app(CaptchaService::class);

        // Local disabled mode passes automatically outside production.
        config([
            'app.env' => 'testing',
            'grupizo.captcha.provider' => 'turnstile',
            'grupizo.captcha.turnstile_enabled' => false,
        ]);
        self::assertStringContainsString('captcha-note', $captcha->renderAuth('login'));
        self::assertTrue($captcha->verifyAuthDetailed([], 'login')['valid']);

        // Enabled Turnstile verifies action and hostname.
        config([
            'grupizo.captcha.provider' => 'turnstile',
            'grupizo.captcha.turnstile_enabled' => true,
            'grupizo.captcha.turnstile_site_key' => 'site-key',
            'grupizo.captcha.turnstile_secret_key' => 'secret-key',
            'grupizo.captcha.turnstile_expected_hostname' => 'painel.grupizo.test',
        ]);

        Http::fake([
            'https://challenges.cloudflare.com/turnstile/v0/siteverify' => Http::response([
                'success' => true,
                'action' => 'login',
                'hostname' => 'painel.grupizo.test',
            ], 200),
            'https://www.google.com/recaptcha/api/siteverify' => Http::response([
                'success' => true,
                'hostname' => 'painel.grupizo.test',
                'challenge_ts' => '2026-11-18T00:00:00Z',
            ], 200),
        ]);

        self::assertStringContainsString('cf-turnstile', $captcha->renderAuth('login'));
        self::assertFalse($captcha->verifyAuthDetailed(['turnstile_token' => ''], 'login')['valid']);
        $turnstileOk = $captcha->verifyAuthDetailed(['turnstile_token' => 'tok-123'], 'login', '203.0.113.5');
        self::assertTrue($turnstileOk['valid']);
        self::assertSame('cloudflare_turnstile', $captcha->authAuditContext($turnstileOk, 'login')['provider']);

        // Google reCAPTCHA v2 mode.
        config([
            'grupizo.captcha.provider' => 'google',
            'grupizo.captcha.recaptcha_enabled' => true,
            'grupizo.captcha.recaptcha_site_key' => 'g-site',
            'grupizo.captcha.recaptcha_secret_key' => 'g-secret',
            'grupizo.captcha.recaptcha_expected_hostname' => 'painel.grupizo.test',
        ]);

        self::assertStringContainsString('g-recaptcha', $captcha->renderAuth('login'));
        $googleOk = $captcha->verifyAuthDetailed(['g-recaptcha-response' => 'g-tok'], 'login', '203.0.113.5');
        self::assertTrue($googleOk['valid']);
        self::assertSame('google_recaptcha_v2', $captcha->authAuditContext($googleOk, 'login')['provider']);
    }

    public function testAuditLoggerRedactsSecretsAndResolvesOrganization(): void
    {
        $user = User::factory()->create();
        $organizationId = (int) DB::table('organizations')->insertGetId([
            'owner_user_id' => $user->id,
            'name' => 'Empresa Auditoria',
            'admin_email' => $user->email,
        ]);
        $clientId = (int) DB::table('clients')->insertGetId([
            'user_id' => $user->id,
            'name' => 'Cliente Auditado',
        ]);

        $request = Request::create('/login', 'POST', [], [], [], [
            'REMOTE_ADDR' => '198.51.100.77',
            'HTTP_USER_AGENT' => 'AuditTestAgent/1.0',
            'HTTP_X_REQUEST_ID' => 'req_test_audit_123',
        ]);

        $audit = app(AuditLogger::class);
        $audit->recordStrict('login_failed', $user->id, [
            'client_id' => $clientId,
            'password' => 'super-secret-value',
            'api_token' => 'bearer-xyz',
            'reason' => 'invalid_credentials',
        ], $request);

        $row = DB::table('security_audit_log')->where('event_name', 'login_failed')->first();
        self::assertNotNull($row);
        self::assertSame($organizationId, (int) $row->organization_id);
        self::assertSame('access', $row->event_category);
        self::assertSame('req_test_audit_123', $row->request_id);

        /** @var array<string, mixed> $decoded */
        $decoded = json_decode((string) $row->context_json, true, 512, JSON_THROW_ON_ERROR);
        self::assertSame('[PROTEGIDO]', $decoded['password']);
        self::assertSame('[PROTEGIDO]', $decoded['api_token']);
        self::assertSame('invalid_credentials', $decoded['reason']);

        self::assertSame('failure', AuditCatalog::statusFor('login_failed'));
        self::assertSame('warning', AuditCatalog::statusFor('session_revoked'));
        self::assertSame('success', AuditCatalog::statusFor('login_succeeded'));
        self::assertSame('Tentativa de login recusada', AuditCatalog::label('login_failed'));
        self::assertArrayHasKey('security', AuditCatalog::categories());

        $fingerprint = app(RequestFingerprint::class);
        self::assertSame('198.51.100.77', $fingerprint->ip($request));
        self::assertFalse($fingerprint->isHttps($request));
    }
}
