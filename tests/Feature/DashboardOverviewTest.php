<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Domain\Clients\ClientContext;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\CampaignFixtures;
use Tests\TestCase;

final class DashboardOverviewTest extends TestCase
{
    use CampaignFixtures;
    use RefreshDatabase;

    public function test_operational_panel_and_csv_use_only_the_selected_clients_active_community_events(): void
    {
        $this->travelTo(\Illuminate\Support\Carbon::parse('2026-11-28 12:00:00', 'UTC'));
        $workspace = $this->campaignWorkspace();
        $local = $this->activeCommunityCampaign($workspace, 'Local campaign');
        $otherClient = (int) DB::table('clients')->insertGetId(['user_id' => $workspace['owner']->id, 'name' => 'Second client']);
        $otherAccount = $this->insertAccount($otherClient, str_repeat('c', 32), 'Second number', '5511900000020');
        $other = $this->campaign($otherClient, $otherAccount, 'Other client campaign');
        $foreign = $this->campaign($workspace['foreignClient'], $workspace['foreignAccount'], 'Other company campaign');

        $this->event($local['campaign'], $local['instance'], 'add', '2026-11-28 02:59:59', 'a');
        $this->event($local['campaign'], $local['instance'], 'add', '2026-11-28 03:00:00', 'b');
        $this->event($local['campaign'], $local['instance'], 'add', '2026-11-28 04:00:00', 'c');
        $this->event($local['campaign'], $local['instance'], 'remove', '2026-11-29 02:59:59', 'd');
        $this->event($local['campaign'], $local['instance'], 'remove', '2026-11-29 03:00:00', 'e');
        $this->event($other, $local['instance'], 'add', '2026-11-28 05:00:00', 'f');
        $inactive = (int) DB::table('campaign_community_instances')->insertGetId([
            'campaign_id' => $local['campaign'], 'community_sequence' => 2, 'community_name' => 'Removed', 'status' => 'creating',
            'member_count' => 200,
        ]);
        $this->event($local['campaign'], $inactive, 'remove', '2026-11-28 05:00:00', '0');

        $query = ['campaign' => $other, 'client_id' => $otherClient, 'period' => 'custom', 'from' => '2026-11-28', 'to' => '2026-11-28'];
        $this->actingAs($workspace['owner'])->withSession([ClientContext::SESSION_KEY => $workspace['client']])
            ->get(route('dashboard', $query))
            ->assertOk()->assertSee('Local campaign')->assertDontSee('Other client campaign')->assertDontSee('Other company campaign')
            ->assertDontSee('id="welcome-title"', false)
            ->assertSee('data-chart-entries="2" data-chart-exits="1"', false)
            ->assertSee('9,1%');

        $csv = $this->get(route('dashboard', $query + ['export' => 'csv']));
        $csv->assertOk()->assertDownload('grupizo-dashboard.csv');
        self::assertStringContainsString("2026-11-28,2,1,\n", $csv->streamedContent());

        $this->withSession([ClientContext::SESSION_KEY => $otherClient])->get(route('dashboard', ['campaign' => $foreign, 'period' => '7']))
            ->assertOk()->assertSee('Other client campaign')->assertDontSee('Local campaign')->assertDontSee('Other company campaign')
            ->assertSee('data-chart-entries="0" data-chart-exits="0"', false)->assertSee('0,0%');
    }

    public function test_onboarding_remains_for_incomplete_client_and_invalid_dates_fall_back(): void
    {
        $workspace = $this->campaignWorkspace();
        $this->actingAs($workspace['owner'])->get(route('dashboard', ['export' => 'csv']))
            ->assertOk()->assertSee('id="welcome-title"', false)->assertDontSee('id="overview-chart"', false);

        $this->activeCommunityCampaign($workspace);
        $this->get(route('dashboard', ['period' => 'custom', 'from' => '2026-02-30', 'to' => '2026-11-28']))
            ->assertOk()->assertSee('class="overview-filter-error"', false)->assertSee('value="30" selected', false);
        $this->get(route('dashboard', ['period' => '90']))
            ->assertOk()->assertSee('value="90" selected', false);
    }

    public function test_member_cannot_export_an_unassigned_client(): void
    {
        $workspace = $this->campaignWorkspace();
        $this->activeCommunityCampaign($workspace);
        $restricted = User::factory()->create();
        DB::table('organization_members')->insert([
            'organization_id' => $workspace['organization'], 'user_id' => $restricted->id, 'email' => $restricted->email,
            'invited_name' => 'Restricted', 'status' => 'active', 'role' => 'member', 'all_clients' => false,
        ]);
        $this->actingAs($restricted)->withSession([ClientContext::SESSION_KEY => $workspace['client']])
            ->get(route('dashboard', ['export' => 'csv']))
            ->assertOk()->assertSee('id="welcome-title"', false)->assertDontSee('id="overview-chart"', false);
    }

    private function campaign(int $client, int $account, string $name): int
    {
        return (int) DB::table('campaigns')->insertGetId([
            'client_id' => $client, 'whatsapp_account_id' => $account, 'name' => $name, 'message_text' => 'Fixture',
            'status' => 'draft', 'audience_type' => 'groups', 'structure_type' => 'community',
        ]);
    }

    private function event(int $campaign, int $instance, string $type, string $time, string $key): void
    {
        DB::table('campaign_community_member_events')->insert([
            'campaign_id' => $campaign, 'community_instance_id' => $instance, 'community_jid' => self::COMMUNITY_JID,
            'group_jid' => self::SECOND_COMMUNITY_JID, 'participant_hash' => str_repeat('1', 64),
            'event_type' => $type, 'event_key' => str_repeat($key, 64), 'occurred_at' => $time,
        ]);
    }
}
