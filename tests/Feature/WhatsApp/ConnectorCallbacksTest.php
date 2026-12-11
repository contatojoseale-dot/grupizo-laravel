<?php

declare(strict_types=1);

namespace Tests\Feature\WhatsApp;

use App\Domain\Automations\AutomationRepository;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\Support\CampaignFixtures;
use Tests\Support\TruncatesDatabase;
use Tests\TestCase;

/**
 * Callbacks assinados do conector (antes public/api/whatsapp-*.php e mcp-schedule-dispatch-guard.php).
 */
final class ConnectorCallbacksTest extends TestCase
{
    use CampaignFixtures;
    use TruncatesDatabase;

    private const TOKEN = 'token-de-callback-do-conector-para-testes-0001';

    protected function setUp(): void
    {
        parent::setUp();
        config(['grupizo.whatsapp.callback_token' => self::TOKEN, 'grupizo.whatsapp.api_token' => 'outro-token']);
    }

    public function testUnsignedForgedOrOversizedCallbacksAreForbidden(): void
    {
        $body = (string) json_encode(['connectionId' => self::PRIMARY_CONNECTION, 'job' => []]);

        $this->call('POST', '/api/whatsapp-broadcast-status.php', [], [], [], ['CONTENT_TYPE' => 'application/json'], $body)
            ->assertForbidden()->assertJson(['error' => 'forbidden']);
        $this->call('POST', '/api/whatsapp-broadcast-status.php', [], [], [], [
            'CONTENT_TYPE' => 'application/json', 'HTTP_X_GRUPIZO_SIGNATURE' => hash_hmac('sha256', $body, 'outro-token'),
        ], $body)->assertForbidden();
        $guardBody = (string) json_encode(['kind' => 'broadcast', 'padding' => str_repeat('a', 4100)]);
        $this->signed('/api/mcp-schedule-dispatch-guard.php', $guardBody)->assertForbidden();
    }

    public function testApiTokenSignsWhenThereIsNoCallbackToken(): void
    {
        config(['grupizo.whatsapp.callback_token' => '']);
        $body = (string) json_encode(['connectionId' => 'x!', 'job' => []]);

        $this->call('POST', '/api/whatsapp-broadcast-status.php', [], [], [], [
            'CONTENT_TYPE' => 'application/json', 'HTTP_X_GRUPIZO_SIGNATURE' => hash_hmac('sha256', $body, 'outro-token'),
        ], $body)->assertStatus(422)->assertJson(['error' => 'invalid_payload']);
    }

    public function testBroadcastStatusValidatesThePayload(): void
    {
        $this->signed('/api/whatsapp-broadcast-status.php', '{nao e json')->assertStatus(422)->assertJson(['error' => 'invalid_json']);
        $this->signed('/api/whatsapp-broadcast-status.php', ['connectionId' => self::PRIMARY_CONNECTION, 'job' => ['jobId' => 'desconhecido']])
            ->assertNotFound()->assertJson(['error' => 'broadcast_not_found']);
        $this->signed('/api/whatsapp-broadcast-status.php', ['connectionId' => self::PRIMARY_CONNECTION, 'job' => [], 'kind' => 'outro'])
            ->assertNotFound();
    }

    public function testReconcileRequestListsTheConnectionsActiveCommunities(): void
    {
        $workspace = $this->campaignWorkspace();
        $this->activeCommunityCampaign($workspace);

        $this->signed('/api/whatsapp-community-member-event.php', ['connectionId' => self::PRIMARY_CONNECTION, 'event' => ['type' => 'reconcile_request']])
            ->assertOk()->assertJson(['communities' => [self::COMMUNITY_JID]]);
    }

    public function testIncomingMessagesWithLidTriggerOnlyMatchingAutomations(): void
    {
        $workspace = $this->campaignWorkspace();
        $repository = app(AutomationRepository::class);
        $client = $workspace['client'];
        $owner = $workspace['owner']->id;
        foreach (['all', 'private', 'groups'] as $origin) {
            $workflow = [
                'schemaVersion' => 1,
                'nodes' => [
                    ['id' => 'trigger', 'type' => 'trigger.whatsapp_message_received', 'name' => 'Mensagem', 'config' => ['origin' => $origin, 'ignore_self' => true]],
                    ['id' => 'stop', 'type' => 'logic.stop', 'name' => 'Encerrar', 'config' => ['reason' => 'Fim']],
                ],
                'edges' => [['source' => 'trigger', 'target' => 'stop', 'branch' => 'default']],
            ];
            $automationIds[$origin] = $repository->create($client, $owner, 'Mensagem ' . $origin, '', $workflow);
            $repository->publish($automationIds[$origin], $client, $owner);
        }

        foreach ([
            ['private', '1003@lid', '1003@lid', null],
            ['private', '5511999990002@s.whatsapp.net', '5511999990002@s.whatsapp.net', '5511999990002'],
            ['groups', self::COMMUNITY_JID, '1003@lid', null],
        ] as $index => [$origin, $target, $participant, $phone]) {
            $messageId = 'fixture-' . $index;
            $this->signed('/api/whatsapp-community-member-event.php', [
                'connectionId' => self::PRIMARY_CONNECTION,
                'event' => [
                    'type' => 'message_received', 'messageId' => $messageId, 'origin' => $origin,
                    'targetJid' => $target, 'participantJid' => $participant, 'occurredAt' => now()->toIso8601String(),
                ],
            ])->assertNoContent();

            $event = DB::table('automation_events')->orderByDesc('id')->first();
            self::assertNotNull($event);
            $payload = json_decode($event->payload_json, true, flags: JSON_THROW_ON_ERROR);
            self::assertSame($messageId, $payload['message_id']);
            self::assertSame($participant, $payload['participant_jid']);
            self::assertSame($phone, $payload['participant_phone']);
            $actualIds = DB::table('automation_executions')->where('event_id', $event->id)->pluck('automation_id')->all();
            self::assertEqualsCanonicalizing([$automationIds['all'], $automationIds[$origin]], $actualIds);
        }
    }

    public function testConnectionEventsUpdateTheNumberStatus(): void
    {
        $workspace = $this->campaignWorkspace();
        $event = static fn (string $type, array $extra = []): array => [
            'connectionId' => self::PRIMARY_CONNECTION,
            'event' => ['type' => $type, 'occurredAt' => now()->toIso8601String(), ...$extra],
        ];

        $this->signed('/api/whatsapp-community-member-event.php', $event('connection_disconnected', ['disconnectCode' => 401]))->assertNoContent();
        self::assertSame('disconnected', DB::table('whatsapp_accounts')->where('id', $workspace['primary'])->value('connection_status'));

        $this->signed('/api/whatsapp-community-member-event.php', $event('connection_connected', ['phoneNumber' => '+55 11 97777-0000']))->assertNoContent();
        $account = DB::table('whatsapp_accounts')->where('id', $workspace['primary'])->first();
        self::assertNotNull($account);
        self::assertSame('connected', $account->connection_status);
        self::assertSame('5511977770000', $account->phone_number);

        $this->signed('/api/whatsapp-community-member-event.php', $event('connection_connected'))->assertNoContent();
        self::assertSame('5511977770000', DB::table('whatsapp_accounts')->where('id', $workspace['primary'])->value('phone_number'));
    }

    public function testMemberEventsAreRecordedAndTimestampsChecked(): void
    {
        $workspace = $this->campaignWorkspace();
        $campaign = $this->activeCommunityCampaign($workspace);
        $member = [
            'type' => 'add', 'communityId' => self::COMMUNITY_JID, 'groupId' => '120363000000000088@g.us', 'memberCount' => 11,
            'participantJid' => '5511988887777@s.whatsapp.net', 'occurredAt' => now()->toIso8601String(),
        ];

        $this->signed('/api/whatsapp-community-member-event.php', ['connectionId' => self::PRIMARY_CONNECTION, 'event' => $member])->assertNoContent();
        self::assertTrue(DB::table('campaign_community_member_events')->where('campaign_id', $campaign['campaign'])->exists());

        $this->signed('/api/whatsapp-community-member-event.php', ['connectionId' => self::PRIMARY_CONNECTION, 'event' => [...$member, 'occurredAt' => now()->subDays(40)->toIso8601String()]])
            ->assertStatus(422)->assertJson(['error' => 'invalid_timestamp']);
        $this->signed('/api/whatsapp-community-member-event.php', ['connectionId' => self::PRIMARY_CONNECTION, 'event' => [...$member, 'occurredAt' => 'ontem']])
            ->assertStatus(422)->assertJson(['error' => 'invalid_payload']);
        $this->signed('/api/whatsapp-community-member-event.php', ['connectionId' => self::PRIMARY_CONNECTION, 'event' => [...$member, 'participantJid' => null]])
            ->assertStatus(422)->assertJson(['error' => 'invalid_payload']);
    }

    public function testBlacklistCheckAnswersOnlyWhenTheParticipantIsBlocked(): void
    {
        $this->campaignWorkspace();

        $this->signed('/api/whatsapp-community-member-event.php', ['connectionId' => self::PRIMARY_CONNECTION, 'event' => [
            'type' => 'blacklist_check', 'groupId' => '120363000000000088@g.us', 'participantJid' => '5511988887777@s.whatsapp.net',
            'occurredAt' => now()->toIso8601String(),
        ]])->assertNoContent();
        $this->signed('/api/whatsapp-community-member-event.php', ['connectionId' => self::PRIMARY_CONNECTION, 'event' => [
            'type' => 'blacklist_check', 'groupId' => 'invalido', 'participantJid' => '5511988887777@s.whatsapp.net', 'occurredAt' => now()->toIso8601String(),
        ]])->assertStatus(422);
    }

    public function testPollResponsesAndEngagementForUnknownBroadcastsAreNotFound(): void
    {
        $this->signed('/api/whatsapp-poll-response.php', ['connectionId' => self::PRIMARY_CONNECTION, 'response' => ['messageId' => 'x']])
            ->assertNotFound()->assertJson(['error' => 'poll_not_found']);
        $this->signed('/api/whatsapp-engagement-event.php', ['connectionId' => self::PRIMARY_CONNECTION, 'event' => ['messageId' => 'x']])
            ->assertNotFound()->assertJson(['error' => 'broadcast_not_found']);
        $this->signed('/api/whatsapp-poll-response.php', ['connectionId' => self::PRIMARY_CONNECTION])->assertStatus(422);
    }

    public function testDispatchGuardAllowsFreeWorkAndRefusesUnknownApprovals(): void
    {
        $this->signed('/api/mcp-schedule-dispatch-guard.php', ['kind' => 'broadcast', 'connectionId' => self::PRIMARY_CONNECTION, 'jobId' => '0b6f9a7e-1c2d-4e5f-8a9b-0c1d2e3f4a5b'])
            ->assertOk()->assertJson(['allowed' => true]);
        $this->signed('/api/mcp-schedule-dispatch-guard.php', ['kind' => 'mcp_photo', 'connectionId' => self::PRIMARY_CONNECTION, 'jobId' => str_repeat('a', 48)])
            ->assertStatus(409)->assertJson(['allowed' => false]);
        $this->signed('/api/mcp-schedule-dispatch-guard.php', ['kind' => 'outro', 'connectionId' => self::PRIMARY_CONNECTION, 'jobId' => 'x'])
            ->assertStatus(422)->assertJson(['error' => 'invalid_payload']);
    }

    /**
     * @param array<mixed>|string $payload
     * @return TestResponse<\Symfony\Component\HttpFoundation\Response>
     */
    private function signed(string $uri, array|string $payload): TestResponse
    {
        $body = is_string($payload) ? $payload : (string) json_encode($payload);

        return $this->call('POST', $uri, [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_GRUPIZO_SIGNATURE' => hash_hmac('sha256', $body, self::TOKEN),
        ], $body);
    }
}
