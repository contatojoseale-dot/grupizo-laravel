<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Domain\Accounts\AccountService;
use App\Domain\Clients\ClientService;
use App\Domain\Domains\CustomDomainRepository;
use App\Domain\Domains\CustomDomainService;
use App\Domain\Installation\InstallationEmailSettingsService;
use App\Domain\Installation\SmtpConnectionTesterInterface;
use App\Domain\Security\AuditRetentionService;
use App\Domain\Security\PersonalData;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use LogicException;
use Tests\TestCase;

final class CustomDomainsAndAuditRetentionTest extends TestCase
{
    use RefreshDatabase;

    public function testCustomDomainLifecycleSmartLinkMigrationAndReplacementPromotion(): void
    {
        config([
            'app.url' => 'https://painel.grupizo.test',
            'grupizo.domains.campaign_cname_target' => 'cname.grupizo.test',
            'grupizo.domains.campaign_default_host' => 'links.grupizo.test',
            'grupizo.domains.cloudflare_api_token' => 'cf-secret-token-123',
            'grupizo.domains.cloudflare_zone_id' => '0123456789abcdef0123456789abcdef',
        ]);

        self::assertSame('cname.grupizo.test', CustomDomainService::cnameTarget());
        self::assertSame('links.grupizo.test', CustomDomainService::defaultCampaignHostname());
        self::assertSame('comunidade.empresa.com.br', CustomDomainService::normalizeHostname(' COMUNIDADE.Empresa.com.br. '));

        try {
            CustomDomainService::normalizeHostname('cname.grupizo.test');
            self::fail('Expected reserved CNAME target hostname to be rejected.');
        } catch (LogicException $e) {
            self::assertStringContainsString('reservado', $e->getMessage());
        }

        $accounts = app(AccountService::class);
        $clients = app(ClientService::class);
        $domains = app(CustomDomainService::class);
        $repo = app(CustomDomainRepository::class);

        $owner = User::factory()->create(['email' => 'owner@dominio.test']);
        $ctx = $accounts->ensureForUser($owner);
        $clientId = $clients->create($owner->id, 'Cliente Domínio');

        // Seed a campaign + default smart link to verify automatic hostname migration.
        $waAccountId = (int) DB::table('whatsapp_accounts')->insertGetId([
            'client_id' => $clientId,
            'connection_id' => str_repeat('1', 32),
            'display_name' => 'WA Domínio',
            'connection_status' => 'connected',
        ]);
        $campaignId = (int) DB::table('campaigns')->insertGetId([
            'client_id' => $clientId,
            'whatsapp_account_id' => $waAccountId,
            'name' => 'Campanha Domínio',
            'message_text' => '',
            'status' => 'active',
            'structure_type' => 'community',
            'group_capacity' => 50,
            'smart_link_token' => str_repeat('2', 32),
        ]);
        DB::table('campaign_smart_links')->insert([
            'organization_id' => $ctx->organizationId,
            'client_id' => $clientId,
            'campaign_id' => $campaignId,
            'hostname' => 'links.grupizo.test',
            'slug' => 'oferta-vip',
            'status' => 'active',
            'is_primary' => true,
            'created_by' => $owner->id,
        ]);

        Http::fake([
            'https://api.cloudflare.com/client/v4/zones/*/custom_hostnames' => Http::sequence()
                ->push([
                    'success' => true,
                    'result' => [
                        'id' => 'cf_host_1',
                        'hostname' => 'vip.cliente.com.br',
                        'status' => 'pending',
                        'ssl' => ['status' => 'pending_validation'],
                    ],
                ], 200)
                ->push([
                    'success' => true,
                    'result' => [
                        'id' => 'cf_host_2',
                        'hostname' => 'novo.cliente.com.br',
                        'status' => 'pending',
                        'ssl' => ['status' => 'pending_validation'],
                    ],
                ], 200),
            'https://api.cloudflare.com/client/v4/zones/*/custom_hostnames/cf_host_1' => Http::sequence()
                ->push([
                    'success' => true,
                    'result' => [
                        'id' => 'cf_host_1',
                        'hostname' => 'vip.cliente.com.br',
                        'status' => 'active',
                        'ssl' => ['status' => 'active'],
                    ],
                ], 200)
                ->push(['success' => true, 'result' => ['id' => 'cf_host_1']], 200),
            'https://api.cloudflare.com/client/v4/zones/*/custom_hostnames/cf_host_2' => Http::sequence()
                ->push([
                    'success' => true,
                    'result' => [
                        'id' => 'cf_host_2',
                        'hostname' => 'novo.cliente.com.br',
                        'status' => 'active',
                        'ssl' => ['status' => 'active'],
                    ],
                ], 200)
                ->push(['success' => true, 'result' => ['id' => 'cf_host_2']], 200),
        ]);

        // 1. Register primary domain (pending_dns).
        $created = $domains->register($owner->id, $clientId, 'vip.cliente.com.br');
        self::assertSame('pending_dns', $created['status']);

        // 2. Refresh -> becomes active and migrates smart link to vip.cliente.com.br.
        $activated = $domains->refreshOwned((int) $created['id'], $owner->id);
        self::assertSame('active', $activated['status']);
        self::assertSame(
            'vip.cliente.com.br',
            DB::table('campaign_smart_links')
                ->where('campaign_id', $campaignId)
                ->where('is_primary', true)
                ->where('status', 'active')
                ->value('hostname')
        );

        // 3. Register replacement domain while primary is active.
        $replacement = $domains->register($owner->id, $clientId, 'novo.cliente.com.br');
        self::assertFalse((bool) $replacement['is_primary']);
        self::assertSame((int) $activated['id'], (int) $replacement['replaces_domain_id']);

        $clientView = $repo->clientsForOwner($owner->id)[0];
        self::assertSame('vip.cliente.com.br', $clientView['hostname']);
        self::assertSame('novo.cliente.com.br', $clientView['replacement_hostname']);

        // Removing primary while replacement is pending is blocked.
        try {
            $domains->removeOwned((int) $activated['id'], $owner->id);
            self::fail('Expected removing primary during active replacement to fail.');
        } catch (LogicException $e) {
            self::assertStringContainsString('alteração de domínio', $e->getMessage());
        }

        // 4. Refresh replacement -> becomes active, promotes to primary, migrates smart links, soft-removes old.
        $promoted = $domains->refreshOwned((int) $replacement['id'], $owner->id);
        self::assertSame('active', $promoted['status']);
        self::assertTrue((bool) $promoted['is_primary']);
        self::assertNull($repo->byId((int) $activated['id']));
        self::assertSame(
            'novo.cliente.com.br',
            DB::table('campaign_smart_links')
                ->where('campaign_id', $campaignId)
                ->where('is_primary', true)
                ->where('status', 'active')
                ->value('hostname')
        );

        // 5. Remove primary -> restores smart links back to default hostname.
        $domains->removeOwned((int) $promoted['id'], $owner->id);
        self::assertNull($repo->activeForClient($clientId));
        self::assertSame(
            'links.grupizo.test',
            DB::table('campaign_smart_links')
                ->where('campaign_id', $campaignId)
                ->where('is_primary', true)
                ->where('status', 'active')
                ->value('hostname')
        );
    }

    public function testAuditRetentionHonoursLegalHoldAndPruneCommandWorks(): void
    {
        $past = gmdate('Y-m-d H:i:s', time() - 86400 * 10);
        $future = gmdate('Y-m-d H:i:s', time() + 86400 * 30);

        DB::table('security_audit_log')->insert([
            [
                'event_name' => 'login_failed',
                'event_category' => 'access',
                'ip_hash' => str_repeat('a', 64),
                'user_agent_hash' => str_repeat('b', 64),
                'expires_at' => $past,
                'legal_hold' => false,
                'created_at' => $past,
            ],
            [
                'event_name' => 'password_changed',
                'event_category' => 'security',
                'ip_hash' => str_repeat('c', 64),
                'user_agent_hash' => str_repeat('d', 64),
                'expires_at' => $past,
                'legal_hold' => true,
                'created_at' => $past,
            ],
            [
                'event_name' => 'login_succeeded',
                'event_category' => 'access',
                'ip_hash' => str_repeat('e', 64),
                'user_agent_hash' => str_repeat('f', 64),
                'expires_at' => $future,
                'legal_hold' => false,
                'created_at' => gmdate('Y-m-d H:i:s'),
            ],
        ]);

        $this->artisan('grupizo:prune-audit-logs')
            ->expectsOutputToContain('Retenção concluída: 1 auditoria(s)')
            ->assertExitCode(0);

        $retention = app(AuditRetentionService::class);
        $events = $retention->recentEvents(10);
        self::assertCount(2, $events);
        self::assertSame(['login_succeeded', 'password_changed'], array_column($events, 'event_name'));
    }

    public function testInstallationEmailSettingsEnforceAdministratorIdempotencyAndEncryption(): void
    {
        $this->app->bind(SmtpConnectionTesterInterface::class, static fn (): SmtpConnectionTesterInterface => new class () implements SmtpConnectionTesterInterface {
            public function testConnection(array $settings): array
            {
                return ['ok' => true, 'latency_ms' => 14, 'server' => $settings['smtp_host']];
            }
        });

        $service = app(InstallationEmailSettingsService::class);
        $personalData = app(PersonalData::class);

        $nonAdmin = User::factory()->create();
        $admin = User::factory()->create();
        DB::table('installation_administrators')->insert([
            'user_id' => $admin->id,
            'created_at' => gmdate('Y-m-d H:i:s'),
        ]);

        $payload = [
            'provider' => 'smtp',
            'smtp_host' => 'smtp.grupizo.test',
            'smtp_port' => 587,
            'smtp_encryption' => 'tls',
            'smtp_username' => 'mailer@grupizo.test',
            'smtp_password' => 'Smtp#Secret99!',
            'from_name' => 'Grupizo Avisos',
            'from_email' => 'avisos@grupizo.test',
            'enabled' => true,
        ];
        $opKey = bin2hex(random_bytes(16));

        try {
            $service->save($payload, $opKey, $nonAdmin->id);
            self::fail('Expected non-administrator save to be denied.');
        } catch (LogicException $e) {
            self::assertSame('installation_administrator_required', $e->getMessage());
        }

        $saved = $service->save($payload, $opKey, $admin->id);
        self::assertTrue($saved['enabled']);
        self::assertTrue($saved['password_configured']);
        self::assertSame('success', $saved['last_test_status']);
        self::assertTrue($service->configured($saved));

        $rawEncrypted = (string) DB::table('email_settings')->where('id', 1)->value('smtp_password_encrypted');
        self::assertStringNotContainsString('Smtp#Secret99!', $rawEncrypted);
        self::assertSame('Smtp#Secret99!', $personalData->decrypt($rawEncrypted));
        self::assertSame(1, DB::table('email_setting_versions')->count());
    }
}
