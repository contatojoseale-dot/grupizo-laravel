<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Domain\Clients\ClientContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\Support\CampaignFixtures;
use Tests\TestCase;

/**
 * Central de tarefas (GET /tasks): só campanhas de clientes que o usuário acessa, só o cliente selecionado, progresso
 * contado a partir do que o backend gravou (ou do conector, para disparos em andamento).
 */
final class TaskCenterTest extends TestCase
{
    use CampaignFixtures;
    use RefreshDatabase;

    private int $nextSequence = 100;

    public function testGuestsAreRedirectedToLogin(): void
    {
        $this->get('/tasks')->assertRedirect(route('login'));
    }

    public function testListsOnlyTheSelectedClientsBroadcastsWithRealCounts(): void
    {
        $workspace = $this->campaignWorkspace();
        $campaign = $this->activeCommunityCampaign($workspace)['campaign'];
        $sending = $this->broadcast($campaign, $workspace['primary'], 'sending', 4, ['sent', 'sent', 'failed', 'pending']);
        $this->broadcast($campaign, $workspace['primary'], 'draft', 1, []);
        $foreignCampaign = (int) DB::table('campaigns')->insertGetId([
            'client_id' => $workspace['foreignClient'], 'whatsapp_account_id' => $workspace['foreignAccount'], 'name' => 'Alheia',
            'message_text' => 'x', 'status' => 'active', 'structure_type' => 'community',
        ]);
        $this->broadcast($foreignCampaign, $workspace['foreignAccount'], 'sending', 2, ['sent', 'sent']);

        $response = $this->asOwner($workspace)->getJson('/tasks')->assertOk()->assertHeader('Cache-Control', 'no-store, private');

        $response->assertJsonCount(1, 'tasks')->assertJsonPath('active', 1);
        $response->assertJsonPath('tasks.0.id', 'broadcast-' . $sending)
            ->assertJsonPath('tasks.0.state', 'running')
            ->assertJsonPath('tasks.0.kind', 'broadcast')
            ->assertJsonPath('tasks.0.total', 4)
            ->assertJsonPath('tasks.0.processed', 3)
            ->assertJsonPath('tasks.0.succeeded', 2)
            ->assertJsonPath('tasks.0.failed', 1)
            ->assertJsonPath('tasks.0.url', route('campaigns.show', ['campaign' => $campaign]));
        self::assertStringNotContainsString('Alheia', (string) $response->getContent());
    }

    public function testMapsStatusesAndHidesFinishedBroadcastsOlderThanADay(): void
    {
        $workspace = $this->campaignWorkspace();
        $campaign = $this->activeCommunityCampaign($workspace)['campaign'];
        $this->broadcast($campaign, $workspace['primary'], 'scheduled', 2, ['pending', 'pending'], now()->subDays(3)->toDateTimeString(), poll: true);
        $this->broadcast($campaign, $workspace['primary'], 'partially_sent', 2, ['sent', 'unconfirmed']);
        $this->broadcast($campaign, $workspace['primary'], 'failed', 1, ['failed']);
        $this->broadcast($campaign, $workspace['primary'], 'completed', 1, ['sent'], now()->subDays(2)->toDateTimeString());

        /** @var list<array{state: string, kind: string, unconfirmed: int}> $tasks */
        $tasks = $this->asOwner($workspace)->getJson('/tasks')->assertOk()->json('tasks');
        $byState = array_column($tasks, null, 'state');
        ksort($byState);

        self::assertSame(['failed', 'issues', 'queued'], array_keys($byState));
        self::assertSame('poll', $byState['queued']['kind']);
        self::assertSame(1, $byState['issues']['unconfirmed']);
    }

    public function testRunningBroadcastUsesTheConnectorsLiveProgress(): void
    {
        config(['grupizo.whatsapp.connector_url' => 'http://connector.test', 'grupizo.whatsapp.api_token' => 'token']);
        Http::fake(['connector.test/*' => Http::response([
            'status' => 'sending',
            'communityIds' => ['1@g.us', '2@g.us', '3@g.us', '4@g.us', '5@g.us'],
            'results' => [['status' => 'confirmed'], ['status' => 'confirmed'], ['status' => 'confirmed'], ['status' => 'failed']],
        ])]);
        $workspace = $this->campaignWorkspace();
        $campaign = $this->activeCommunityCampaign($workspace)['campaign'];
        $this->broadcast($campaign, $workspace['primary'], 'sending', 5, ['pending', 'pending', 'pending', 'pending', 'pending']);

        $this->asOwner($workspace)->getJson('/tasks')->assertOk()
            ->assertJsonPath('tasks.0.total', 5)
            ->assertJsonPath('tasks.0.processed', 4)
            ->assertJsonPath('tasks.0.succeeded', 3)
            ->assertJsonPath('tasks.0.failed', 1);
    }

    public function testSidebarRendersTheTaskCenter(): void
    {
        $workspace = $this->campaignWorkspace();

        $this->asOwner($workspace)->get('/dashboard')->assertOk()
            ->assertSee('popovertarget="task-center"', false)
            ->assertSee('data-url="' . route('tasks.index') . '"', false)
            ->assertSee('"tasks.state_running"', false);
    }

    /**
     * @param array<string, mixed> $workspace
     */
    private function asOwner(array $workspace): self
    {
        return $this->actingAs($workspace['owner'])->withSession([ClientContext::SESSION_KEY => $workspace['client']]);
    }

    /**
     * @param list<string> $targetStatuses
     */
    private function broadcast(int $campaign, int $account, string $status, int $targetCount, array $targetStatuses, ?string $updatedAt = null, bool $poll = false): int
    {
        $id = (int) DB::table('campaign_broadcasts')->insertGetId([
            'campaign_id' => $campaign, 'whatsapp_account_id' => $account, 'message_text' => 'Mensagem', 'delivery_mode' => 'now',
            'status' => $status, 'target_count' => $targetCount, 'poll_options_json' => $poll ? '["A","B"]' : null,
            'updated_at' => $updatedAt ?? now()->toDateTimeString(),
        ]);
        foreach ($targetStatuses as $index => $targetStatus) {
            $instance = (int) DB::table('campaign_community_instances')->insertGetId([
                'campaign_id' => $campaign, 'community_jid' => sprintf('%d%04d@g.us', $id, $index), 'community_sequence' => $this->nextSequence++,
                'community_name' => 'Comunidade ' . $index, 'status' => 'active',
            ]);
            DB::table('campaign_broadcast_targets')->insert([
                'broadcast_id' => $id, 'community_instance_id' => $instance, 'community_jid' => sprintf('%d%04d@g.us', $id, $index), 'status' => $targetStatus,
            ]);
        }

        return $id;
    }
}
