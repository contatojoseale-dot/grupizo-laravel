<?php

declare(strict_types=1);

namespace Tests\Feature\Campaigns;

use App\Domain\Campaigns\CampaignRepository;
use Illuminate\Support\Facades\DB;
use LogicException;
use Tests\Support\CampaignFixtures;
use Tests\Support\TruncatesDatabase;
use Tests\TestCase;

/**
 * Fluxos principais do CampaignRepository portado (antes app/CampaignRepository.php), no PostgreSQL.
 */
final class CampaignRepositoryFlowTest extends TestCase
{
    use CampaignFixtures;
    use TruncatesDatabase;

    private function repository(): CampaignRepository
    {
        return app(CampaignRepository::class);
    }

    public function testDraftLifecycleListingAndLogicalDeletion(): void
    {
        $workspace = $this->campaignWorkspace();
        $userId = (int) $workspace['owner']->id;

        $campaignId = $this->repository()->createDraft($userId, $workspace['client'], $workspace['primary'], 'Campanha Rascunho', null);
        $campaign = $this->repository()->forUser($campaignId, $userId);
        self::assertIsArray($campaign);
        self::assertSame('draft', $campaign['status']);
        self::assertSame('Campanha Rascunho', $campaign['name']);
        self::assertTrue(DB::table('campaign_whatsapp_accounts')->where(['campaign_id' => $campaignId, 'whatsapp_account_id' => $workspace['primary'], 'is_primary' => true])->exists());

        self::assertTrue($this->repository()->updateDetails($campaignId, $userId, 'Campanha Renomeada', null, false));
        self::assertSame('Campanha Renomeada', $this->repository()->forUser($campaignId, $userId)['name'] ?? null);

        $page = $this->repository()->paginateForUser($userId, ['search' => 'Renomeada', 'client_id' => $workspace['client'], 'status' => 'draft', 'structure' => null, 'sort' => 'alphabetical', 'page' => 1, 'per_page' => 10]);
        self::assertSame(1, $page['total']);
        self::assertSame('Campanha Renomeada', $page['items'][0]['name']);
        $empty = $this->repository()->paginateForUser($userId, ['search' => 'Inexistente', 'client_id' => $workspace['client'], 'status' => null, 'structure' => null, 'sort' => 'recent', 'page' => 1, 'per_page' => 10]);
        self::assertSame(0, $empty['total']);
        self::assertNotEmpty($this->repository()->summaryForUser($userId, $workspace['client']));
        self::assertCount(1, $this->repository()->allForUser($userId));

        // A exclusão pelo painel apaga a campanha (a exclusão lógica é a do MCP, em CampaignLogicalDeletion).
        self::assertTrue($this->repository()->deleteOwned($campaignId, $userId));
        self::assertFalse($this->repository()->forUser($campaignId, $userId));
        self::assertFalse(DB::table('campaigns')->where('id', $campaignId)->exists());
        self::assertSame([], $this->repository()->allForUser($userId));
    }

    public function testDraftRequiresAConnectedNumberOfTheClient(): void
    {
        $workspace = $this->campaignWorkspace();
        $userId = (int) $workspace['owner']->id;

        $this->expectException(LogicException::class);
        $this->repository()->createDraft($userId, $workspace['client'], $workspace['foreignAccount'], 'Campanha Inválida', null);
    }

    public function testOtherUsersCannotReadOrDeleteTheCampaign(): void
    {
        $workspace = $this->campaignWorkspace();
        ['campaign' => $campaignId] = $this->activeCommunityCampaign($workspace);
        $strangerId = (int) DB::table('users')->where('email', 'campanhas-alheio@example.test')->value('id');

        self::assertFalse($this->repository()->forUser($campaignId, $strangerId));
        self::assertFalse($this->repository()->deleteOwned($campaignId, $strangerId));
        self::assertSame([], $this->repository()->communityInstancesForUser($campaignId, $strangerId));
    }

    public function testCommunityInstancesInvitesAndEntryPause(): void
    {
        $workspace = $this->campaignWorkspace();
        $userId = (int) $workspace['owner']->id;
        ['campaign' => $campaignId, 'instance' => $instanceId] = $this->activeCommunityCampaign($workspace);

        $instances = $this->repository()->communityInstancesForUser($campaignId, $userId);
        self::assertCount(1, $instances);
        self::assertSame(self::COMMUNITY_JID, $instances[0]['community_jid']);
        self::assertIsArray($this->repository()->communityInstanceForUser($instanceId, $campaignId, $userId));

        self::assertTrue($this->repository()->updateCommunityInstanceInviteForUser($instanceId, $campaignId, $userId, 'https://chat.whatsapp.com/NovoConvite0001'));
        self::assertSame('https://chat.whatsapp.com/NovoConvite0001', DB::table('campaign_community_instances')->where('id', $instanceId)->value('invite_url'));
        try {
            $this->repository()->updateCommunityInstanceInviteForUser($instanceId, $campaignId, $userId, 'https://example.test/invalido');
            self::fail('Um convite inválido foi aceito.');
        } catch (LogicException) {
        }

        $this->repository()->setCommunityEntriesPaused($instanceId, $campaignId, $userId, true);
        self::assertTrue((bool) DB::table('campaign_community_instances')->where('id', $instanceId)->value('entries_paused'));
        $this->repository()->setCommunityEntriesPaused($instanceId, $campaignId, $userId, false);
        self::assertFalse((bool) DB::table('campaign_community_instances')->where('id', $instanceId)->value('entries_paused'));

        $this->repository()->updateCommunityMemberCountForUser($instanceId, $campaignId, $userId, 42);
        self::assertSame(42, (int) DB::table('campaign_community_instances')->where('id', $instanceId)->value('member_count'));
        self::assertContains(self::COMMUNITY_JID, $this->repository()->activeCommunityJidsForConnector(self::PRIMARY_CONNECTION));
        self::assertContains(self::COMMUNITY_JID, $this->repository()->assignedCommunityJidsForUser($userId));
    }

    public function testImmediateBroadcastIsFinalizedFromTheConnectorResults(): void
    {
        $workspace = $this->campaignWorkspace();
        $userId = (int) $workspace['owner']->id;
        ['campaign' => $campaignId, 'instance' => $instanceId] = $this->activeCommunityCampaign($workspace);
        $instances = $this->repository()->activeCommunityInstancesForBroadcast($campaignId, $userId, [$instanceId]);
        self::assertCount(1, $instances);

        $broadcastId = $this->repository()->createBroadcast($campaignId, $userId, '  Olá, comunidade!  ', null, 'now', 'sending', null, $instances);
        self::assertSame('Olá, comunidade!', DB::table('campaign_broadcasts')->where('id', $broadcastId)->value('message_text'));

        $summary = $this->repository()->finalizeImmediateBroadcast($broadcastId, $campaignId, $userId, [[
            'communityId' => self::COMMUNITY_JID, 'status' => 'sent', 'connectionId' => self::PRIMARY_CONNECTION,
            'destinationId' => '120363000000000099@g.us', 'messageId' => 'MSG-0001',
        ]]);
        self::assertSame(['sent' => 1, 'failed' => 0], $summary);

        $page = $this->repository()->broadcastsForUser($campaignId, $userId);
        self::assertNotEmpty($page['items'] ?? $page);
        $detail = $this->repository()->broadcastDetailForUser($broadcastId, $campaignId, $userId);
        self::assertIsArray($detail);
        self::assertNotSame([], $this->repository()->revocableBroadcastTargets($detail));
    }

    public function testBroadcastValidationRules(): void
    {
        $workspace = $this->campaignWorkspace();
        $userId = (int) $workspace['owner']->id;
        ['campaign' => $campaignId, 'instance' => $instanceId] = $this->activeCommunityCampaign($workspace);
        $instances = $this->repository()->activeCommunityInstancesForBroadcast($campaignId, $userId, [$instanceId]);

        $invalid = [
            fn () => $this->repository()->createBroadcast($campaignId, $userId, 'Texto', null, 'agora', 'sending', null, $instances),
            fn () => $this->repository()->createBroadcast($campaignId, $userId, '   ', null, 'now', 'sending', null, $instances),
            fn () => $this->repository()->createBroadcast($campaignId, $userId, 'Texto', null, 'now', 'sending', null, []),
            fn () => $this->repository()->createBroadcast($campaignId, $userId, 'Enquete', null, 'now', 'sending', null, $instances, false, ['Sim']),
            fn () => $this->repository()->createBroadcast($campaignId, $userId, 'Texto', null, 'now', 'sending', null, [['id' => $instanceId, 'community_jid' => self::SECOND_COMMUNITY_JID, 'community_name' => 'Outra', 'community_sequence' => 1]]),
        ];
        foreach ($invalid as $index => $call) {
            try {
                $call();
                self::fail('Disparo inválido aceito no caso ' . $index . '.');
            } catch (LogicException) {
            }
        }
        self::assertSame(0, DB::table('campaign_broadcasts')->count());
    }

    public function testPollVotesAreSynchronizedAndExported(): void
    {
        $workspace = $this->campaignWorkspace();
        $userId = (int) $workspace['owner']->id;
        ['campaign' => $campaignId, 'instance' => $instanceId] = $this->activeCommunityCampaign($workspace);
        $instances = $this->repository()->activeCommunityInstancesForBroadcast($campaignId, $userId, [$instanceId]);

        $pollId = $this->repository()->createPollBroadcast($campaignId, $userId, 'Qual horário?', ['Manhã', 'Tarde', 'Noite'], 1, 'now', 'sending', null, $instances);
        $this->repository()->finalizeImmediateBroadcast($pollId, $campaignId, $userId, [[
            'communityId' => self::COMMUNITY_JID, 'status' => 'sent', 'connectionId' => self::PRIMARY_CONNECTION,
            'destinationId' => '120363000000000099@g.us', 'messageId' => 'POLL-0001',
        ]]);

        $vote = [
            'messageId' => 'POLL-0001', 'destinationJid' => '120363000000000099@g.us', 'participantJid' => '5511988887777@s.whatsapp.net',
            'participantPhone' => '+55 11 98888-7777', 'participantName' => 'Maria', 'selectedOptions' => ['Tarde'],
            'votedAt' => gmdate('Y-m-d\TH:i:s\Z'),
        ];
        self::assertTrue($this->repository()->synchronizePollResponse(self::PRIMARY_CONNECTION, $vote));
        self::assertFalse($this->repository()->synchronizePollResponse(self::PRIMARY_CONNECTION, ['messageId' => ''] + $vote));
        self::assertFalse($this->repository()->synchronizePollResponse(self::PRIMARY_CONNECTION, ['votedAt' => '2999-01-01T00:00:00Z'] + $vote));

        $polls = $this->repository()->pollsForUser($campaignId, $userId);
        self::assertNotEmpty($polls['items'] ?? $polls);
        $details = $this->repository()->pollDetailsForUser($pollId, $campaignId, $userId);
        self::assertIsArray($details);
        $export = $this->repository()->pollResponsesForExport($pollId, $campaignId, $userId);
        self::assertIsArray($export);
        self::assertStringContainsString('Maria', (string) json_encode($export, JSON_UNESCAPED_UNICODE));
    }

    public function testDraftAndScheduledBroadcasts(): void
    {
        $workspace = $this->campaignWorkspace();
        $userId = (int) $workspace['owner']->id;
        ['campaign' => $campaignId, 'instance' => $instanceId] = $this->activeCommunityCampaign($workspace);
        $instances = $this->repository()->activeCommunityInstancesForBroadcast($campaignId, $userId, [$instanceId]);

        $draftId = $this->repository()->createBroadcast($campaignId, $userId, 'Rascunho', null, 'draft', 'draft', null, $instances);
        self::assertCount(1, $this->repository()->broadcastDraftsForUser($campaignId, $userId));
        self::assertIsArray($this->repository()->draftBroadcastForUser($draftId, $campaignId, $userId));
        self::assertNull($this->repository()->draftBroadcastImagePathForUser($draftId, $campaignId, $userId));
        self::assertFalse($this->repository()->updateTextDraftIfCurrent($draftId, $campaignId, $userId, 'Outro texto', 'Novo'));
        self::assertTrue($this->repository()->updateTextDraftIfCurrent($draftId, $campaignId, $userId, 'Rascunho', 'Rascunho novo'));
        self::assertTrue($this->repository()->deleteDraftBroadcastForUser($draftId, $campaignId, $userId, 'Rascunho novo'));
        self::assertSame([], $this->repository()->broadcastDraftsForUser($campaignId, $userId));

        $when = gmdate('Y-m-d H:i:s', time() + 86400);
        $scheduledId = $this->repository()->createBroadcast($campaignId, $userId, 'Agendado', null, 'scheduled', 'scheduled', $when, $instances);
        self::assertTrue($this->repository()->markBroadcastScheduled($scheduledId, $campaignId, $userId, 'job-0001'));
        self::assertNotSame([], $this->repository()->pendingSchedulesForUser($campaignId, $userId));
        self::assertIsArray($this->repository()->scheduledBroadcastForUser($scheduledId, $campaignId, $userId));
        self::assertTrue($this->repository()->rescheduleBroadcastForUser($scheduledId, $campaignId, $userId, gmdate('Y-m-d H:i:s', time() + 172800)));
        self::assertTrue($this->repository()->deleteScheduledBroadcastForUser($scheduledId, $campaignId, $userId));

        $failedId = $this->repository()->createBroadcast($campaignId, $userId, 'Falhou', null, 'now', 'sending', null, $instances);
        self::assertTrue($this->repository()->markBroadcastFailed($failedId, $campaignId, $userId));
        $unknownId = $this->repository()->createBroadcast($campaignId, $userId, 'Incerto', null, 'now', 'sending', null, $instances);
        self::assertTrue($this->repository()->markBroadcastUnknown($unknownId, $campaignId, $userId));
    }

    public function testCommunityMemberEventsFeedTheLiveMetrics(): void
    {
        $workspace = $this->campaignWorkspace();
        $userId = (int) $workspace['owner']->id;
        ['campaign' => $campaignId, 'instance' => $instanceId] = $this->activeCommunityCampaign($workspace);

        self::assertNotSame([], $this->repository()->communityLiveMetricsForUser($campaignId, $userId));
        self::assertIsArray($this->repository()->memberExitSummaryForUser($campaignId, $userId));
        self::assertIsArray($this->repository()->memberExitSummaryForCommunityInstance($instanceId, $campaignId, $userId));
        self::assertNotFalse($this->repository()->smartLinkTarget(str_repeat('z', 32)) === false);
    }
}
