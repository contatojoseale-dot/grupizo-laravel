<?php

declare(strict_types=1);

namespace Tests\Feature\Campaigns;

use App\Domain\Clients\ClientContext;
use App\Domain\Media\ManagedMedia;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\Support\CampaignFixtures;
use Tests\Support\TruncatesDatabase;
use Tests\TestCase;

/**
 * Leituras, mídias e exportações que a tela da campanha usa (antes public/api/campaign-*.php,
 * public/api/community-*.php, public/api/operation-progress.php e os arquivos privados em public/campaign-*.php).
 */
final class CampaignEndpointsTest extends TestCase
{
    use CampaignFixtures;
    use TruncatesDatabase;

    private const GET_ROUTES = [
        'campaigns.community-image', 'campaigns.community-instance-image', 'campaigns.broadcast-media', 'campaigns.broadcast-audio',
        'campaigns.evasion', 'campaigns.live-metrics', 'campaigns.link-availability', 'campaigns.community-members', 'campaigns.polls',
        'campaigns.poll', 'campaigns.poll-export', 'campaigns.broadcasts', 'campaigns.broadcast', 'campaigns.operation-progress',
        'campaigns.engagement', 'campaigns.engagement-export', 'campaigns.available-groups', 'campaigns.available-communities',
        'campaigns.community-invite',
    ];

    public function testGuestsAreSentToLogin(): void
    {
        foreach (self::GET_ROUTES as $name) {
            $this->get(route($name, ['campaign' => 1]))->assertRedirect(route('login'));
        }
        $this->post(route('campaigns.broadcast.update', ['campaign' => 1, 'broadcast' => 1]))->assertRedirect(route('login'));
        $this->post(route('campaigns.engagement.tag', ['campaign' => 1]))->assertRedirect(route('login'));
    }

    public function testAnotherClientsCampaignIsNeverExposed(): void
    {
        $workspace = $this->campaignWorkspace();
        $foreign = $this->activeCommunityCampaign(['client' => $workspace['foreignClient'], 'primary' => $workspace['foreignAccount']], 'Campanha Alheia');
        $broadcast = $this->sentBroadcast($foreign['campaign'], $workspace['foreignAccount'], $foreign['instance']);
        $this->fakeConnector();
        $query = ['campaign' => $foreign['campaign'], 'community' => $foreign['instance'], 'broadcast' => $broadcast, 'poll' => $broadcast, 'kind' => 'image', 'type' => 'broadcast', 'id' => (string) $broadcast];

        foreach (self::GET_ROUTES as $name) {
            $status = $this->asOwner($workspace)->get(route($name, $query))->status();
            self::assertContains($status, [404, 422], $name . ' respondeu ' . $status);
        }
        $this->asOwner($workspace)->post(route('campaigns.broadcast.update', $query), ['action' => 'revoke'])->assertNotFound();
        $this->asOwner($workspace)->postJson(route('campaigns.engagement.tag', $query), ['tag_id' => 1, 'member_ids' => [1]])->assertStatus(422);
        self::assertNull(DB::table('campaign_broadcasts')->where('id', $broadcast)->value('revoked_at'));
    }

    public function testEvasionPollsAndBroadcastsAnswerForTheCampaignOwner(): void
    {
        $workspace = $this->campaignWorkspace();
        $campaign = $this->activeCommunityCampaign($workspace);
        $this->sentBroadcast($campaign['campaign'], $workspace['primary'], $campaign['instance']);
        $this->fakeConnector();

        $this->asOwner($workspace)->get(route('campaigns.evasion', ['campaign' => $campaign['campaign']]))
            ->assertOk()->assertHeader('Cache-Control')->assertJsonStructure(['departures', 'period_days']);
        $this->asOwner($workspace)->get(route('campaigns.broadcasts', ['campaign' => $campaign['campaign']]))->assertOk();
        $this->asOwner($workspace)->get(route('campaigns.polls', ['campaign' => $campaign['campaign']]))->assertOk();
        $this->asOwner($workspace)->get(route('campaigns.live-metrics', ['campaign' => $campaign['campaign']]))
            ->assertOk()->assertHeader('Content-Type', 'text/event-stream; charset=utf-8');
        $this->asOwner($workspace)->getJson(route('campaigns.live-metrics', ['campaign' => $campaign['campaign']]))
            ->assertOk()->assertHeader('Content-Type', 'application/json')
            ->assertJsonStructure(['members', 'departures', 'communities', 'unchecked']);
    }

    public function testBroadcastDetailListsTheDeliveryOfEachCommunity(): void
    {
        $workspace = $this->campaignWorkspace();
        $campaign = $this->activeCommunityCampaign($workspace);
        $broadcast = $this->sentBroadcast($campaign['campaign'], $workspace['primary'], $campaign['instance']);
        $this->fakeConnector();

        $this->asOwner($workspace)->get(route('campaigns.broadcast', ['campaign' => $campaign['campaign'], 'broadcast' => $broadcast]))
            ->assertOk()
            ->assertJsonPath('id', $broadcast)
            ->assertJsonPath('message_text', 'Oferta da semana')
            ->assertJsonPath('is_poll', false)
            ->assertJsonPath('targets.0.name', 'Comunidade VIP 1')
            ->assertJsonPath('targets.0.status', 'sent');
        $this->asOwner($workspace)->post(route('campaigns.broadcast.update', ['campaign' => $campaign['campaign'], 'broadcast' => $broadcast]), ['action' => 'explodir'])
            ->assertStatus(400);
    }

    public function testOperationProgressFallsBackToTheStoredDeliveryWhenTheConnectorIsDown(): void
    {
        $workspace = $this->campaignWorkspace();
        $campaign = $this->activeCommunityCampaign($workspace);
        $broadcast = $this->sentBroadcast($campaign['campaign'], $workspace['primary'], $campaign['instance']);
        $this->fakeConnector();

        $this->asOwner($workspace)->get(route('campaigns.operation-progress', ['campaign' => $campaign['campaign'], 'type' => 'broadcast', 'id' => (string) $broadcast]))
            ->assertOk()
            ->assertExactJson(['type' => 'broadcast', 'total' => 1, 'processed' => 1, 'succeeded' => 1, 'failed' => 0, 'unconfirmed' => 0, 'terminal' => true, 'status' => 'completed']);
        $this->asOwner($workspace)->get(route('campaigns.operation-progress', ['campaign' => $campaign['campaign'], 'type' => 'broadcast', 'id' => 'abc']))
            ->assertStatus(400)->assertJson(['error' => 'invalid_request']);
        $this->asOwner($workspace)->get(route('campaigns.operation-progress', ['campaign' => $campaign['campaign'], 'type' => 'model', 'id' => 'operacao-inexistente']))
            ->assertNotFound();
    }

    public function testBroadcastProgressWaitsForTheStoredDeliveryStatus(): void
    {
        $workspace = $this->campaignWorkspace();
        $campaign = $this->activeCommunityCampaign($workspace);
        $broadcast = $this->sentBroadcast($campaign['campaign'], $workspace['primary'], $campaign['instance']);
        $stored = DB::table('campaign_broadcasts')->where('id', $broadcast);
        $stored->update(['status' => 'sending']);
        $this->fakeConnector([
            'broadcast_progress' => [
                'status' => 'completed',
                'results' => [['status' => 'confirmed']],
            ],
        ]);
        $url = route('campaigns.operation-progress', ['campaign' => $campaign['campaign'], 'type' => 'broadcast', 'id' => (string) $broadcast]);

        $this->asOwner($workspace)->get($url)->assertOk()->assertJsonPath('succeeded', 1)->assertJsonPath('terminal', false);
        $stored->update(['status' => 'completed']);
        $this->asOwner($workspace)->get($url)->assertOk()->assertJsonPath('terminal', true);
    }

    public function testLinkAvailabilityNormalizesTheAddress(): void
    {
        $workspace = $this->campaignWorkspace();
        $campaign = $this->activeCommunityCampaign($workspace);
        $this->fakeConnector();

        $this->asOwner($workspace)->get(route('campaigns.link-availability', ['campaign' => $campaign['campaign'], 'slug' => 'Promoção de Verão']))
            ->assertOk()
            ->assertJsonPath('available', true)
            ->assertJsonPath('slug', 'promocao-de-verao');
        $this->asOwner($workspace)->get(route('campaigns.link-availability', ['campaign' => 'x']))
            ->assertStatus(422)->assertJsonPath('available', false);
    }

    public function testCommunityMembersAreReadFromWhatsAppAndStored(): void
    {
        $workspace = $this->campaignWorkspace();
        $campaign = $this->activeCommunityCampaign($workspace);
        $this->fakeConnector(['metadata' => ['participants' => 42]]);

        $this->asOwner($workspace)->get(route('campaigns.community-members', ['campaign' => $campaign['campaign'], 'community' => $campaign['instance']]))
            ->assertOk()->assertJsonPath('members', 42)->assertJsonPath('period_days', 30);
        self::assertSame(42, (int) DB::table('campaign_community_instances')->where('id', $campaign['instance'])->value('member_count'));
    }

    public function testCommunityMembersReportsWhenWhatsAppDoesNotAnswer(): void
    {
        $workspace = $this->campaignWorkspace();
        $campaign = $this->activeCommunityCampaign($workspace);
        $this->fakeConnector();

        $this->asOwner($workspace)->get(route('campaigns.community-members', ['campaign' => $campaign['campaign'], 'community' => $campaign['instance']]))
            ->assertStatus(503)->assertJson(['error' => 'metadata_unavailable']);
    }

    public function testCommunityInviteIsRenewedAndStored(): void
    {
        $workspace = $this->campaignWorkspace();
        $campaign = $this->activeCommunityCampaign($workspace);
        $this->fakeConnector(['invite' => ['inviteUrl' => 'https://chat.whatsapp.com/ConviteNovo123']]);

        $this->asOwner($workspace)->get(route('campaigns.community-invite', ['campaign' => $campaign['campaign'], 'community' => $campaign['instance']]))
            ->assertOk()->assertJson(['inviteUrl' => 'https://chat.whatsapp.com/ConviteNovo123']);
        self::assertSame('https://chat.whatsapp.com/ConviteNovo123', DB::table('campaign_community_instances')->where('id', $campaign['instance'])->value('invite_url'));
        self::assertTrue(DB::table('security_audit_log')->where('event_name', 'whatsapp_invite_requested')->exists());
    }

    public function testCommunityInviteAsksToReconnectADisconnectedNumber(): void
    {
        $workspace = $this->campaignWorkspace();
        $campaign = $this->activeCommunityCampaign($workspace);
        $this->fakeConnector(['status' => 'disconnected']);

        $this->asOwner($workspace)->get(route('campaigns.community-invite', ['campaign' => $campaign['campaign'], 'community' => $campaign['instance']]))
            ->assertStatus(422)->assertJson(['error' => __('groups.invite_api.reconnect_update'), 'code' => 'VALIDATION_FAILED']);
    }

    public function testAvailableGroupsSkipGroupsAlreadyInACampaignAndAreSorted(): void
    {
        $workspace = $this->campaignWorkspace();
        $campaign = (int) DB::table('campaigns')->insertGetId([
            'client_id' => $workspace['client'], 'whatsapp_account_id' => $workspace['primary'], 'name' => 'Grupos',
            'message_text' => '', 'status' => 'active', 'audience_type' => 'groups', 'structure_type' => 'group', 'group_name' => 'VIP',
        ]);
        DB::table('campaign_group_instances')->insert([
            'campaign_id' => $campaign, 'group_jid' => '120363000000000009@g.us', 'group_sequence' => 1, 'status' => 'active',
        ]);
        $this->fakeConnector(['groups' => ['groups' => [
            ['groupId' => '120363000000000011@g.us', 'name' => 'zebra', 'memberCount' => 3],
            ['groupId' => '120363000000000009@g.us', 'name' => 'Já usado'],
            ['groupId' => 'invalido', 'name' => 'Inválido'],
            ['groupId' => '120363000000000012@g.us', 'name' => '', 'memberCount' => 'x'],
        ]]]);

        $this->asOwner($workspace)->get(route('campaigns.available-groups', ['campaign' => $campaign]))
            ->assertOk()
            ->assertExactJson(['groups' => [
                ['groupId' => '120363000000000012@g.us', 'name' => 'Grupo sem nome', 'description' => '', 'memberCount' => 0],
                ['groupId' => '120363000000000011@g.us', 'name' => 'zebra', 'description' => '', 'memberCount' => 3],
            ]]);
        // Campanha de Comunidades não lista grupos.
        $community = $this->activeCommunityCampaign($workspace, 'Comunidades');
        $this->asOwner($workspace)->get(route('campaigns.available-groups', ['campaign' => $community['campaign']]))->assertNotFound();
    }

    public function testCampaignMediaIsServedOnlyFromTheManagedDirectories(): void
    {
        $workspace = $this->campaignWorkspace();
        $campaign = $this->activeCommunityCampaign($workspace);
        $media = $this->app->make(ManagedMedia::class);
        $audioDirectory = $media->directoryPath('campaign-voice-note-uploads');
        $audioName = 'voz-' . bin2hex(random_bytes(6)) . '.ogg';
        // Num checkout novo (como no CI) a pasta ainda não existe.
        if (!is_dir($audioDirectory)) {
            mkdir($audioDirectory, 0770, true);
        }
        file_put_contents($audioDirectory . '/' . $audioName, 'OggS' . str_repeat('a', 96));
        $broadcast = $this->sentBroadcast($campaign['campaign'], $workspace['primary'], $campaign['instance'], 'campaign-voice-note-uploads/' . $audioName);
        DB::table('campaigns')->where('id', $campaign['campaign'])->update(['community_image_path' => '../../.env']);
        $this->fakeConnector();

        try {
            $this->asOwner($workspace)->withHeader('Range', 'bytes=0-9')
                ->get(route('campaigns.broadcast-audio', ['campaign' => $campaign['campaign'], 'broadcast' => $broadcast]))
                ->assertStatus(206)
                ->assertHeader('Content-Type', 'audio/ogg')
                ->assertHeader('Content-Range', 'bytes 0-9/100');
            $this->asOwner($workspace)->get(route('campaigns.community-image', ['campaign' => $campaign['campaign']]))->assertNotFound();
        } finally {
            unlink($audioDirectory . '/' . $audioName);
        }
    }

    public function testPollExportEscapesSpreadsheetFormulas(): void
    {
        $workspace = $this->campaignWorkspace();
        $campaign = $this->activeCommunityCampaign($workspace);
        $poll = $this->sentBroadcast($campaign['campaign'], $workspace['primary'], $campaign['instance'], null, ['Sim', 'Não']);
        $target = (int) DB::table('campaign_broadcast_targets')->where('broadcast_id', $poll)->value('id');
        DB::table('campaign_poll_responses')->insert([
            'broadcast_target_id' => $target, 'participant_jid' => '5511999990000@s.whatsapp.net', 'participant_phone' => '5511999990000',
            'participant_name' => '=HYPERLINK("http://mal.example")', 'selected_options_json' => '["Sim"]', 'voted_at' => now(),
        ]);
        $this->fakeConnector();

        $response = $this->asOwner($workspace)->get(route('campaigns.poll-export', ['campaign' => $campaign['campaign'], 'poll' => $poll]))
            ->assertOk()
            ->assertHeader('Content-Type', 'text/csv; charset=UTF-8');
        $csv = $response->streamedContent();
        self::assertStringStartsWith("\xEF\xBB\xBF", $csv);
        self::assertStringContainsString("'=HYPERLINK", $csv);
        self::assertStringContainsString('Sim', $csv);

        $xls = $this->asOwner($workspace)->get(route('campaigns.poll-export', ['campaign' => $campaign['campaign'], 'poll' => $poll, 'format' => 'xls']))
            ->assertOk()->assertHeader('Content-Type', 'application/vnd.ms-excel; charset=UTF-8')->streamedContent();
        self::assertStringContainsString('<caption>Oferta da semana</caption>', $xls);
    }

    /** @param array{owner: \App\Models\User, client: int} $workspace */
    private function asOwner(array $workspace): self
    {
        return $this->actingAs($workspace['owner'])->withSession([ClientContext::SESSION_KEY => $workspace['client']]);
    }

    /** @param list<string>|null $pollOptions */
    private function sentBroadcast(int $campaignId, int $accountId, int $instanceId, ?string $audioPath = null, ?array $pollOptions = null): int
    {
        $broadcast = (int) DB::table('campaign_broadcasts')->insertGetId([
            'campaign_id' => $campaignId, 'whatsapp_account_id' => $accountId, 'message_text' => 'Oferta da semana', 'audio_path' => $audioPath,
            'poll_options_json' => $pollOptions === null ? null : json_encode($pollOptions), 'poll_selectable_count' => $pollOptions === null ? null : 1,
            'delivery_mode' => 'immediate', 'status' => 'completed', 'target_count' => 1, 'completed_at' => now(),
        ]);
        DB::table('campaign_broadcast_targets')->insert([
            'broadcast_id' => $broadcast, 'whatsapp_account_id' => $accountId, 'community_instance_id' => $instanceId,
            'community_jid' => self::COMMUNITY_JID, 'status' => 'sent', 'sent_at' => now(),
        ]);

        return $broadcast;
    }

    /**
     * Conector simulado. Chaves: status (de cada número), metadata, invite e groups. O resto responde 503.
     *
     * @param array<string, mixed> $responses
     */
    private function fakeConnector(array $responses = []): void
    {
        config(['grupizo.whatsapp.connector_url' => 'http://conector.test', 'grupizo.whatsapp.api_token' => str_repeat('t', 40)]);
        Http::fake(static function (HttpRequest $request) use ($responses) {
            $path = (string) parse_url($request->url(), PHP_URL_PATH);
            $body = match (true) {
                str_ends_with($path, '/invite') => $responses['invite'] ?? null,
                str_contains($path, '/broadcast-operations/') => $responses['broadcast_progress'] ?? null,
                str_ends_with($path, '/groups') => $responses['groups'] ?? null,
                preg_match('#/communities/[^/]+$#', $path) === 1 => $responses['metadata'] ?? null,
                preg_match('#^/connections/[a-z0-9]{32}$#', $path) === 1 => ['status' => $responses['status'] ?? 'connected'],
                default => null,
            };

            return $body === null ? Http::response(['error' => 'indisponível'], 503) : Http::response($body);
        });
    }
}
