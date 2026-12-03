<?php

declare(strict_types=1);

namespace Tests\Feature\Reports;

use App\Domain\Reports\ReportPdfService;
use App\Domain\Reports\ReportRenderer;
use App\Domain\Reports\ReportRepository;
use App\Domain\Reports\ReportService;
use App\Domain\Security\AppKeyResolver;
use App\Domain\WhatsApp\WhatsAppAccountRepository;
use App\Models\User;
use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Database\DatabaseManager;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use LogicException;
use RuntimeException;
use Tests\TestCase;

final class ReportServiceAndRepositoryTest extends TestCase
{
    use RefreshDatabase;

    private function seedOwnerOrganization(User $owner): int
    {
        $organizationId = (int) DB::table('organizations')->insertGetId([
            'owner_user_id' => $owner->id,
            'name' => 'Org ' . $owner->id,
        ]);
        DB::table('organization_members')->insert([
            'organization_id' => $organizationId,
            'user_id' => $owner->id,
            'invited_name' => 'Owner',
            'email' => $owner->email,
            'role' => 'owner',
            'all_clients' => true,
            'status' => 'active',
        ]);

        return $organizationId;
    }

    public function testCampaignReportConsolidatesMetricsIsolatesTenantsAndCampaignsAndRendersHtml(): void
    {
        $ownerA = User::factory()->create(['email' => 'owner@example.test']);
        $ownerB = User::factory()->create(['email' => 'other@example.test']);
        $this->seedOwnerOrganization($ownerA);
        $this->seedOwnerOrganization($ownerB);

        $clientA = (int) DB::table('clients')->insertGetId(['user_id' => $ownerA->id, 'name' => 'Cliente A']);
        $clientB = (int) DB::table('clients')->insertGetId(['user_id' => $ownerB->id, 'name' => 'Cliente B']);

        $accountCommercial = (int) DB::table('whatsapp_accounts')->insertGetId([
            'client_id' => $clientA,
            'connection_id' => 'report-conn-a',
            'display_name' => 'Comercial',
            'phone_number' => '551100000001',
            'connection_status' => 'connected',
        ]);
        $accountExtra = (int) DB::table('whatsapp_accounts')->insertGetId([
            'client_id' => $clientA,
            'connection_id' => 'report-conn-extra',
            'display_name' => 'Outro número',
            'phone_number' => '551100000003',
            'connection_status' => 'disconnected',
        ]);
        $accountOther = (int) DB::table('whatsapp_accounts')->insertGetId([
            'client_id' => $clientB,
            'connection_id' => 'report-conn-b',
            'display_name' => 'Outro',
            'phone_number' => '551100000002',
            'connection_status' => 'connected',
        ]);

        $campaignMain = (int) DB::table('campaigns')->insertGetId([
            'client_id' => $clientA,
            'whatsapp_account_id' => $accountCommercial,
            'name' => 'Lançamento',
            'message_text' => 'Mensagem',
            'status' => 'active',
            'audience_type' => 'groups',
            'structure_type' => 'community',
            'group_name' => 'VIP',
            'group_capacity' => 1000,
        ]);
        $campaignParallel = (int) DB::table('campaigns')->insertGetId([
            'client_id' => $clientA,
            'whatsapp_account_id' => $accountExtra,
            'name' => 'Campanha paralela',
            'message_text' => 'Mensagem',
            'status' => 'active',
            'audience_type' => 'groups',
            'structure_type' => 'community',
            'group_name' => 'Extra',
            'group_capacity' => 1000,
        ]);
        DB::table('campaigns')->insert([
            'client_id' => $clientB,
            'whatsapp_account_id' => $accountOther,
            'name' => 'Campanha alheia',
            'message_text' => 'Mensagem',
            'status' => 'active',
            'audience_type' => 'groups',
            'structure_type' => 'community',
            'group_name' => 'Outro',
            'group_capacity' => 1000,
        ]);

        $communityVip = (int) DB::table('campaign_community_instances')->insertGetId([
            'campaign_id' => $campaignMain,
            'community_jid' => '120000000001@g.us',
            'community_sequence' => 1,
            'community_name' => 'Comunidade VIP',
            'member_count' => 820,
            'status' => 'active',
        ]);
        $communityExtra = (int) DB::table('campaign_community_instances')->insertGetId([
            'campaign_id' => $campaignParallel,
            'community_jid' => '120000000003@g.us',
            'community_sequence' => 1,
            'community_name' => 'Comunidade Extra',
            'member_count' => 900,
            'status' => 'active',
        ]);

        DB::table('campaign_community_member_events')->insert([
            [
                'campaign_id' => $campaignMain,
                'community_instance_id' => $communityVip,
                'community_jid' => '120000000001@g.us',
                'group_jid' => '120000000002@g.us',
                'group_name' => 'VIP #1',
                'participant_hash' => hash('sha256', 'hash-1'),
                'event_type' => 'add',
                'event_key' => hash('sha256', 'event-1'),
                'occurred_at' => '2026-08-10 12:00:00',
            ],
            [
                'campaign_id' => $campaignParallel,
                'community_instance_id' => $communityExtra,
                'community_jid' => '120000000003@g.us',
                'group_jid' => '120000000004@g.us',
                'group_name' => 'Extra #1',
                'participant_hash' => hash('sha256', 'hash-2'),
                'event_type' => 'add',
                'event_key' => hash('sha256', 'event-2'),
                'occurred_at' => '2026-08-10 12:00:00',
            ],
            [
                'campaign_id' => $campaignMain,
                'community_instance_id' => $communityVip,
                'community_jid' => '120000000001@g.us',
                'group_jid' => '120000000002@g.us',
                'group_name' => 'VIP #1',
                'participant_hash' => hash('sha256', 'hash-3'),
                'event_type' => 'remove',
                'event_key' => hash('sha256', 'event-3'),
                'occurred_at' => '2026-08-12 12:00:00',
            ],
            [
                'campaign_id' => $campaignParallel,
                'community_instance_id' => $communityExtra,
                'community_jid' => '120000000003@g.us',
                'group_jid' => '120000000004@g.us',
                'group_name' => 'Extra #1',
                'participant_hash' => hash('sha256', 'hash-4'),
                'event_type' => 'remove',
                'event_key' => hash('sha256', 'event-4'),
                'occurred_at' => '2026-08-12 12:00:00',
            ],
        ]);

        $contactLead = (int) DB::table('contacts')->insertGetId([
            'client_id' => $clientA,
            'name' => 'Lead',
            'phone' => '5511999999999',
            'phone_normalized' => '5511999999999',
            'created_at' => '2026-08-10 12:02:00',
        ]);
        $contactParallel = (int) DB::table('contacts')->insertGetId([
            'client_id' => $clientA,
            'name' => 'Lead paralelo',
            'phone' => '5511888888888',
            'phone_normalized' => '5511888888888',
            'created_at' => '2026-08-10 12:03:00',
        ]);

        DB::table('contact_campaigns')->insert([
            [
                'contact_id' => $contactLead,
                'campaign_id' => $campaignMain,
                'source_campaign_id' => $campaignMain,
                'campaign_name_snapshot' => 'Lançamento',
                'first_seen_at' => '2026-08-10 12:02:00',
            ],
            [
                'contact_id' => $contactParallel,
                'campaign_id' => $campaignParallel,
                'source_campaign_id' => $campaignParallel,
                'campaign_name_snapshot' => 'Campanha paralela',
                'first_seen_at' => '2026-08-10 12:03:00',
            ],
        ]);
        DB::table('contact_communities')->insert([
            [
                'contact_id' => $contactLead,
                'community_instance_id' => $communityVip,
                'source_community_id' => $communityVip,
                'community_name_snapshot' => 'Comunidade VIP',
                'first_seen_at' => '2026-08-10 12:02:00',
            ],
            [
                'contact_id' => $contactParallel,
                'community_instance_id' => $communityExtra,
                'source_community_id' => $communityExtra,
                'community_name_snapshot' => 'Comunidade Extra',
                'first_seen_at' => '2026-08-10 12:03:00',
            ],
        ]);

        $broadcastMain = (int) DB::table('campaign_broadcasts')->insertGetId([
            'campaign_id' => $campaignMain,
            'message_text' => 'Olá',
            'delivery_mode' => 'now',
            'status' => 'completed',
            'target_count' => 1,
            'created_at' => '2026-08-11 10:00:00',
            'updated_at' => '2026-08-11 10:00:00',
        ]);
        $broadcastParallel = (int) DB::table('campaign_broadcasts')->insertGetId([
            'campaign_id' => $campaignParallel,
            'message_text' => 'Outra campanha',
            'delivery_mode' => 'now',
            'status' => 'completed',
            'target_count' => 1,
            'created_at' => '2026-08-11 10:00:00',
            'updated_at' => '2026-08-11 10:00:00',
        ]);
        DB::table('campaign_broadcasts')->insert([
            'campaign_id' => $campaignMain,
            'message_text' => 'Falha controlada',
            'delivery_mode' => 'now',
            'status' => 'failed',
            'target_count' => 1,
            'created_at' => '2026-08-13 10:00:00',
            'updated_at' => '2026-08-13 10:00:00',
        ]);

        DB::table('campaign_broadcast_targets')->insert([
            [
                'broadcast_id' => $broadcastMain,
                'community_instance_id' => $communityVip,
                'community_jid' => '120000000001@g.us',
                'status' => 'sent',
                'provider_message_id' => 'msg-1',
                'sent_at' => '2026-08-11 10:01:00',
                'created_at' => '2026-08-11 10:00:00',
                'updated_at' => '2026-08-11 10:01:00',
            ],
            [
                'broadcast_id' => $broadcastParallel,
                'community_instance_id' => $communityExtra,
                'community_jid' => '120000000003@g.us',
                'status' => 'sent',
                'provider_message_id' => 'msg-2',
                'sent_at' => '2026-08-11 10:01:00',
                'created_at' => '2026-08-11 10:00:00',
                'updated_at' => '2026-08-11 10:01:00',
            ],
        ]);

        $repository = $this->app->make(ReportRepository::class);
        $service = $this->app->make(ReportService::class);
        $renderer = $this->app->make(ReportRenderer::class);

        $period = ReportService::resolvePeriod('custom', '2026-08-01', '2026-08-31');
        $reportId = $repository->create(
            $ownerA->id,
            $clientA,
            $campaignMain,
            'Relatório Agosto',
            $period['start'],
            $period['end'],
            ReportRepository::SECTIONS,
        );

        $report = $repository->findOwned($reportId, $ownerA->id);
        self::assertIsArray($report);
        self::assertNull($repository->findOwned($reportId, $ownerB->id));
        self::assertNull($repository->findForSignedRender($reportId));

        $data = $service->generate($report);
        $renderedHtml = $renderer->renderStandalone($data);

        self::assertStringContainsString('Relatório de performance', $renderedHtml);
        self::assertStringContainsString('Comunidades', $renderedHtml);
        self::assertStringContainsString('Gerado por Grupizo', $renderedHtml);
        self::assertDoesNotMatchRegularExpression(
            '/reports\.(?:document|service|renderer|view|status|library)\.[a-z][a-z0-9_.]+/',
            $renderedHtml,
        );

        $expectedSummary = [
            'new_members' => 1,
            'departures' => 1,
            'net_member_growth' => 0,
            'current_members' => 820,
            'contacts_captured' => 1,
            'communities' => 1,
            'messages_sent' => 1,
            'connected_numbers' => 1,
            'total_numbers' => 1,
        ];
        foreach ($expectedSummary as $key => $expectedValue) {
            self::assertSame($expectedValue, (int) $data['summary'][$key], 'Metric mismatch on ' . $key);
        }

        self::assertCount(1, $data['communities']['items']);
        self::assertSame('Comunidade VIP', $data['communities']['items'][0]['name'] ?? null);
        self::assertArrayNotHasKey('groups', $data);
        self::assertSame(0.1, (float) $data['summary']['evasion_rate']);
        self::assertSame(99.9, (float) $data['summary']['retention_rate']);
        self::assertSame(1, (int) $data['growth']['total_exits']);
        self::assertSame(1, (int) $data['communities']['items'][0]['departures']);
        self::assertSame(82.0, (float) $data['communities']['average_occupancy']);
        self::assertSame(180, (int) $data['communities']['available_capacity']);
        self::assertCount(1, $data['incidents']);
        self::assertSame('Disparo não concluído', $data['incidents'][0]['title'] ?? null);

        $repository->markCompleted($reportId, $ownerB->id);
        self::assertSame('processing', $repository->findOwned($reportId, $ownerA->id)['status'] ?? null);

        $repository->markCompleted($reportId, $ownerA->id);
        $completed = $repository->findOwned($reportId, $ownerA->id);
        self::assertIsArray($completed);
        self::assertSame('completed', $completed['status']);
        self::assertIsArray($repository->findForSignedRender($reportId));
    }

    public function testRepositoryValidationsListingsPaginationAndConsolidatedClientReport(): void
    {
        $owner = User::factory()->create(['email' => 'owner-consolidated@example.test']);
        $outsider = User::factory()->create(['email' => 'outsider@example.test']);
        $this->seedOwnerOrganization($owner);
        $this->seedOwnerOrganization($outsider);

        $clientId = (int) DB::table('clients')->insertGetId(['user_id' => $owner->id, 'name' => 'Cliente Consolidado']);
        $otherClientId = (int) DB::table('clients')->insertGetId(['user_id' => $outsider->id, 'name' => 'Cliente Externo']);

        $accountConnected = (int) DB::table('whatsapp_accounts')->insertGetId([
            'client_id' => $clientId,
            'connection_id' => 'conn-consolidated-1',
            'display_name' => 'Ativo',
            'phone_number' => '5511911111111',
            'connection_status' => 'connected',
        ]);
        DB::table('whatsapp_accounts')->insert([
            'client_id' => $clientId,
            'connection_id' => 'conn-consolidated-2',
            'display_name' => 'Desconectado',
            'phone_number' => '5511922222222',
            'connection_status' => 'disconnected',
        ]);
        $otherAccount = (int) DB::table('whatsapp_accounts')->insertGetId([
            'client_id' => $otherClientId,
            'connection_id' => 'conn-other-1',
            'display_name' => 'Externo',
            'phone_number' => '5511933333333',
            'connection_status' => 'connected',
        ]);

        $campaignId = (int) DB::table('campaigns')->insertGetId([
            'client_id' => $clientId,
            'whatsapp_account_id' => $accountConnected,
            'name' => 'Campanha Principal',
            'message_text' => 'Olá',
            'status' => 'active',
            'audience_type' => 'groups',
            'structure_type' => 'community',
            'group_name' => 'VIP',
            'group_capacity' => 100,
        ]);
        $otherCampaignId = (int) DB::table('campaigns')->insertGetId([
            'client_id' => $otherClientId,
            'whatsapp_account_id' => $otherAccount,
            'name' => 'Campanha Alheia',
            'message_text' => 'Olá',
            'status' => 'active',
            'audience_type' => 'groups',
            'structure_type' => 'community',
            'group_name' => 'Outro',
            'group_capacity' => 100,
        ]);

        $repository = $this->app->make(ReportRepository::class);

        try {
            $repository->create($outsider->id, $clientId, null, 'Negado', '2026-08-01', '2026-08-10', ['summary']);
            self::fail('Expected LogicException for unauthorized client.');
        } catch (LogicException $exception) {
            self::assertSame('Selecione um cliente válido.', $exception->getMessage());
        }

        try {
            $repository->create($owner->id, $clientId, $otherCampaignId, 'Cruzado', '2026-08-01', '2026-08-10', ['summary']);
            self::fail('Expected LogicException for cross-client campaign.');
        } catch (LogicException $exception) {
            self::assertSame('A campanha selecionada não pertence a este cliente.', $exception->getMessage());
        }

        try {
            $repository->create($owner->id, $clientId, $campaignId, 'Sem seções', '2026-08-01', '2026-08-10', ['invalid_section']);
            self::fail('Expected LogicException for empty sections.');
        } catch (LogicException $exception) {
            self::assertSame('Escolha pelo menos uma seção para o relatório.', $exception->getMessage());
        }

        self::assertSame(['summary', 'health'], ReportRepository::sections(['sections_json' => ['summary', 'health', 'summary', 'unknown']]));
        self::assertSame([], ReportRepository::sections(['sections_json' => '{invalid-json']));

        // Seed 12 communities (11 operational + 1 failed, with one near capacity >= 90%) and automations.
        $firstCommunityId = 0;
        for ($i = 1; $i <= 12; $i++) {
            $instanceId = (int) DB::table('campaign_community_instances')->insertGetId([
                'campaign_id' => $campaignId,
                'community_jid' => sprintf('1200000009%02d@g.us', $i),
                'community_sequence' => $i,
                'community_name' => 'Comunidade ' . $i,
                'member_count' => $i === 1 ? 95 : ($i === 12 ? 0 : 40),
                'status' => $i === 12 ? 'failed' : ($i === 1 ? 'full' : 'active'),
            ]);
            if ($i === 1) {
                $firstCommunityId = $instanceId;
            }
        }

        DB::table('campaign_community_member_events')->insert([
            [
                'campaign_id' => $campaignId,
                'community_instance_id' => $firstCommunityId,
                'community_jid' => '120000000901@g.us',
                'group_jid' => '120000000999@g.us',
                'group_name' => 'Grupo 1',
                'participant_hash' => hash('sha256', 'prev-add'),
                'event_type' => 'add',
                'event_key' => hash('sha256', 'prev-ev-1'),
                'occurred_at' => '2026-07-28 15:00:00',
            ],
            [
                'campaign_id' => $campaignId,
                'community_instance_id' => $firstCommunityId,
                'community_jid' => '120000000901@g.us',
                'group_jid' => '120000000999@g.us',
                'group_name' => 'Grupo 1',
                'participant_hash' => hash('sha256', 'curr-add-1'),
                'event_type' => 'add',
                'event_key' => hash('sha256', 'curr-ev-1'),
                'occurred_at' => '2026-08-03 15:00:00',
            ],
            [
                'campaign_id' => $campaignId,
                'community_instance_id' => $firstCommunityId,
                'community_jid' => '120000000901@g.us',
                'group_jid' => '120000000999@g.us',
                'group_name' => 'Grupo 1',
                'participant_hash' => hash('sha256', 'curr-add-2'),
                'event_type' => 'add',
                'event_key' => hash('sha256', 'curr-ev-2'),
                'occurred_at' => '2026-08-03 16:00:00',
            ],
        ]);

        $existingContact = (int) DB::table('contacts')->insertGetId([
            'client_id' => $clientId,
            'name' => 'Antigo',
            'phone' => '5511944444444',
            'phone_normalized' => '5511944444444',
            'created_at' => '2026-06-01 10:00:00',
        ]);
        DB::table('contact_campaigns')->insert([
            'contact_id' => $existingContact,
            'campaign_id' => $campaignId,
            'source_campaign_id' => $campaignId,
            'campaign_name_snapshot' => 'Campanha Principal',
            'first_seen_at' => '2026-08-03 16:05:00',
        ]);
        DB::table('contact_communities')->insert([
            'contact_id' => $existingContact,
            'community_instance_id' => $firstCommunityId,
            'source_community_id' => $firstCommunityId,
            'community_name_snapshot' => 'Comunidade 1',
            'first_seen_at' => '2026-08-03 16:05:00',
        ]);

        $broadcastPartial = (int) DB::table('campaign_broadcasts')->insertGetId([
            'campaign_id' => $campaignId,
            'message_text' => 'Parcial',
            'delivery_mode' => 'now',
            'status' => 'partially_sent',
            'target_count' => 3,
            'created_at' => '2026-08-04 14:00:00',
            'updated_at' => '2026-08-04 14:10:00',
        ]);
        DB::table('campaign_broadcasts')->insert([
            'campaign_id' => $campaignId,
            'message_text' => 'Pendente confirmação',
            'delivery_mode' => 'now',
            'status' => 'unconfirmed',
            'target_count' => 1,
            'created_at' => '2026-08-05 14:00:00',
            'updated_at' => '2026-08-05 14:10:00',
        ]);
        DB::table('campaign_broadcast_targets')->insert([
            [
                'broadcast_id' => $broadcastPartial,
                'community_instance_id' => $firstCommunityId,
                'community_jid' => '120000000901@g.us',
                'status' => 'sent',
                'sent_at' => '2026-08-04 14:02:00',
                'created_at' => '2026-08-04 14:00:00',
                'updated_at' => '2026-08-04 14:02:00',
            ],
        ]);

        $automationId = (int) DB::table('automations')->insertGetId([
            'client_id' => $clientId,
            'name' => 'Boas-vindas VIP',
            'status' => 'active',
            'trigger_type' => 'manual',
            'draft_workflow_json' => '{"nodes":[]}',
            'created_by' => $owner->id,
        ]);
        DB::table('automation_executions')->insert([
            [
                'public_id' => 'exec-1',
                'automation_id' => $automationId,
                'client_id' => $clientId,
                'workflow_version' => 1,
                'workflow_json' => '{"nodes":[]}',
                'status' => 'succeeded',
                'trigger_type' => 'manual',
                'trigger_payload_json' => '{}',
                'context_json' => '{}',
                'created_at' => '2026-08-04 15:00:00',
                'updated_at' => '2026-08-04 15:00:05',
            ],
            [
                'public_id' => 'exec-2',
                'automation_id' => $automationId,
                'client_id' => $clientId,
                'workflow_version' => 1,
                'workflow_json' => '{"nodes":[]}',
                'status' => 'failed',
                'trigger_type' => 'manual',
                'trigger_payload_json' => '{}',
                'context_json' => '{}',
                'created_at' => '2026-08-04 16:00:00',
                'updated_at' => '2026-08-04 16:00:05',
            ],
        ]);

        $consolidatedId = $repository->create(
            $owner->id,
            $clientId,
            null,
            'Consolidado Agosto',
            '2026-08-01',
            '2026-08-07',
            ReportRepository::SECTIONS,
        );
        $campaignReportId = $repository->create(
            $owner->id,
            $clientId,
            $campaignId,
            'Campanha Agosto',
            '2026-08-01',
            '2026-08-07',
            ['summary', 'health'],
        );
        $repository->markFailed($campaignReportId, $owner->id, 'Erro técnico simulado');

        self::assertCount(2, $repository->allForUser($owner->id));
        self::assertCount(0, $repository->allForUser($outsider->id));
        // Campaign-less reports are intentionally excluded from allForClientOwned.
        $clientScoped = $repository->allForClientOwned($clientId, $owner->id);
        self::assertCount(1, $clientScoped);
        self::assertSame($campaignReportId, (int) $clientScoped[0]['id']);
        self::assertSame('failed', $clientScoped[0]['status']);

        $paginated = $repository->paginateForCampaignOwned($clientId, $campaignId, $owner->id, 1, 10);
        self::assertSame(1, $paginated['total']);
        self::assertCount(1, $paginated['items']);
        self::assertSame(0, $repository->paginateForCampaignOwned($clientId, $campaignId, $outsider->id, 1, 10)['total']);

        $consolidatedRow = $repository->findOwned($consolidatedId, $owner->id);
        self::assertIsArray($consolidatedRow);

        $service = $this->app->make(ReportService::class);
        $renderer = $this->app->make(ReportRenderer::class);
        $generated = $service->generate($consolidatedRow);

        self::assertSame(100.0, $generated['summary']['new_members_change']);
        self::assertSame(2, $generated['communities']['hidden_count']);
        self::assertSame(1, $generated['communities']['near_capacity_count']);
        self::assertSame(1, $generated['communities']['failed_count']);
        self::assertSame(1, $generated['contacts']['existing']);
        self::assertSame(0, $generated['contacts']['new']);
        self::assertSame(2, $generated['automations']['executions']);
        self::assertSame(50.0, $generated['automations']['success_rate']);
        self::assertLessThan(100, $generated['health']['score']);
        self::assertCount(2, $generated['incidents']);

        $fullHtml = $renderer->renderStandalone($generated);
        self::assertStringContainsString('Boas-vindas VIP', $fullHtml);
        self::assertStringContainsString('outras Comunidades', $fullHtml);
        self::assertStringContainsString('Disparo concluído parcialmente', $fullHtml);
        self::assertStringContainsString('Confirmação de envio pendente', $fullHtml);
        self::assertDoesNotMatchRegularExpression(
            '/reports\.(?:document|service|renderer|view|status|library)\.[a-z][a-z0-9_.]+/',
            $fullHtml,
        );
    }

    public function testResolvePeriodPresetsAndValidationBoundaries(): void
    {
        foreach (['today', 'yesterday', 'last_7_days', 'this_month', 'previous_month', 'last_30_days'] as $preset) {
            $resolved = ReportService::resolvePeriod($preset, null, null, 'America/Sao_Paulo');
            self::assertLessThanOrEqual($resolved['end'], $resolved['start']);
        }

        try {
            ReportService::resolvePeriod('custom', '2026-08-10', '2026-08-01', 'America/Sao_Paulo');
            self::fail('Expected invalid_date_order.');
        } catch (LogicException $e) {
            self::assertSame(__('reports.service.invalid_date_order'), $e->getMessage());
        }

        try {
            ReportService::resolvePeriod('custom', '2020-01-01', '2023-01-01', 'America/Sao_Paulo');
            self::fail('Expected period_too_long.');
        } catch (LogicException $e) {
            self::assertSame(__('reports.service.period_too_long'), $e->getMessage());
        }

        $tomorrow = (new DateTimeImmutable('tomorrow', new DateTimeZone('America/Sao_Paulo')))->format('Y-m-d');
        try {
            ReportService::resolvePeriod('custom', $tomorrow, $tomorrow, 'America/Sao_Paulo');
            self::fail('Expected future_end_date.');
        } catch (LogicException $e) {
            self::assertSame(__('reports.service.future_end_date'), $e->getMessage());
        }

        try {
            ReportService::resolvePeriod('custom', '2026-02-30', '2026-03-01', 'America/Sao_Paulo');
            self::fail('Expected invalid_dates.');
        } catch (LogicException $e) {
            self::assertSame(__('reports.service.invalid_dates'), $e->getMessage());
        }
    }

    public function testPdfServiceSubprocessRendersValidPdfAndHandlesSmallOutputErrorsAndTimeouts(): void
    {
        $owner = User::factory()->create(['email' => 'pdf-owner@example.test']);
        $this->seedOwnerOrganization($owner);
        $clientId = (int) DB::table('clients')->insertGetId(['user_id' => $owner->id, 'name' => 'Cliente PDF']);

        $repository = $this->app->make(ReportRepository::class);
        $reportId = $repository->create($owner->id, $clientId, null, 'PDF Teste', '2026-08-01', '2026-08-05', ['summary', 'health']);
        $repository->markCompleted($reportId, $owner->id);
        $report = $repository->findForSignedRender($reportId);
        self::assertIsArray($report);

        $tempDir = sys_get_temp_dir() . '/grupizo-pdf-tests-' . bin2hex(random_bytes(6));
        mkdir($tempDir, 0700, true);

        $okScript = $tempDir . '/ok.py';
        file_put_contents(
            $okScript,
            "import sys\nhtml = sys.stdin.read()\nassert 'PDF Teste' in html\nopen(sys.argv[1], 'wb').write(b'%PDF-1.4\\n' + b'0' * 1200)\n",
        );

        $smallScript = $tempDir . '/small.py';
        file_put_contents(
            $smallScript,
            "import sys\nsys.stderr.write('WeasyPrint mock failure detail')\nopen(sys.argv[1], 'wb').write(b'tiny')\n",
        );

        $slowScript = $tempDir . '/slow.py';
        file_put_contents(
            $slowScript,
            "import sys, time\nsys.stdin.read()\ntime.sleep(2)\n",
        );

        $db = $this->app->make(DatabaseManager::class);
        $reportService = new ReportService($db, new WhatsAppAccountRepository($db));
        $renderer = $this->app->make(ReportRenderer::class);
        $keys = $this->app->make(AppKeyResolver::class);

        try {
            $okPdfService = new ReportPdfService(
                keys: $keys,
                service: $reportService,
                renderer: $renderer,
                pythonBinary: (PHP_OS_FAMILY === 'Windows' ? 'python' : 'python3'),
                scriptPath: $okScript,
                storageDirectory: $tempDir . '/out',
                timeoutSeconds: 5.0,
            );
            $pdfPath = $okPdfService->render($report);
            self::assertFileExists($pdfPath);
            self::assertGreaterThanOrEqual(1000, filesize($pdfPath));
            self::assertStringStartsWith('%PDF-1.4', (string) file_get_contents($pdfPath));
            @unlink($pdfPath);

            $failingPdfService = new ReportPdfService(
                keys: $keys,
                service: $reportService,
                renderer: $renderer,
                pythonBinary: (PHP_OS_FAMILY === 'Windows' ? 'python' : 'python3'),
                scriptPath: $smallScript,
                storageDirectory: $tempDir . '/out',
                timeoutSeconds: 5.0,
            );
            try {
                $failingPdfService->render($report);
                self::fail('Expected RuntimeException when output PDF is smaller than 1000 bytes.');
            } catch (RuntimeException $exception) {
                self::assertStringContainsString('WeasyPrint mock failure detail', $exception->getMessage());
            }

            $timeoutPdfService = new ReportPdfService(
                keys: $keys,
                service: $reportService,
                renderer: $renderer,
                pythonBinary: (PHP_OS_FAMILY === 'Windows' ? 'python' : 'python3'),
                scriptPath: $slowScript,
                storageDirectory: $tempDir . '/out',
                timeoutSeconds: 0.1,
            );
            try {
                $timeoutPdfService->render($report);
                self::fail('Expected RuntimeException on PDF timeout.');
            } catch (RuntimeException $exception) {
                self::assertSame('A geração do PDF excedeu o tempo permitido.', $exception->getMessage());
            }

            self::assertSame([], glob($tempDir . '/out/*.pdf') ?: []);
        } finally {
            foreach (glob($tempDir . '/out/*') ?: [] as $file) {
                @unlink($file);
            }
            @rmdir($tempDir . '/out');
            @unlink($okScript);
            @unlink($smallScript);
            @unlink($slowScript);
            @rmdir($tempDir);
        }
    }
}
