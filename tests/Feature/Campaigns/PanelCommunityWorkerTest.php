<?php

declare(strict_types=1);

namespace Tests\Feature\Campaigns;

use App\Domain\Campaigns\CampaignCommunityConfigurationWorkflow;
use App\Domain\Campaigns\CampaignGroupProvisionWorkflow;
use App\Domain\Campaigns\CampaignModelTransition;
use App\Domain\Campaigns\CampaignModelWorkflow;
use App\Domain\Campaigns\WelcomeConfigurationGate;
use App\Domain\Mcp\McpCampaignNumberAdditionTools;
use App\Domain\Workers\WorkerRuntime;
use App\Support\LegacyDb;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\Support\CampaignFixtures;
use Tests\Support\TruncatesDatabase;
use Tests\TestCase;

final class PanelCommunityWorkerTest extends TestCase
{
    use CampaignFixtures;
    use TruncatesDatabase;

    private const COMMAND = 'grupizo:panel-community-worker';
    private const JOB = '12345678-1234-1234-1234-1234567890ab';

    protected function setUp(): void
    {
        parent::setUp();
        $this->app->instance(WorkerRuntime::class, new WorkerRuntime(redisEnabled: false));
        config(['grupizo.whatsapp.connector_url' => 'http://connector.test', 'grupizo.whatsapp.api_token' => str_repeat('a', 40)]);
        Http::preventStrayRequests();
    }

    public function test_model_resumes_by_receipt_without_resending_after_restart(): void
    {
        $workspace = $this->campaignWorkspace();
        ['campaign' => $campaign] = $this->activeCommunityCampaign($workspace);
        $operation = str_repeat('a', 48);
        CampaignModelWorkflow::submit($campaign, $workspace['owner']->id, ['name' => 'Novo modelo'], $operation);

        Http::fake([
            'connector.test/*/community-template-updates/schedule' => Http::response(null, 503),
            'connector.test/*/community-template-operations/*' => Http::sequence()->pushStatus(404)->push([
                'operationId' => $operation, 'dispatchGuardEnabled' => true, 'status' => 'scheduled',
                'jobId' => self::JOB, 'scheduledAt' => '2030-01-01T12:00:00Z',
            ]),
            'connector.test/*/community-template-updates/' . self::JOB => Http::response(['id' => self::JOB, 'status' => 'scheduled']),
        ]);

        $this->artisan(self::COMMAND, ['--once' => true])->assertSuccessful();
        $this->assertDatabaseHas('campaign_model_transitions', ['operation_id' => $operation, 'stage' => 'create_uncertain']);
        $this->artisan(self::COMMAND, ['--once' => true])->assertSuccessful();
        $this->assertDatabaseHas('campaign_model_transitions', ['operation_id' => $operation, 'stage' => 'completed', 'new_job_id' => self::JOB]);
        $this->assertDatabaseHas('campaign_community_model_updates', ['campaign_id' => $campaign, 'connector_job_id' => self::JOB]);
        self::assertCount(1, Http::recorded(static fn (Request $request): bool => $request->method() === 'POST'));
    }

    public function test_configuration_dispatches_once_and_picks_up_the_observed_receipt(): void
    {
        $workspace = $this->campaignWorkspace();
        ['campaign' => $campaign] = $this->activeCommunityCampaign($workspace);
        $user = $workspace['owner']->id;
        $operation = str_repeat('b', 48);
        $workflow = app(CampaignCommunityConfigurationWorkflow::class);
        $before = ['announce' => true, 'locked' => true, 'memberAddMode' => 'admin_add', 'joinApproval' => 'on', 'groupCreationMode' => 'admins'];
        $desired = ['locked' => false, 'generalChatEnabled' => false] + $before;
        $prepared = $workflow->prepare($campaign, $user, 500, $desired, static fn (): array => ['entityId' => self::COMMUNITY_JID, 'state' => $before]);
        $workflow->submit($user, $prepared, $operation);
        $grant = $this->approval($workspace['client'], $user, str_repeat('0', 48));
        foreach (['0', '1', '2', '3'] as $key) {
            DB::table('campaign_community_configurations')->insert([
                'operation_id' => str_repeat($key, 48), 'campaign_id' => $campaign, 'client_id' => $workspace['client'],
                'user_id' => $user, 'authorization_id' => $grant, 'connection_id' => self::PRIMARY_CONNECTION,
                'params_sha256' => str_repeat('e', 64), 'snapshot_json' => '{}', 'desired_json' => '{}',
            ]);
        }
        $target = DB::table('campaign_community_configuration_targets')->where('operation_id', $operation)->first();
        self::assertNotNull($target);

        $state = Http::sequence()->push(['entityId' => self::COMMUNITY_JID, 'state' => $before])
            ->push(['entityId' => self::COMMUNITY_JID, 'state' => $before])
            ->push(['entityId' => self::COMMUNITY_JID, 'state' => $desired]);
        $receipt = Http::sequence()->pushStatus(404)->push([
            'operationKey' => $target->target_id, 'payloadSha256' => $target->params_sha256,
            'entityType' => 'community', 'entityId' => self::COMMUNITY_JID, 'status' => 'completed',
        ]);
        Http::fake([
            'connector.test/*/permissions' => $state,
            'connector.test/*/permissions/*' => static fn (Request $request) => $request->method() === 'POST'
                ? Http::response(null, 503)
                : $receipt($request),
            'connector.test/*/welcome-automations' => static function (Request $request) use ($operation) {
                if ($request->method() === 'PUT') {
                    return Http::response(null, 503);
                }
                $row = DB::table('campaign_community_configurations')->where('operation_id', $operation)->first();
                self::assertNotNull($row);

                return Http::response([
                    'configurationRevision' => (int) $row->connector_revision,
                    'configurationPending' => false,
                    'configurationUncertain' => false,
                    'automations' => app(WelcomeConfigurationGate::class)->normalize(json_decode($row->welcome_rules_json, true, 32, JSON_THROW_ON_ERROR)),
                ]);
            },
        ]);

        $this->artisan(self::COMMAND, ['--once' => true])->assertSuccessful();
        $this->assertDatabaseHas('campaign_community_configuration_targets', ['target_id' => $target->target_id, 'status' => 'uncertain']);
        $this->artisan(self::COMMAND, ['--once' => true])->assertSuccessful();
        $this->assertDatabaseHas('campaign_community_configurations', ['operation_id' => $operation, 'status' => 'welcome_queued']);
        $this->assertDatabaseHas('campaigns', ['id' => $campaign, 'group_capacity' => 500]);
        $this->artisan(self::COMMAND, ['--once' => true])->assertSuccessful();
        $this->artisan(self::COMMAND, ['--once' => true])->assertSuccessful();
        $this->assertDatabaseHas('campaign_community_configurations', [
            'operation_id' => $operation, 'status' => 'completed', 'active_campaign_id' => null, 'active_connection_id' => null,
        ]);
        self::assertCount(1, Http::recorded(static fn (Request $request): bool => $request->method() === 'POST'));
        self::assertCount(1, Http::recorded(static fn (Request $request): bool => $request->method() === 'PUT'));
    }

    public function test_existing_group_reservation_is_reconciled_and_mcp_overlay_is_excluded(): void
    {
        $workspace = $this->campaignWorkspace();
        $client = $workspace['client'];
        $user = $workspace['owner']->id;
        $local = $this->reserveGroup($client, $user, $workspace['primary'], self::PRIMARY_CONNECTION, str_repeat('a', 32));
        $mcp = $this->reserveGroup($client, $user, $workspace['secondary'], self::SECONDARY_CONNECTION, str_repeat('b', 32));
        $approval = str_repeat('d', 48);
        $grant = $this->approval($client, $user, $approval);
        DB::table('mcp_group_provision_requests')->insert([
            'approval_id' => $approval, 'authorization_id' => $grant, 'user_id' => $user,
            'client_id' => $client, 'campaign_id' => $mcp, 'active_campaign_id' => $mcp,
            'operation_key' => str_repeat('b', 32), 'kind' => 'create', 'snapshot_json' => '{}', 'params_json' => '{}',
            'params_sha256' => str_repeat('f', 64), 'status' => 'running',
        ]);
        DB::table('campaign_group_provision_operations')->where('campaign_id', $local)->update(['status' => 'submitting']);

        Http::fake([
            'connector.test/*' => Http::response([
                'operationKey' => str_repeat('a', 32), 'groupId' => '1234567890@g.us',
                'inviteUrl' => 'https://chat.whatsapp.com/Abcdefghijklmnop', 'memberCount' => 1, 'status' => 'completed',
            ]),
        ]);
        $this->artisan(self::COMMAND, ['--once' => true])->assertSuccessful();
        $this->assertDatabaseHas('campaign_group_provision_operations', ['campaign_id' => $local, 'status' => 'completed']);
        $this->assertDatabaseHas('campaign_group_provision_operations', ['campaign_id' => $mcp, 'status' => 'queued']);
        $this->assertDatabaseHas('mcp_group_provision_requests', ['approval_id' => $approval, 'status' => 'running']);
        Http::assertSentCount(1);
        Http::assertSent(static fn (Request $request): bool => $request->method() === 'GET' && str_ends_with($request->url(), str_repeat('a', 32)));
    }

    public function test_mcp_rows_are_excluded_and_bad_panel_row_does_not_stop_the_batch(): void
    {
        $workspace = $this->campaignWorkspace();
        $client = $workspace['client'];
        $user = $workspace['owner']->id;
        $bad = $this->campaign($client, $workspace['primary']);
        $good = $this->campaign($client, $workspace['secondary']);
        $mcp = $this->campaign($client, $workspace['primary']);
        $mcpConfiguration = str_repeat('d', 48);
        $grant = $this->approval($client, $user, $mcpConfiguration);
        DB::table('campaign_community_configurations')->insert([
            'operation_id' => $mcpConfiguration, 'campaign_id' => $mcp, 'client_id' => $client, 'user_id' => $user,
            'authorization_id' => $grant, 'connection_id' => self::PRIMARY_CONNECTION, 'params_sha256' => str_repeat('e', 64),
            'snapshot_json' => '{}', 'desired_json' => '{}', 'status' => 'welcome_uncertain',
        ]);
        DB::transaction(static function () use ($bad, $good, $mcp, $user, $grant): void {
            foreach (['a' => $bad, 'b' => $good, 'c' => $mcp] as $key => $campaign) {
                $snapshot = CampaignModelWorkflow::snapshot($campaign, $user, ['name' => 'Modelo recuperado']);
                $snapshot['authorization'] = $key === 'c' ? ['grant_id' => $grant] : null;
                CampaignModelTransition::reserve(LegacyDb::connection(), str_repeat($key, 48), $campaign, $user, $snapshot, []);
            }
        });
        DB::table('campaign_model_transitions')->where('campaign_id', $bad)->update(['previous_jobs_json' => 'invalid JSON']);
        Http::fake();
        $this->artisan(self::COMMAND, ['--once' => true])->assertFailed();
        $this->assertDatabaseHas('campaign_model_transitions', ['campaign_id' => $bad, 'stage' => 'queued']);
        $this->assertDatabaseHas('campaign_model_transitions', ['campaign_id' => $good, 'stage' => 'completed']);
        $this->assertDatabaseHas('campaign_model_transitions', ['campaign_id' => $mcp, 'stage' => 'queued']);
        $this->assertDatabaseHas('campaign_community_configurations', ['operation_id' => $mcpConfiguration, 'status' => 'welcome_uncertain']);
        Http::assertNothingSent();
    }

    public function test_panel_number_addition_is_processed_and_mcp_number_addition_is_excluded(): void
    {
        $workspace = $this->campaignWorkspace();
        ['campaign' => $campaign] = $this->activeCommunityCampaign($workspace);
        $user = $workspace['owner']->id;
        $panelOperation = McpCampaignNumberAdditionTools::requestFromPanel($campaign, $workspace['secondary'], $user);

        $mcpCampaign = $this->campaign($workspace['client'], $workspace['primary']);
        $mcpApproval = str_repeat('e', 48);
        $grant = $this->approval($workspace['client'], $user, $mcpApproval);
        DB::table('mcp_campaign_number_additions')->insert([
            'approval_id' => $mcpApproval,
            'authorization_id' => $grant,
            'user_id' => $user,
            'client_id' => $workspace['client'],
            'campaign_id' => $mcpCampaign,
            'whatsapp_account_id' => $workspace['secondary'],
            'active_campaign_id' => $mcpCampaign,
            'active_account_id' => $workspace['secondary'],
            'snapshot_json' => '{}',
            'params_sha256' => str_repeat('f', 64),
            'targets_json' => '[]',
            'progress_json' => '[]',
            'status' => 'running',
            'origin' => 'mcp',
        ]);

        Http::fake([
            'connector.test/*/campaign-participants/status?*' => Http::response(['confirmed' => false]),
            'connector.test/*/campaign-participants' => Http::response(['confirmed' => 1, 'failed' => 0]),
        ]);

        $this->artisan(self::COMMAND, ['--once' => true])->assertSuccessful();
        $this->assertDatabaseHas('mcp_campaign_number_additions', [
            'approval_id' => $panelOperation['approval_id'],
            'status' => 'completed',
            'active_campaign_id' => null,
            'active_account_id' => null,
        ]);
        $this->assertDatabaseHas('campaign_whatsapp_accounts', [
            'campaign_id' => $campaign,
            'whatsapp_account_id' => $workspace['secondary'],
            'provisioning_status' => 'active',
        ]);
        $this->assertDatabaseHas('mcp_campaign_number_additions', [
            'approval_id' => $mcpApproval,
            'status' => 'running',
        ]);
        Http::assertSentCount(2);
        Http::assertSentInOrder([
            static fn (Request $request): bool => $request->method() === 'GET'
                && str_contains($request->url(), '/campaign-participants/status?'),
            static fn (Request $request): bool => $request->method() === 'POST'
                && str_ends_with($request->url(), '/campaign-participants')
                && count($request['targets'] ?? []) === 1
                && ($request['targets'][0]['type'] ?? null) === 'community'
                && ($request['targets'][0]['id'] ?? null) === self::COMMUNITY_JID,
        ]);
    }

    private function campaign(int $client, int $account): int
    {
        return (int) DB::table('campaigns')->insertGetId([
            'client_id' => $client, 'whatsapp_account_id' => $account, 'name' => 'Campanha sintética',
            'message_text' => '', 'status' => 'draft', 'group_capacity' => 100, 'structure_type' => 'group',
        ]);
    }

    private function reserveGroup(int $client, int $user, int $account, string $connection, string $key): int
    {
        $campaign = $this->campaign($client, $account);
        DB::table('campaigns')->where('id', $campaign)->update(['status' => 'creating', 'creation_key' => $key]);
        DB::transaction(static function () use ($campaign, $user, $connection, $key): void {
            CampaignGroupProvisionWorkflow::enqueue(
                LegacyDb::connection(),
                $campaign,
                $user,
                $key,
                'initial',
                $connection,
                null,
                ['groupName' => 'Grupo sintético', 'description' => '', 'accessMode' => 'private', 'adminOnly' => true, 'picturePath' => null],
            );
        });

        return $campaign;
    }

    private function approval(int $client, int $user, string $id): int
    {
        $grant = (int) DB::table('mcp_authorizations')->insertGetId([
            'user_id' => $user, 'user_session_version' => 1, 'oauth_client_id' => 'test', 'client_name' => 'Synthetic', 'scopes_json' => '[]',
        ]);
        DB::table('mcp_operation_approvals')->insert([
            'id' => $id, 'authorization_id' => $grant, 'user_id' => $user, 'client_id' => $client,
            'scope' => 'test', 'tool_name' => 'synthetic', 'params_sha256' => str_repeat('e', 64),
            'summary_json' => '{}', 'status' => 'consumed', 'expires_at_epoch' => time() + 3600,
        ]);

        return $grant;
    }
}
