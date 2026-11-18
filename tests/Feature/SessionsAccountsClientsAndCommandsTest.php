<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Domain\Accounts\AccountService;
use App\Domain\Accounts\InstallationAdministration;
use App\Domain\Accounts\InstallationPolicy;
use App\Domain\Auth\LoginThrottle;
use App\Domain\Auth\TwoFactorService;
use App\Domain\Auth\UserAccountTokens;
use App\Domain\Auth\UserSessionService;
use App\Domain\Clients\ClientContext;
use App\Domain\Clients\ClientOnboarding;
use App\Domain\Clients\ClientService;
use App\Domain\Security\PasswordPolicy;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Session\ArraySessionHandler;
use Illuminate\Session\Store;
use Illuminate\Support\Facades\DB;
use LogicException;
use Tests\TestCase;

final class SessionsAccountsClientsAndCommandsTest extends TestCase
{
    use RefreshDatabase;

    public function testCreateOwnerAndDisableTwoFactorArtisanCommands(): void
    {
        config([
            'grupizo.installation_owner' => [
                'email' => 'dono@grupizo.test',
                'password' => 'fraca',
                'name' => 'Dono Inicial',
            ],
        ]);
        $this->artisan('grupizo:create-owner')->assertExitCode(1);

        config([
            'grupizo.installation_owner' => [
                'email' => 'dono@grupizo.test',
                'password' => 'Cedar!Ridge72*Atlas',
                'name' => 'José Alexandre',
            ],
        ]);
        $this->artisan('grupizo:create-owner')
            ->expectsOutputToContain('Installation owner created:')
            ->assertExitCode(0);

        // Cannot bootstrap twice.
        $this->artisan('grupizo:create-owner')->assertExitCode(1);

        $owner = User::query()->where('email', 'dono@grupizo.test')->first();
        self::assertInstanceOf(User::class, $owner);
        self::assertNotNull($owner->email_verified_at);

        $admin = app(InstallationAdministration::class);
        self::assertTrue($admin->isAdministrator($owner->id));
        self::assertFalse($admin->isAdministrator($owner->id + 999));

        self::assertTrue(InstallationPolicy::allows('clients'));
        self::assertFalse(InstallationPolicy::commercialEnabled());
        self::assertFalse(InstallationPolicy::publicRegistrationEnabled());
        self::assertSame('self_hosted', InstallationPolicy::catalog()['code']);

        // Disable 2FA CLI checks.
        $this->artisan('grupizo:disable-two-factor', ['email' => 'inexistente@grupizo.test'])
            ->assertExitCode(1);

        $this->artisan('grupizo:disable-two-factor', ['email' => 'dono@grupizo.test'])
            ->expectsOutputToContain('já está desativada')
            ->assertExitCode(0);

        $twoFactor = app(TwoFactorService::class);
        $secret = TwoFactorService::generateSecret();
        $twoFactor->enable($owner->id, $secret, TwoFactorService::currentStep() - 2);

        $throttle = app(LoginThrottle::class);
        $ipReq = Request::create('/login', 'POST', [], [], [], ['REMOTE_ADDR' => '203.0.113.88']);
        for ($i = 0; $i < 20; $i++) {
            $throttle->failure('login', 'dono@grupizo.test', Request::create('/login', 'POST', [], [], [], ['REMOTE_ADDR' => '192.0.2.' . ($i + 1)]));
        }
        self::assertGreaterThan(0, $throttle->blockedFor('login', 'dono@grupizo.test', $ipReq));

        $this->artisan('grupizo:disable-two-factor', ['email' => 'DONO@grupizo.test'])
            ->expectsOutputToContain('Verificação em duas etapas desativada.')
            ->assertExitCode(0);

        $reloaded = $owner->fresh();
        self::assertInstanceOf(User::class, $reloaded);
        self::assertFalse($twoFactor->isEnabled($reloaded));
        self::assertSame(0, $throttle->blockedFor('login', 'dono@grupizo.test', $ipReq));
        self::assertTrue(
            DB::table('security_audit_log')
                ->where('event_name', 'account_two_factor_disabled')
                ->where('user_id', $owner->id)
                ->exists()
        );
    }

    public function testUserSessionServiceTracksListsAndRevokesSessions(): void
    {
        $user = User::factory()->create();
        $service = app(UserSessionService::class);

        $makeRequest = static function (string $sessionId, string $ua): Request {
            $request = Request::create('/dashboard', 'GET', [], [], [], [
                'REMOTE_ADDR' => '127.0.0.1',
                'HTTP_USER_AGENT' => $ua,
            ]);
            $store = new Store('grupizo_session', new ArraySessionHandler(120), $sessionId);
            $store->start();
            $request->setLaravelSession($store);

            return $request;
        };

        $reqA = $makeRequest(str_repeat('a', 40), 'Mozilla/5.0 (Windows NT 10.0) Chrome/131.0');
        $reqB = $makeRequest(str_repeat('b', 40), 'Mozilla/5.0 (iPhone; CPU iPhone OS 18_0) Mobile Safari/605.1');

        $service->registerCurrent($user->id, $reqA);
        $service->registerCurrent($user->id, $reqB);

        $sessions = $service->activeForUser($user->id, $reqB);
        self::assertCount(2, $sessions);
        self::assertTrue($sessions[0]['is_current']);
        self::assertTrue($sessions[0]['device_mobile']);
        self::assertFalse($sessions[1]['is_current']);

        // Revoke Browser A individually from Browser B.
        $revoked = $service->revokeById($user->id, $sessions[1]['id'], $reqB);
        self::assertTrue($revoked['revoked']);
        self::assertFalse($revoked['current']);
        self::assertFalse($service->validateCurrent($user->id, $reqA));
        self::assertTrue($service->validateCurrent($user->id, $reqB));
        self::assertCount(1, $service->activeForUser($user->id, $reqB));

        // Register a 3rd browser and revoke others from Browser B.
        $reqC = $makeRequest(str_repeat('c', 40), 'Mozilla/5.0 (X11; Linux x86_64) Firefox/132.0');
        $service->registerCurrent($user->id, $reqC);
        self::assertSame(1, $service->revokeOthers($user->id, $reqB));
        self::assertFalse($service->validateCurrent($user->id, $reqC));

        // Revoke current session.
        $service->revokeCurrent($user->id, $reqB);
        self::assertFalse($service->validateCurrent($user->id, $reqB));
    }

    public function testOrganizationTeamInvitationClientScopingAndIsolation(): void
    {
        $accounts = app(AccountService::class);
        $clients = app(ClientService::class);
        $context = app(ClientContext::class);

        $owner = User::factory()->create(['email' => 'owner@test.local', 'first_name' => 'Owner', 'last_name' => 'Test']);
        $ownerCtx = $accounts->ensureForUser($owner);
        self::assertTrue($ownerCtx->isOwner());
        self::assertTrue($ownerCtx->hasFullClientAccess());

        $clientA = $clients->create($owner->id, 'Cliente A');
        $clientB = $clients->create($owner->id, 'Cliente B');
        $clientC = $clients->create($owner->id, 'Cliente C');

        // Invite Ana restricted to Cliente A and Cliente B only.
        $invite = $accounts->inviteMember(
            $ownerCtx->organizationId,
            $owner->id,
            'Ana Teste',
            'ana@test.local',
            false,
            [$clientA, $clientB]
        );

        $foundInvite = $accounts->findInvite($invite['selector'], $invite['token']);
        self::assertNotNull($foundInvite);
        self::assertSame('Ana Teste', $foundInvite['invited_name']);

        $memberUserId = $accounts->acceptInvite($invite['member_id'], $invite['token'], 'Cedar!Ridge72*Atlas');
        $memberNames = array_column($clients->allForUser($memberUserId), 'name');
        self::assertSame(['Cliente A', 'Cliente B'], $memberNames);
        self::assertNull($clients->findAccessible($clientC, $memberUserId));

        // Member cannot select Cliente C in ClientContext.
        $sessionReq = Request::create('/dashboard', 'GET');
        $store = new Store('grupizo_session', new ArraySessionHandler(120), str_repeat('d', 40));
        $store->start();
        $sessionReq->setLaravelSession($store);

        self::assertNull($context->select($memberUserId, $clientC, $sessionReq));
        $selectedA = $context->select($memberUserId, $clientA, $sessionReq);
        self::assertNotNull($selectedA);
        self::assertSame('Cliente A', $context->current($memberUserId, $sessionReq)['name'] ?? null);

        // Non-owner cannot create, rename, or delete clients.
        try {
            $clients->create($memberUserId, 'Proibido');
            self::fail('Expected member client creation to be denied.');
        } catch (LogicException $e) {
            self::assertStringContainsString('proprietário', $e->getMessage());
        }

        // Cross-tenant client ID cannot be attached to this organization's invite.
        $otherOwner = User::factory()->create(['email' => 'other@test.local']);
        $accounts->ensureForUser($otherOwner);
        $foreignClient = $clients->create($otherOwner->id, 'Cliente Externo');
        try {
            $accounts->inviteMember(
                $ownerCtx->organizationId,
                $owner->id,
                'Intruso',
                'intruso@test.local',
                false,
                [$foreignClient]
            );
            self::fail('Expected foreign client assignment to be rejected.');
        } catch (LogicException $e) {
            self::assertStringContainsString('não pertence', $e->getMessage());
        }

        // Upgrade Ana to all_clients = true.
        $accounts->updateMember($invite['member_id'], $ownerCtx->organizationId, 'Ana Atualizada', true, []);
        self::assertSame(['Cliente A', 'Cliente B', 'Cliente C'], array_column($clients->allForUser($memberUserId), 'name'));

        // Disable Ana: client access immediately becomes empty and session_version increments.
        $versionBefore = (int) DB::table('users')->where('id', $memberUserId)->value('session_version');
        $accounts->setMemberStatus($invite['member_id'], $ownerCtx->organizationId, 'disabled');
        self::assertSame([], $clients->allForUser($memberUserId));
        self::assertSame($versionBefore + 1, (int) DB::table('users')->where('id', $memberUserId)->value('session_version'));

        // Pending invite renew, revoke, and remove lifecycle.
        $pending = $accounts->inviteMember($ownerCtx->organizationId, $owner->id, 'Bruno', 'bruno@test.local', true, []);
        $renewed = $accounts->renewInvite($pending['member_id'], $ownerCtx->organizationId);
        self::assertNull($accounts->findInvite($pending['selector'], $pending['token']));
        self::assertNotNull($accounts->findInvite($renewed['selector'], $renewed['token']));

        $accounts->revokeInvite($pending['member_id'], $ownerCtx->organizationId);
        self::assertNull($accounts->findInvite($renewed['selector'], $renewed['token']));

        $accounts->removeMember($pending['member_id'], $ownerCtx->organizationId);
        self::assertCount(2, $accounts->members($ownerCtx->organizationId));

        // Client update, delete, and onboarding checks.
        self::assertTrue($clients->updateOwned($clientC, $owner->id, 'Cliente C Renomeado'));
        self::assertFalse($clients->updateOwned($clientC, $owner->id, 'Cliente C Renomeado'));
        self::assertSame('step1', ClientOnboarding::forClient($clientA)['hero']);
        self::assertSame('complete', ClientOnboarding::fromCounts(1, 1, 1)['hero']);
        self::assertTrue($clients->deleteOwned($clientC, $owner->id));
    }

    public function testEmailVerificationAndPasswordResetTokensAreSingleUse(): void
    {
        $tokens = app(UserAccountTokens::class);
        $passwords = app(PasswordPolicy::class);

        $unverified = User::factory()->unverified()->create(['email' => 'novo@test.local']);
        $verification = $tokens->createEmailVerification($unverified->id);

        self::assertSame($unverified->id, $tokens->confirmEmail($verification['selector'], $verification['token']));
        self::assertNull($tokens->confirmEmail($verification['selector'], $verification['token']));
        self::assertNotNull($unverified->fresh()?->email_verified_at);

        $firstReset = $tokens->createPasswordReset($unverified->id);
        $secondReset = $tokens->createPasswordReset($unverified->id);

        // First reset was invalidated when second was issued.
        self::assertNull($tokens->resetPassword($firstReset['selector'], $firstReset['token'], 'Cedar!Ridge72*Atlas'));
        self::assertSame(
            $unverified->id,
            $tokens->resetPassword($secondReset['selector'], $secondReset['token'], 'Cedar!Ridge72*Atlas')
        );
        self::assertNull($tokens->resetPassword($secondReset['selector'], $secondReset['token'], 'Cedar!Ridge72*Atlas'));

        $updated = $unverified->fresh();
        self::assertInstanceOf(User::class, $updated);
        self::assertTrue($passwords->verify('Cedar!Ridge72*Atlas', (string) $updated->password_hash));
        self::assertSame(2, $updated->session_version);
    }
}
