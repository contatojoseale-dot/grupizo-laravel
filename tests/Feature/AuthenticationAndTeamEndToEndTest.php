<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Domain\Auth\AuthenticatedSessionService;
use App\Domain\Auth\TwoFactorService;
use App\Domain\Auth\UserAccountTokens;
use App\Domain\Clients\ClientContext;
use App\Domain\Security\PasswordPolicy;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

final class AuthenticationAndTeamEndToEndTest extends TestCase
{
    use RefreshDatabase;

    public function testOwnerBootstrapTwoFactorSignInTeamInviteAndSingleClientRestriction(): void
    {
        // 1. Bootstrap installation owner via CLI command.
        config([
            'grupizo.installation_owner' => [
                'email' => 'dono@grupizo.test',
                'password' => 'Cedar!Ridge72*Atlas',
                'name' => 'José Alexandre',
            ],
        ]);
        $this->artisan('grupizo:create-owner')->assertExitCode(0);

        // 2. Owner signs in via /login and enables 2FA in /settings/security.
        $this->get('/login')->assertOk()->assertSee(__('auth.login.heading'));

        $badLogin = $this->post('/login', [
            'email' => 'dono@grupizo.test',
            'password' => 'Wrong!Pass99*Atlas',
        ]);
        $badLogin->assertOk()->assertSee(__('auth.login.invalid_credentials'));

        $loginResp = $this->post('/login', [
            'email' => 'dono@grupizo.test',
            'password' => 'Cedar!Ridge72*Atlas',
        ]);
        $loginResp->assertRedirect(route('dashboard'));
        $this->assertAuthenticated();

        // Start TOTP setup.
        $this->post('/settings/security', ['action' => 'totp_start'])
            ->assertRedirect(route('settings.security') . '#two-factor');

        $securitySetupPage = $this->get('/settings/security');
        $securitySetupPage->assertOk()->assertSee('<svg', false);

        /** @var array{secret: string, expires: int} $setupState */
        $setupState = session('totp_setup');
        $totpSecret = $setupState['secret'];
        $setupCode = TwoFactorService::codeAt($totpSecret, TwoFactorService::currentStep() - 1);

        $this->post('/settings/security', [
            'action' => 'totp_confirm',
            'code' => $setupCode,
            'current_password' => 'Cedar!Ridge72*Atlas',
        ])->assertRedirect(route('settings.security') . '#two-factor');

        $codesPage = $this->get('/settings/security');
        $codesPage->assertOk()->assertSee(__('settings.security.two_factor_on'));
        preg_match_all('/<li><code>([a-z2-7]{5}-[a-z2-7]{5})<\/code><\/li>/', $codesPage->getContent(), $codeMatches);
        $recoveryCodes = $codeMatches[1];
        self::assertCount(10, $recoveryCodes);

        // Owner logs out and signs back in through the 2FA step.
        $this->post('/logout')->assertRedirect(route('login'));
        $this->assertGuest();

        $step1 = $this->post('/login', [
            'email' => 'dono@grupizo.test',
            'password' => 'Cedar!Ridge72*Atlas',
        ]);
        $step1->assertRedirect(route('login.two-factor'));
        $this->assertGuest();

        // Verify the VPS CLI recovery command is displayed in "Não tenho o código".
        $twoFactorPage = $this->get('/login/two-factor');
        $twoFactorPage->assertOk()->assertSee(
            'docker compose -f compose.vps.yaml exec app php artisan grupizo:disable-two-factor dono@grupizo.test'
        );

        // Reject invalid 2FA code, then accept valid current step code + remember browser.
        $this->post('/login/two-factor', ['code' => '000000'])->assertOk();

        $validLiveCode = TwoFactorService::codeAt($totpSecret, TwoFactorService::currentStep());
        $step2 = $this->post('/login/two-factor', [
            'code' => $validLiveCode,
            'remember' => '1',
        ]);
        $step2->assertRedirect(route('dashboard'));
        $step2->assertCookie(TwoFactorService::TRUST_COOKIE);
        $this->assertAuthenticated();

        // 3. Owner creates two clients and renames the second one.
        $this->post('/client-context', [
            'action' => 'create',
            'client_name' => 'Cliente Alfa',
            'return_to' => '/dashboard',
        ])->assertRedirect('/dashboard');

        $this->post('/client-context', [
            'action' => 'create',
            'client_name' => 'Cliente Beta',
            'return_to' => '/dashboard',
        ])->assertRedirect('/dashboard');

        $clientAlfaId = (int) DB::table('clients')->where('name', 'Cliente Alfa')->value('id');
        $clientBetaId = (int) DB::table('clients')->where('name', 'Cliente Beta')->value('id');

        $this->post('/client-context', [
            'action' => 'update',
            'client_id' => $clientBetaId,
            'client_name' => 'Cliente Beta VIP',
            'return_to' => '/dashboard',
        ])->assertRedirect('/dashboard');

        // 4. Owner invites a team member scoped strictly to Cliente Alfa.
        $this->get('/settings/team')->assertOk();

        $this->post('/settings/team', [
            'action' => 'invite',
            'name' => 'Mariana Equipe',
            'email' => 'mariana@grupizo.test',
            'access_scope' => 'specific',
            'client_ids' => [$clientAlfaId],
        ])->assertRedirect(route('settings.team'));

        $teamPageWithLink = $this->get('/settings/team');
        $teamPageWithLink->assertOk()->assertSee('data-invitation-link', false);
        preg_match('/selector=([a-f0-9]{18})#token=([a-f0-9]{64})/', $teamPageWithLink->getContent(), $inviteMatch);
        self::assertCount(3, $inviteMatch);
        [, $inviteSelector, $inviteToken] = $inviteMatch;

        // Log out owner so Mariana can accept the invite and sign in.
        $this->post('/logout')->assertRedirect(route('login'));

        // Preview invite (as invitation-link.js does) and verify no-referrer header.
        $previewResp = $this->post('/accept-invite', [
            'selector' => $inviteSelector,
            'token' => $inviteToken,
            'invite_preview' => '1',
        ]);
        $previewResp->assertOk()
            ->assertHeader('Referrer-Policy', 'no-referrer')
            ->assertSee('Mariana Equipe');

        // Accept invite with strong password.
        $acceptResp = $this->post('/accept-invite', [
            'selector' => $inviteSelector,
            'token' => $inviteToken,
            'password' => 'Maple!Harbor84*Orbit',
            'password_confirmation' => 'Maple!Harbor84*Orbit',
        ]);
        $acceptResp->assertRedirect(route('login'))
            ->assertHeader('Referrer-Policy', 'no-referrer');

        // 5. Mariana signs in and only sees & accesses Cliente Alfa.
        $this->post('/login', [
            'email' => 'mariana@grupizo.test',
            'password' => 'Maple!Harbor84*Orbit',
        ])->assertRedirect(route('dashboard'));

        $memberDashboard = $this->get('/dashboard');
        $memberDashboard->assertOk()
            ->assertSee('Cliente Alfa')
            ->assertDontSee('Cliente Beta VIP')
            ->assertDontSee(__('sidebar.navigation.blacklist'));

        // Access denied: Mariana cannot select Cliente Beta VIP.
        $this->post('/client-context', [
            'action' => 'select',
            'client_id' => $clientBetaId,
            'return_to' => '/dashboard',
        ])->assertRedirect('/dashboard');
        self::assertSame($clientAlfaId, session(ClientContext::SESSION_KEY));

        // Access denied: Mariana cannot create or delete clients.
        $this->post('/client-context', [
            'action' => 'create',
            'client_name' => 'Cliente Invasor',
            'return_to' => '/dashboard',
        ])->assertRedirect('/dashboard');
        self::assertFalse(DB::table('clients')->where('name', 'Cliente Invasor')->exists());

        $this->post('/client-context', [
            'action' => 'delete',
            'client_id' => $clientAlfaId,
            'return_to' => '/dashboard',
        ])->assertRedirect('/dashboard');
        self::assertTrue(DB::table('clients')->where('id', $clientAlfaId)->exists());

        // Access denied: Mariana gets HTTP 403 on owner-only /settings/team.
        $this->get('/settings/team')->assertForbidden()->assertSee(__('public.forbidden.title'));
        $this->post('/settings/team', ['action' => 'invite'])->assertForbidden();

        // Recovery code sign-in check for owner: log out Mariana, sign in owner with a recovery code.
        $this->post('/logout')->assertRedirect(route('login'));
        $this->post('/login', [
            'email' => 'dono@grupizo.test',
            'password' => 'Cedar!Ridge72*Atlas',
        ])->assertRedirect(route('login.two-factor'));

        $this->post('/login/two-factor', [
            'code' => $recoveryCodes[0],
        ])->assertRedirect(route('dashboard'));
        $this->assertAuthenticated();
    }

    public function testEmailVerificationPasswordResetAndSessionSecurityControls(): void
    {
        Mail::fake();
        $passwords = app(PasswordPolicy::class);
        $tokens = app(UserAccountTokens::class);

        $user = User::factory()->unverified()->create([
            'email' => 'conta@grupizo.test',
            'password_hash' => $passwords->hash('Initial!Stone55*Wave'),
        ]);

        // Unverified account cannot log in.
        $this->post('/login', [
            'email' => 'conta@grupizo.test',
            'password' => 'Initial!Stone55*Wave',
        ])->assertOk()->assertSee(__('auth.login.invalid_credentials'));
        $this->assertGuest();

        // Confirm email via GET /verify-email.
        $verification = $tokens->createEmailVerification($user->id);
        $this->get('/verify-email?selector=' . $verification['selector'] . '&token=' . $verification['token'])
            ->assertRedirect(route('login'));

        // Forgot password -> Reset password scrubbing & completion.
        $this->get('/forgot-password')->assertOk();
        $this->post('/forgot-password', ['email' => 'conta@grupizo.test'])
            ->assertRedirect(route('password.request'));

        $reset = $tokens->createPasswordReset($user->id);
        $scrubRedirect = $this->get('/reset-password?selector=' . $reset['selector'] . '&token=' . $reset['token']);
        $scrubRedirect->assertRedirect(route('password.reset'));

        $this->get('/reset-password')->assertOk()->assertSee(__('auth.reset.submit'));

        $this->post('/reset-password', [
            'password' => 'Recovered!Peak66*Solar',
            'password_confirmation' => 'Recovered!Peak66*Solar',
        ])->assertRedirect(route('login'));

        // Log in with the reset password.
        $this->withHeaders(['User-Agent' => 'BrowserOne/1.0'])->post('/login', [
            'email' => 'conta@grupizo.test',
            'password' => 'Recovered!Peak66*Solar',
        ])->assertRedirect(route('dashboard'));

        // Change password in /settings/security keeps current session alive and bumps session_version.
        $this->withHeaders(['User-Agent' => 'BrowserOne/1.0'])->post('/settings/security', [
            'action' => 'change_password',
            'current_password' => 'Recovered!Peak66*Solar',
            'new_password' => 'Updated!Crest77*Lunar',
            'password_confirmation' => 'Updated!Crest77*Lunar',
        ])->assertRedirect(route('settings.security'));

        $this->withHeaders(['User-Agent' => 'BrowserOne/1.0'])->get('/dashboard')->assertOk();

        // User-Agent fingerprint change invalidates the session immediately.
        $hijackAttempt = $this->withHeaders(['User-Agent' => 'HijackerBrowser/9.9'])->get('/dashboard');
        $hijackAttempt->assertRedirect(route('login'));
        $this->assertGuest();

        // Log in again and disconnect current session from /settings/security.
        $this->post('/login', [
            'email' => 'conta@grupizo.test',
            'password' => 'Updated!Crest77*Lunar',
        ])->assertRedirect(route('dashboard'));

        $currentSessionId = (int) DB::table('user_sessions')
            ->where('user_id', $user->id)
            ->whereNull('revoked_at')
            ->value('id');
        self::assertGreaterThan(0, $currentSessionId);

        $this->post('/settings/security', [
            'action' => 'disconnect_session',
            'session_id' => $currentSessionId,
        ])->assertRedirect(route('login'));
        $this->assertGuest();
    }

    public function testDisablingMemberTerminatesActivePanelAccess(): void
    {
        $passwords = app(PasswordPolicy::class);
        $owner = User::factory()->create([
            'email' => 'chefe@grupizo.test',
            'password_hash' => $passwords->hash('Cedar!Ridge72*Atlas'),
        ]);
        $member = User::factory()->create([
            'email' => 'operador@grupizo.test',
            'password_hash' => $passwords->hash('Maple!Harbor84*Orbit'),
        ]);

        // Set up organization with active member.
        $orgId = (int) DB::table('organizations')->insertGetId([
            'owner_user_id' => $owner->id,
            'name' => 'Empresa Teste',
            'admin_email' => $owner->email,
        ]);
        DB::table('organization_members')->insert([
            [
                'organization_id' => $orgId,
                'user_id' => $owner->id,
                'invited_name' => 'Chefe',
                'email' => $owner->email,
                'role' => 'owner',
                'all_clients' => true,
                'status' => 'active',
                'accepted_at' => gmdate('Y-m-d H:i:s'),
            ],
            [
                'organization_id' => $orgId,
                'user_id' => $member->id,
                'invited_name' => 'Operador',
                'email' => $member->email,
                'role' => 'member',
                'all_clients' => true,
                'status' => 'active',
                'accepted_at' => gmdate('Y-m-d H:i:s'),
            ],
        ]);

        $this->post('/login', [
            'email' => 'operador@grupizo.test',
            'password' => 'Maple!Harbor84*Orbit',
        ])->assertRedirect(route('dashboard'));
        $this->get('/dashboard')->assertOk();

        // Simulate owner disabling member in DB (bumping session_version & setting disabled).
        DB::table('organization_members')
            ->where('user_id', $member->id)
            ->update(['status' => 'disabled']);
        $this->withSession([
            AuthenticatedSessionService::SESSION_META_KEY => session(AuthenticatedSessionService::SESSION_META_KEY),
        ]);

        $denied = $this->get('/dashboard');
        $denied->assertRedirect(route('login'));
        $this->assertGuest();
    }
}
