<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Domain\Accounts\AccountService;
use App\Domain\Auth\TwoFactorService;
use App\Domain\Clients\ClientService;
use App\Domain\Installation\SmtpConnectionTesterInterface;
use App\Domain\Security\PasswordPolicy;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

final class SettingsScreensAndIsolationTest extends TestCase
{
    use RefreshDatabase;

    private string $tempMediaRoot;

    private ?int $currentActorId = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->currentActorId = null;
        $this->tempMediaRoot = storage_path('framework/testing/settings-media-' . bin2hex(random_bytes(6)));
        config(['grupizo.media.storage_root' => $this->tempMediaRoot]);
    }

    private function asUser(User $user): self
    {
        if ($this->currentActorId !== (int) $user->id) {
            $this->flushSession();
            $this->currentActorId = (int) $user->id;
        }

        return $this->actingAs($user);
    }

    protected function tearDown(): void
    {
        if (is_dir($this->tempMediaRoot)) {
            File::deleteDirectory($this->tempMediaRoot);
        }
        parent::tearDown();
    }

    public function testAccountProfilePhotoUploadAndTwoFactorProtectedEmailChange(): void
    {
        $passwords = app(PasswordPolicy::class);
        $twoFactor = app(TwoFactorService::class);
        $accounts = app(AccountService::class);

        $owner = User::factory()->create([
            'email' => 'perfil@grupizo.test',
            'password_hash' => $passwords->hash('Cedar!Ridge72*Atlas'),
            'first_name' => 'Carla',
            'last_name' => 'Silva',
        ]);
        $accounts->ensureForUser($owner);

        $this->post('/login', [
            'email' => 'perfil@grupizo.test',
            'password' => 'Cedar!Ridge72*Atlas',
        ])->assertRedirect(route('dashboard'));

        $this->get('/settings')->assertStatus(303)->assertRedirect(route('settings.account'));
        $this->get('/settings/profile-image')->assertNotFound();

        $pngBytes = (string) base64_decode(
            'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNkYAAAAAYAAjCB0C8AAAAASUVORK5CYII=',
            true
        );
        $avatar = UploadedFile::fake()->createWithContent('avatar.png', $pngBytes);

        // Update name, timezone, phone, and profile image without changing email.
        $this->post('/settings/account', [
            'first_name' => 'Carla Maria',
            'last_name' => 'Souza',
            'email' => 'perfil@grupizo.test',
            'phone' => '+55 (11) 98765-4321',
            'timezone' => 'America/Manaus',
            'profile_image' => $avatar,
        ])->assertRedirect(route('settings.account'));

        $accountPage = $this->get('/settings/account');
        $accountPage->assertOk()
            ->assertSee('Carla Maria')
            ->assertSee('/settings/profile-image?v=', false);

        $imageResp = $this->get('/settings/profile-image?v=1');
        $imageResp->assertOk()->assertHeader('Content-Type', 'image/png');
        $etag = (string) $imageResp->headers->get('ETag');
        $this->withHeaders(['If-None-Match' => $etag])->get('/settings/profile-image?v=1')->assertStatus(304);

        // Enable 2FA and verify email change requires BOTH current password and 2FA code.
        $secret = TwoFactorService::generateSecret();
        $twoFactor->enable($owner->id, $secret, TwoFactorService::currentStep() - 3);
        $this->post('/logout');
        $this->post('/login', ['email' => 'perfil@grupizo.test', 'password' => 'Cedar!Ridge72*Atlas']);
        $this->post('/login/two-factor', ['code' => TwoFactorService::codeAt($secret, TwoFactorService::currentStep() - 1)]);

        // Changing email without password or 2FA code fails.
        $this->post('/settings/account', [
            'first_name' => 'Carla Maria',
            'last_name' => 'Souza',
            'email' => 'novo-perfil@grupizo.test',
            'timezone' => 'America/Manaus',
            'current_password' => 'Cedar!Ridge72*Atlas',
            'code' => '000000',
        ])->assertRedirect(route('settings.account'));
        self::assertSame('perfil@grupizo.test', User::query()->whereKey($owner->id)->value('email'));

        // Valid password + valid live TOTP step succeeds and keeps current session active.
        $this->post('/settings/account', [
            'first_name' => 'Carla Maria',
            'last_name' => 'Souza',
            'email' => 'novo-perfil@grupizo.test',
            'timezone' => 'America/Manaus',
            'current_password' => 'Cedar!Ridge72*Atlas',
            'code' => TwoFactorService::codeAt($secret, TwoFactorService::currentStep()),
        ])->assertRedirect(route('settings.account'));

        self::assertSame('novo-perfil@grupizo.test', User::query()->whereKey($owner->id)->value('email'));
        $this->get('/dashboard')->assertOk();
    }

    public function testCompanyDomainsInstallationAndIntegrationsScreensWithRoleAndTenantIsolation(): void
    {
        $this->app->bind(SmtpConnectionTesterInterface::class, static fn (): SmtpConnectionTesterInterface => new class () implements SmtpConnectionTesterInterface {
            public function testConnection(array $settings): array
            {
                return ['ok' => true, 'latency_ms' => 9, 'server' => $settings['smtp_host']];
            }
        });

        config([
            'app.url' => 'https://painel.grupizo.test',
            'grupizo.domains.campaign_cname_target' => 'cname.grupizo.test',
            'grupizo.domains.cloudflare_api_token' => 'cf-token-abc',
            'grupizo.domains.cloudflare_zone_id' => 'abcdef0123456789abcdef0123456789',
        ]);

        Http::fake([
            'https://api.cloudflare.com/client/v4/zones/*/custom_hostnames' => Http::response([
                'success' => true,
                'result' => [
                    'id' => 'cf_dom_99',
                    'hostname' => 'comunidade.marca.com.br',
                    'status' => 'pending',
                    'ssl' => ['status' => 'pending_validation'],
                ],
            ], 200),
            'https://api.cloudflare.com/client/v4/zones/*/custom_hostnames/cf_dom_99' => Http::sequence()
                ->push([
                    'success' => true,
                    'result' => [
                        'id' => 'cf_dom_99',
                        'hostname' => 'comunidade.marca.com.br',
                        'status' => 'active',
                        'ssl' => ['status' => 'active'],
                    ],
                ], 200)
                ->push(['success' => true, 'result' => ['id' => 'cf_dom_99']], 200),
        ]);

        $accounts = app(AccountService::class);
        $clients = app(ClientService::class);
        $passwords = app(PasswordPolicy::class);

        // Bootstrap installation admin + Org A owner.
        $adminOwner = User::factory()->create([
            'email' => 'admin@org-a.test',
            'password_hash' => $passwords->hash('Cedar!Ridge72*Atlas'),
        ]);
        $orgACtx = $accounts->ensureForUser($adminOwner);
        DB::table('installation_administrators')->insert([
            'user_id' => $adminOwner->id,
            'created_at' => gmdate('Y-m-d H:i:s'),
        ]);
        $clientA = $clients->create($adminOwner->id, 'Cliente Marca A');

        // Create a member in Org A and a separate owner in Org B (not an installation admin).
        $invite = $accounts->inviteMember($orgACtx->organizationId, $adminOwner->id, 'Membro A', 'membro@org-a.test', true, []);
        $memberId = $accounts->acceptInvite($invite['member_id'], $invite['token'], 'Maple!Harbor84*Orbit');
        $member = User::query()->findOrFail($memberId);

        $otherOwner = User::factory()->create([
            'email' => 'owner@org-b.test',
            'password_hash' => $passwords->hash('Birch!Summit91*Comet'),
        ]);
        $accounts->ensureForUser($otherOwner);

        $pngBytes = (string) base64_decode(
            'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNkYAAAAAYAAjCB0C8AAAAASUVORK5CYII=',
            true
        );
        $logo = UploadedFile::fake()->createWithContent('logo.png', $pngBytes);

        // 1. Admin owner updates Company settings + logo.
        $this->asUser($adminOwner)->post('/settings/company', [
            'name' => 'Org A Digital',
            'legal_name' => 'Org A Digital LTDA',
            'document' => '11.222.333/0001-81',
            'admin_email' => 'financeiro@org-a.test',
            'phone' => '+55 11 97777-6666',
            'logo' => $logo,
        ])->assertRedirect(route('settings.company'));

        $this->asUser($adminOwner)->get('/settings/company')
            ->assertOk()
            ->assertSee('Org A Digital')
            ->assertSee('11222333000181');

        $this->asUser($adminOwner)->get('/settings/company-logo')->assertOk()->assertHeader('Content-Type', 'image/png');
        // Org B owner has no logo -> 404 (strict tenant isolation).
        $this->asUser($otherOwner)->get('/settings/company-logo')->assertNotFound();

        // 2. Admin owner configures, verifies, and inspects Custom Domains.
        $this->asUser($adminOwner)->post('/settings/domains', [
            'action' => 'save_domain',
            'client_id' => $clientA,
            'hostname' => 'comunidade.marca.com.br',
        ])->assertRedirect(route('settings.domains'));

        $domainId = (int) DB::table('client_custom_domains')->where('client_id', $clientA)->value('id');
        self::assertGreaterThan(0, $domainId);

        // Cross-tenant denial: Org B owner cannot verify or remove Org A's domain.
        $this->asUser($otherOwner)->post('/settings/domains', [
            'action' => 'verify_domain',
            'domain_id' => $domainId,
        ])->assertOk()->assertSee('Domínio não encontrado.');

        $this->asUser($adminOwner)->post('/settings/domains', [
            'action' => 'verify_domain',
            'domain_id' => $domainId,
        ])->assertRedirect(route('settings.domains'));

        $this->asUser($adminOwner)->get('/settings/domains')
            ->assertOk()
            ->assertSee('comunidade.marca.com.br')
            ->assertSee('cname.grupizo.test');

        $this->asUser($adminOwner)->post('/settings/domains', [
            'action' => 'remove_domain',
            'domain_id' => $domainId,
        ])->assertRedirect(route('settings.domains'));

        // 3. Installation settings: allowed for adminOwner, 403 Forbidden for otherOwner & member!
        $installPage = $this->asUser($adminOwner)->get('/settings/installation');
        $installPage->assertOk()->assertSee(__('installation.email'));

        $this->asUser($adminOwner)->post('/settings/installation', [
            'request_key' => bin2hex(random_bytes(16)),
            'provider' => 'smtp',
            'smtp_host' => 'smtp.org-a.test',
            'smtp_port' => '587',
            'smtp_username' => 'noreply@org-a.test',
            'smtp_password' => 'Smtp#Pass123!',
            'smtp_encryption' => 'tls',
            'from_name' => 'Grupizo Org A',
            'from_email' => 'noreply@org-a.test',
            'enabled' => 'true',
        ])->assertRedirect(route('settings.installation'));

        config([
            'app.url' => 'https://grupizo.test',
            'grupizo.outbound_mail.enabled' => true,
            'grupizo.outbound_mail.from' => 'noreply@org-a.test',
        ]);

        $this->asUser($adminOwner)->get('/settings/installation')
            ->assertOk()->assertSee('value="none"', false);

        $this->asUser($adminOwner)->post('/settings/installation', [
            'request_key' => bin2hex(random_bytes(16)),
            'provider' => 'smtp',
            'smtp_host' => 'grupizo-outbound',
            'smtp_port' => '25',
            'smtp_username' => '',
            'smtp_password' => '',
            'smtp_encryption' => 'none',
            'from_name' => 'Grupizo Org A',
            'from_email' => 'noreply@org-a.test',
            'enabled' => 'true',
        ])->assertRedirect(route('settings.installation'));

        $this->assertDatabaseHas('email_settings', [
            'smtp_host' => 'grupizo-outbound',
            'smtp_encryption' => 'none',
            'smtp_username' => null,
            'smtp_password_encrypted' => null,
            'enabled' => true,
        ]);
        $this->asUser($adminOwner)->get('/settings/installation')
            ->assertOk()->assertSee('value="none" selected', false);

        $this->asUser($otherOwner)->get('/settings/installation')->assertForbidden();
        $this->asUser($otherOwner)->post('/settings/installation', [])->assertForbidden();

        // 4. Access denied: Org A member gets 403 on /settings/company, /settings/domains, and /settings/installation!
        $this->asUser($member)->get('/settings/company')->assertForbidden();
        $this->asUser($member)->post('/settings/company', ['name' => 'Hack'])->assertForbidden();
        $this->asUser($member)->get('/settings/domains')->assertForbidden();
        $this->asUser($member)->post('/settings/domains', ['action' => 'save_domain'])->assertForbidden();
        $this->asUser($member)->get('/settings/installation')->assertForbidden();

        // 5. Integrations screen scopes Google Workspace connection count to active client.
        $this->asUser($adminOwner)->get('/settings/integrations')
            ->assertOk()
            ->assertSee(__('settings.integrations.none_connected'));

        DB::table('automation_google_connections')->insert([
            'client_id' => $clientA,
            'account_email' => 'sheets@org-a.test',
            'access_token_encrypted' => 'enc_a',
            'refresh_token_encrypted' => 'enc_r',
            'expires_at' => gmdate('Y-m-d H:i:s', time() + 3600),
            'scopes' => 'spreadsheets',
            'created_by' => $adminOwner->id,
        ]);

        $this->asUser($adminOwner)->get('/settings/integrations')
            ->assertOk()
            ->assertSee('1 conta conectada');
    }
}
