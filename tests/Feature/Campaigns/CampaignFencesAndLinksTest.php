<?php

declare(strict_types=1);

namespace Tests\Feature\Campaigns;

use App\Domain\Campaigns\CampaignDeletionBarrier;
use App\Domain\Campaigns\CampaignLogicalDeletion;
use App\Domain\Campaigns\CampaignOperationalState;
use App\Domain\Campaigns\CampaignRepository;
use App\Domain\Campaigns\CampaignSmartLinkRepository;
use App\Support\LegacyDb;
use DomainException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use LogicException;
use RuntimeException;
use Tests\Support\CampaignFixtures;
use Tests\Support\TruncatesDatabase;
use Tests\TestCase;

/**
 * Barreiras de exclusão, exclusão lógica, estado operacional e links inteligentes com Comunidades pausadas
 * (antes mcp_campaign_deletion_barrier, mcp_campaign_logical_deletion, mcp_campaign_operational_state,
 * campaign_entry_pause e campaign_smart_link_reuse do original), no esquema real.
 */
final class CampaignFencesAndLinksTest extends TestCase
{
    use CampaignFixtures;
    use TruncatesDatabase;

    public function testDeletionBarrierBlocksUnsafeOrUnknownStates(): void
    {
        $workspace = $this->campaignWorkspace();
        ['campaign' => $campaignId] = $this->activeCommunityCampaign($workspace);
        $barrier = app(CampaignDeletionBarrier::class);
        $pdo = LegacyDb::connection();

        self::assertSame([], $barrier->scan($pdo, $campaignId));
        LegacyDb::begin();
        try {
            $barrier->requireClear($pdo, $campaignId);
        } finally {
            LegacyDb::rollBack();
        }

        DB::table('campaign_whatsapp_accounts')->insert([
            'campaign_id' => $campaignId, 'whatsapp_account_id' => $workspace['secondary'], 'execution_weight' => 0,
            'is_primary' => false, 'provisioning_status' => 'pending',
        ]);
        self::assertCount(1, $barrier->scan($pdo, $campaignId));
        LegacyDb::begin();
        try {
            $barrier->requireClear($pdo, $campaignId);
            self::fail('Um número pendente não bloqueou a exclusão.');
        } catch (DomainException) {
        } finally {
            LegacyDb::rollBack();
        }

        DB::table('campaign_whatsapp_accounts')->where('whatsapp_account_id', $workspace['secondary'])->update(['provisioning_status' => 'active']);
        DB::table('campaign_community_instances')->where('campaign_id', $campaignId)->update(['import_progress' => 'welcome_pending']);
        self::assertCount(1, $barrier->scan($pdo, $campaignId));
        DB::table('campaign_community_instances')->where('campaign_id', $campaignId)->update(['import_progress' => 'completed']);
        self::assertSame([], $barrier->scan($pdo, $campaignId));
    }

    public function testLogicalDeletionIsAuditedIdempotentAndKeepsHistory(): void
    {
        $workspace = $this->campaignWorkspace();
        $userId = (int) $workspace['owner']->id;
        ['campaign' => $campaignId] = $this->activeCommunityCampaign($workspace);
        $pdo = LegacyDb::connection();
        $state = app(CampaignOperationalState::class);
        $deletion = app(CampaignLogicalDeletion::class);
        $operation = str_repeat('a', 48);
        $audits = 0;
        $authorizations = 0;
        $authorize = static function () use (&$authorizations): void {
            $authorizations++;
        };
        $audit = static function () use (&$audits): void {
            $audits++;
        };

        $historical = $state->historicalForUser($pdo, $campaignId, $userId);
        self::assertIsArray($historical);
        $revision = $deletion->revision($historical);

        try {
            $deletion->apply($pdo, $campaignId, $userId, $operation, $revision, $authorize, static function (): void {
                throw new RuntimeException('falha de auditoria');
            });
            self::fail('A falha de auditoria foi ignorada.');
        } catch (RuntimeException $exception) {
            self::assertSame('falha de auditoria', $exception->getMessage());
        }
        self::assertNull(DB::table('campaigns')->where('id', $campaignId)->value('deleted_at'));

        try {
            $deletion->apply($pdo, $campaignId, $userId, $operation, str_repeat('0', 64), $authorize, $audit);
            self::fail('Uma revisão divergente foi aceita.');
        } catch (DomainException) {
        }

        $first = $deletion->apply($pdo, $campaignId, $userId, $operation, $revision, $authorize, $audit);
        self::assertTrue($first['changed']);
        self::assertSame(1, $audits);
        $replay = $deletion->apply($pdo, $campaignId, $userId, $operation, $revision, $authorize, $audit);
        self::assertFalse($replay['changed']);
        self::assertSame(1, $audits);
        self::assertGreaterThanOrEqual(2, $authorizations);

        // A campanha excluída some das telas, mas continua no histórico do dono e não é apagada.
        self::assertFalse(app(CampaignRepository::class)->forUser($campaignId, $userId));
        self::assertIsArray($state->historicalForUser($pdo, $campaignId, $userId));
        self::assertFalse($state->historicalForUser($pdo, $campaignId, (int) DB::table('users')->where('email', 'campanhas-alheio@example.test')->value('id')));
        self::assertTrue(DB::table('campaigns')->where('id', $campaignId)->exists());
        LegacyDb::begin();
        try {
            self::assertNotNull($state->lock($pdo, $campaignId)['deleted_at']);
            try {
                $state->requireOperational($pdo, $campaignId);
                self::fail('Uma campanha excluída foi tratada como operacional.');
            } catch (DomainException|LogicException) {
            }
        } finally {
            LegacyDb::rollBack();
        }
    }

    public function testPausedCommunitiesAreSkippedByTokenAndPublicLinks(): void
    {
        $workspace = $this->campaignWorkspace();
        $userId = (int) $workspace['owner']->id;
        ['campaign' => $campaignId, 'instance' => $first] = $this->activeCommunityCampaign($workspace);
        $token = str_repeat('a', 32);
        DB::table('campaigns')->where('id', $campaignId)->update(['smart_link_token' => $token, 'group_capacity' => 100]);
        $second = (int) DB::table('campaign_community_instances')->insertGetId([
            'campaign_id' => $campaignId, 'community_jid' => self::SECOND_COMMUNITY_JID, 'community_sequence' => 2,
            'community_name' => 'Comunidade VIP 2', 'invite_url' => 'https://chat.whatsapp.com/ConviteComunidade02', 'status' => 'active',
        ]);
        $links = app(CampaignSmartLinkRepository::class);
        $repository = app(CampaignRepository::class);
        $host = $links->defaultHostname();
        DB::table('campaign_smart_links')->insert([
            'organization_id' => $workspace['organization'], 'client_id' => $workspace['client'], 'campaign_id' => $campaignId,
            'hostname' => $host, 'slug' => 'pausa', 'status' => 'active', 'is_primary' => true, 'created_by' => $userId,
        ]);

        self::assertSame($first, (int) ($repository->smartLinkTarget($token)['community_instance_id'] ?? 0));
        self::assertSame('https://chat.whatsapp.com/ConviteComunidade01', $links->publicTarget($host, 'pausa')['invite_url'] ?? null);

        $repository->setCommunityEntriesPaused($first, $campaignId, $userId, true);
        self::assertSame($second, (int) ($repository->smartLinkTarget($token)['community_instance_id'] ?? 0));
        self::assertSame('https://chat.whatsapp.com/ConviteComunidade02', $links->publicTarget($host, 'pausa')['invite_url'] ?? null);
        // Pausar não tira a Comunidade das que o conector acompanha.
        self::assertContains(self::COMMUNITY_JID, $repository->activeCommunityJidsForConnector(self::PRIMARY_CONNECTION));

        $repository->setCommunityEntriesPaused($second, $campaignId, $userId, true);
        self::assertFalse($repository->smartLinkTarget($token));
        self::assertArrayNotHasKey('invite_url', (array) $links->publicTarget($host, 'pausa'));

        $repository->setCommunityEntriesPaused($first, $campaignId, $userId, false);
        self::assertSame($first, (int) ($repository->smartLinkTarget($token)['community_instance_id'] ?? 0));
        try {
            $repository->setCommunityEntriesPaused($first, $campaignId, 999999, false);
            self::fail('Outro usuário pausou a Comunidade.');
        } catch (DomainException|LogicException) {
        }
    }

    public function testSmartLinkSlugsAreNormalizedAndReserved(): void
    {
        $workspace = $this->campaignWorkspace();
        $userId = (int) $workspace['owner']->id;
        ['campaign' => $campaignId] = $this->activeCommunityCampaign($workspace);
        $links = app(CampaignSmartLinkRepository::class);
        $campaign = app(CampaignRepository::class)->forUser($campaignId, $userId);
        self::assertIsArray($campaign);

        self::assertSame('lancamento-vip', $links->normalizeSlug('  Lançamento VIP '));
        $saved = $links->save($userId, $campaign, 'Lançamento VIP');
        self::assertSame('lancamento-vip', $saved['slug'] ?? null);
        self::assertStringEndsWith('/lancamento-vip', $links->url($saved));
        self::assertIsArray($links->primaryForCampaign($campaignId));
        self::assertFalse($links->isAvailable($links->hostnameForClient($workspace['client']), 'lancamento-vip'));
        self::assertTrue($links->isAvailable($links->hostnameForClient($workspace['client']), 'lancamento-vip', $campaignId));
    }

    public function testSmartLinkReservesEveryTopLevelPanelRoute(): void
    {
        $workspace = $this->campaignWorkspace();
        ['campaign' => $campaignId] = $this->activeCommunityCampaign($workspace);
        $links = app(CampaignSmartLinkRepository::class);

        $topLevelSegments = [];
        foreach (Route::getRoutes()->getRoutes() as $route) {
            $firstSegment = explode('/', trim($route->uri(), '/'))[0] ?? '';
            if (preg_match('/^[a-z0-9](?:[a-z0-9-]{0,62}[a-z0-9])?$/', $firstSegment) === 1) {
                $topLevelSegments[$firstSegment] = true;
            }
        }

        self::assertNotEmpty($topLevelSegments);
        $unreserved = [];
        foreach (array_keys($topLevelSegments) as $segment) {
            try {
                $links->normalizeSlug($segment);
                $unreserved[] = $segment;
            } catch (LogicException) {
            }
        }
        self::assertSame([], $unreserved, 'Rotas de primeiro nível precisam ser reservadas em CampaignSmartLinkRepository::RESERVED_SLUGS.');

        foreach (['groups', 'dashboard', 'contacts', 'accounts', 'tasks'] as $reservedSlug) {
            $this->actingAs($workspace['owner'])
                ->getJson('/campaigns/link-availability?campaign=' . $campaignId . '&slug=' . $reservedSlug)
                ->assertOk()
                ->assertJson(['available' => false]);
        }
    }
}
