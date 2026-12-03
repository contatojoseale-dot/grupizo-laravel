<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Domain\Accounts\AccountService;
use App\Domain\Auth\TwoFactorService;
use App\Domain\Auth\UserAccountTokens;
use App\Domain\Security\PasswordPolicy;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

final class PasswordRecoveryWithoutSmtpTest extends TestCase
{
    use RefreshDatabase;

    private const PASSWORD = 'Maple!Harbor84*Orbit';

    public function testSelfServiceRequiresBothCodesAndInvalidatesExistingSessions(): void
    {
        Mail::fake();
        $user = User::factory()->create();
        $twoFactor = app(TwoFactorService::class);
        $secret = 'JBSWY3DPEHPK3PXP';
        $step = TwoFactorService::currentStep();
        $codes = $twoFactor->enable($user->id, $secret, $step - 1);
        $version = $user->fresh()->session_version;
        $payload = [
            'email' => $user->email,
            'authenticator_code' => TwoFactorService::codeAt($secret, $step),
            'recovery_code' => 'invalid',
            'password' => self::PASSWORD,
            'password_confirmation' => self::PASSWORD,
        ];

        $this->get('/reset-password/codes')->assertOk()->assertSee('name="recovery_code"', false);
        $this->post('/reset-password/codes', $payload)->assertOk();
        self::assertSame($version, $user->fresh()->session_version);
        self::assertSame(10, $twoFactor->remainingRecoveryCodes($user->id));

        $payload['recovery_code'] = $codes[0];
        $correctAuthenticatorCode = $payload['authenticator_code'];
        $wrongCode = '000000';
        for ($candidate = 0; TwoFactorService::matchStep($secret, $wrongCode, null) !== null; $candidate++) {
            $wrongCode = sprintf('%06d', $candidate + 1);
        }
        $payload['authenticator_code'] = $wrongCode;
        $this->post('/reset-password/codes', $payload)->assertOk()->assertSee(__('password-recovery.invalid_codes'));
        self::assertSame(10, $twoFactor->remainingRecoveryCodes($user->id));
        $payload['authenticator_code'] = $correctAuthenticatorCode;

        $this->post('/reset-password/codes', $payload)->assertRedirect(route('login'));
        $recovered = $user->fresh();
        self::assertTrue($twoFactor->isEnabled($recovered));
        self::assertSame(9, $twoFactor->remainingRecoveryCodes($user->id));
        self::assertSame($version + 1, $recovered->session_version);
        self::assertTrue(password_verify(self::PASSWORD, $recovered->password_hash));

        $this->post('/reset-password/codes', $payload)->assertOk();
        self::assertSame($version + 1, $user->fresh()->session_version);
        Mail::assertNothingOutgoing();
    }

    public function testConsoleIssuesLinkWithoutSmtp(): void
    {
        Mail::fake();
        $user = User::factory()->create();

        $this->artisan('grupizo:password-reset-link', ['email' => $user->email])
            ->expectsOutputToContain('/reset-password?selector=')
            ->assertSuccessful();
        $this->assertDatabaseHas('password_resets', ['user_id' => $user->id, 'used_at' => null]);
        Mail::assertNothingOutgoing();
    }

    public function testOnlyOwnerCanIssueLinkForAnActiveGuestInTheirOrganization(): void
    {
        Mail::fake();
        $accounts = app(AccountService::class);
        $owner = User::factory()->create(['password_hash' => app(PasswordPolicy::class)->hash('Cedar!Ridge72*Atlas')]);
        $otherOwner = User::factory()->create();
        $organization = $accounts->ensureForUser($owner)->organizationId;
        $otherOrganization = $accounts->ensureForUser($otherOwner)->organizationId;
        $memberId = $this->invite($owner, $organization, 'guest@example.test', true);
        $outsideId = $this->invite($otherOwner, $otherOrganization, 'outside@example.test', true);
        $pendingId = $this->invite($owner, $organization, 'pending@example.test', false);
        $guest = User::query()->where('email', 'guest@example.test')->firstOrFail();

        $this->post('/login', ['email' => $guest->email, 'password' => 'Cedar!Ridge72*Atlas'])->assertRedirect(route('dashboard'));
        $this->post('/settings/team', ['action' => 'reset_password', 'member_id' => $memberId])->assertForbidden();
        $this->post('/logout');
        $this->post('/login', ['email' => $owner->email, 'password' => 'Cedar!Ridge72*Atlas'])->assertRedirect(route('dashboard'));
        foreach ([$outsideId, $pendingId] as $id) {
            $this->post('/settings/team', ['action' => 'reset_password', 'member_id' => $id])
                ->assertSessionHas('settings_error');
        }
        $this->assertDatabaseCount('password_resets', 0);

        $this->post('/settings/team', ['action' => 'reset_password', 'member_id' => $memberId])
            ->assertRedirect(route('settings.team'));
        $page = $this->get('/settings/team')->assertOk()->assertHeader('Cache-Control', 'no-store, private');
        self::assertSame(1, preg_match('/selector=([a-f0-9]{18})#token=([a-f0-9]{64})/', (string) $page->getContent(), $parts));
        $this->get('/settings/team')->assertDontSee($parts[2]);
        $storedHash = DB::table('password_resets')->where('selector', $parts[1])->value('token_hash');
        self::assertNotSame(hash('sha256', $parts[2]), $storedHash);


        $this->post('/logout');
        $this->get('/reset-password?selector=' . $parts[1])->assertOk()->assertSee('data-password-reset-link', false);
        $this->post('/reset-password/link', ['selector' => $parts[1], 'token' => $parts[2]])
            ->assertRedirect(route('password.reset'));
        $this->post('/reset-password', ['password' => self::PASSWORD, 'password_confirmation' => self::PASSWORD])
            ->assertRedirect(route('login'));
        self::assertTrue(password_verify(self::PASSWORD, $guest->fresh()->password_hash));

        $this->post('/reset-password/link', ['selector' => $parts[1], 'token' => $parts[2]])
            ->assertRedirect(route('password.reset'));
        $this->post('/reset-password', ['password' => 'Birch!Harbor84*Orbit', 'password_confirmation' => 'Birch!Harbor84*Orbit'])
            ->assertOk()->assertSee(__('auth.reset.invalid_link'));
        Mail::assertNothingOutgoing();
    }

    public function testDisablingGuestInvalidatesTheirOutstandingResetLink(): void
    {
        $accounts = app(AccountService::class);
        $owner = User::factory()->create();
        $organization = $accounts->ensureForUser($owner)->organizationId;
        $memberId = $this->invite($owner, $organization, 'disabled@example.test', true);
        $guest = User::query()->where('email', 'disabled@example.test')->firstOrFail();
        $tokens = app(UserAccountTokens::class);
        $link = $tokens->createPasswordReset($guest->id, $memberId, $owner->id);

        $accounts->setMemberStatus($memberId, $organization, 'disabled');
        self::assertNull($tokens->resetPassword($link['selector'], $link['token'], self::PASSWORD));
        $accounts->setMemberStatus($memberId, $organization, 'active');
        self::assertNull($tokens->resetPassword($link['selector'], $link['token'], self::PASSWORD));
        self::assertTrue(password_verify('Cedar!Ridge72*Atlas', $guest->fresh()->password_hash));
    }

    public function testOwnerCannotResetGuestWithAnotherOrganizationMembership(): void
    {
        $accounts = app(AccountService::class);
        $owner = User::factory()->create();
        $otherOwner = User::factory()->create();
        $organization = $accounts->ensureForUser($owner)->organizationId;
        $otherOrganization = $accounts->ensureForUser($otherOwner)->organizationId;
        $memberId = $this->invite($owner, $organization, 'shared@example.test', true);
        $guest = User::query()->where('email', 'shared@example.test')->firstOrFail();
        $additionalMembership = (array) DB::table('organization_members')->where('id', $memberId)->first();
        unset($additionalMembership['id']);
        $additionalMembership['organization_id'] = $otherOrganization;
        $additionalMembership['invited_by'] = $otherOwner->id;
        DB::table('organization_members')->insert($additionalMembership);

        $this->expectException(ValidationException::class);
        app(UserAccountTokens::class)->createPasswordReset($guest->id, $memberId, $owner->id);
    }

    public function testAnExpiredAdministrativeLinkCannotResetTheAccount(): void
    {
        if (DB::connection()->getDriverName() === 'pgsql') {
            DB::statement("SET LOCAL TIME ZONE 'America/Sao_Paulo'");
        }
        $user = User::factory()->create();
        $tokens = app(UserAccountTokens::class);
        $link = $tokens->createPasswordReset($user->id, validForSeconds: -1);
        self::assertNull($tokens->resetPassword($link['selector'], $link['token'], self::PASSWORD));
        self::assertSame($user->session_version, $user->fresh()->session_version);
    }

    public function testRecoveryAttemptsAreLimitedForTheSameAccount(): void
    {
        $payload = [
            'email' => 'unknown@example.test',
            'authenticator_code' => '123456',
            'recovery_code' => 'abcde-fghij',
            'password' => self::PASSWORD,
            'password_confirmation' => self::PASSWORD,
        ];

        for ($attempt = 0; $attempt < 5; $attempt++) {
            $this->post('/reset-password/codes', $payload)->assertOk()->assertSee(__('password-recovery.invalid_codes'));
        }
        $this->post('/reset-password/codes', $payload)->assertTooManyRequests();
    }

    private function invite(User $owner, int $organization, string $email, bool $accept): int
    {
        $accounts = app(AccountService::class);
        $invite = $accounts->inviteMember($organization, $owner->id, 'Test Guest', $email, true, []);
        if ($accept) {
            $accounts->acceptInvite($invite['member_id'], $invite['token'], 'Cedar!Ridge72*Atlas');
        }

        return $invite['member_id'];
    }
}
