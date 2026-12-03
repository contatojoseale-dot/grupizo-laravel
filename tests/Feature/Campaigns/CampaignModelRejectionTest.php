<?php

declare(strict_types=1);

namespace Tests\Feature\Campaigns;

use App\Domain\Campaigns\CampaignModelWorkflow;
use App\Domain\WhatsApp\WhatsAppConnector;
use App\Domain\Workers\WorkerRuntime;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\Support\CampaignFixtures;
use Tests\Support\TruncatesDatabase;
use Tests\TestCase;

final class CampaignModelRejectionTest extends TestCase
{
    use CampaignFixtures;
    use TruncatesDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->app->instance(WorkerRuntime::class, new WorkerRuntime(redisEnabled: false));
        config(['grupizo.whatsapp.connector_url' => 'http://connector.test', 'grupizo.whatsapp.api_token' => str_repeat('a', 40)]);
        Http::preventStrayRequests();
    }

    public function test_rejection_before_reservation_releases_pending_without_resend(): void
    {
        $workspace = $this->campaignWorkspace();
        ['campaign' => $campaign] = $this->activeCommunityCampaign($workspace);
        $owner = $workspace['owner'];
        $operation = str_repeat('c', 48);
        CampaignModelWorkflow::submit($campaign, $owner->id, ['name' => 'Modelo recusado QA'], $operation);

        $page = fn () => $this->actingAs($owner)->get('/campaign?campaign=' . $campaign);
        $pendingText = __('campaigns.detail.feedback.model_transition_pending');
        $page()->assertSee($pendingText, false);

        Http::fake([
            'connector.test/*/community-template-updates/schedule' => Http::response(['code' => 'MODEL_REJECTED_BEFORE_RESERVATION', 'error' => 'Invalid Community model picture path'], 422),
            'connector.test/*/community-template-operations/*' => Http::response(['code' => 'MODEL_OPERATION_NOT_FOUND'], 404),
        ]);

        $this->artisan('grupizo:panel-community-worker', ['--once' => true])->assertSuccessful();
        $row = (array) DB::table('campaign_model_transitions')->where('operation_id', $operation)->first();
        self::assertSame('failed', $row['stage']);
        self::assertNull($row['active_campaign_id']);
        self::assertSame(WhatsAppConnector::MODEL_REJECTED_BEFORE_RESERVATION, $row['last_error']);
        self::assertFalse(CampaignModelWorkflow::hasPendingForUser($campaign, $owner->id));

        $this->artisan('grupizo:panel-community-worker', ['--once' => true])->assertSuccessful();
        $posts = Http::recorded(static fn (Request $r): bool => $r->method() === 'POST' && str_contains($r->url(), '/schedule'));
        self::assertCount(1, $posts, 'No resend after rejection');

        $message = __('campaigns.detail.feedback.model_transition_rejected');
        $page()->assertOk()->assertDontSee($pendingText, false)->assertSee($message, false)
            ->assertDontSee('Invalid Community model picture path')
            ->assertDontSee('Modelo recusado QA');
        $page()->assertOk()->assertSee($message, false);

        $this->actingAs($owner)->getJson('/campaigns/operation-progress?type=model&id=' . $operation . '&campaign=' . $campaign)
            ->assertOk()->assertJsonPath('terminal', true)->assertJsonPath('status', 'rejected_before_reservation')
            ->assertJsonPath('processed', 0)->assertJsonPath('failed', 0)->assertJsonPath('unconfirmed', 0);

        $submitAgain = str_repeat('d', 48);
        CampaignModelWorkflow::submit($campaign, $owner->id, ['name' => 'Novo após recusa'], $submitAgain);
        self::assertTrue(CampaignModelWorkflow::hasPendingForUser($campaign, $owner->id));
        $page()->assertOk()->assertSee($pendingText, false)->assertDontSee($message, false);
    }

    public function test_malformed_receipt_schedule_only_recovers_from_the_same_job_without_resend(): void
    {
        $workspace = $this->campaignWorkspace();
        ['campaign' => $campaign] = $this->activeCommunityCampaign($workspace);
        $operation = str_repeat('a', 48);
        $job = 'aaaaaaaa-aaaa-4aaa-aaaa-aaaaaaaaaaaa';
        CampaignModelWorkflow::submit($campaign, $workspace['owner']->id, ['name' => 'Modelo com recibo'], $operation);
        $receipt = [
            'operationId' => $operation,
            'jobId' => $job,
            'dispatchGuardEnabled' => true,
            'status' => 'scheduled',
        ];
        Http::fake([
            'connector.test/*/community-template-updates/schedule' => Http::response(['jobId' => $job], 202),
            'connector.test/*/community-template-operations/*' => Http::sequence()
                ->push([...$receipt, 'scheduledAt' => 'not-an-iso-date'])
                ->push([...$receipt, 'scheduledAt' => 'immediate'])
                ->push([...$receipt, 'jobId' => 'bbbbbbbb-bbbb-4bbb-bbbb-bbbbbbbbbbbb', 'scheduledAt' => '2030-01-01T12:00:00.000Z'])
                ->push([...$receipt, 'scheduledAt' => '2030-01-01T12:00:00.000Z']),
            'connector.test/*/community-template-updates/' . $job => Http::sequence()
                ->push(['id' => $job, 'status' => 'scheduled'])
                ->push(['id' => $job, 'status' => 'completed', 'scheduledAt' => 'tomorrow']),
        ]);

        $worker = app(CampaignModelWorkflow::class);
        $worker->processOne($operation);
        for ($check = 0; $check < 2; $check++) {
            $worker->processOne($operation);
            $this->assertDatabaseHas('campaign_model_transitions', [
                'operation_id' => $operation, 'stage' => 'created', 'active_campaign_id' => $campaign,
                'new_job_id' => $job, 'last_error' => 'MODEL_RECEIPT_INVALID_SCHEDULE',
            ]);
            $this->assertDatabaseMissing('campaign_community_model_updates', ['connector_job_id' => $job]);
        }

        $worker->processOne($operation);
        $this->assertDatabaseHas('campaign_model_transitions', [
            'operation_id' => $operation, 'stage' => 'completed', 'new_job_id' => $job, 'last_error' => null,
        ]);
        $this->assertDatabaseHas('campaign_community_model_updates', ['connector_job_id' => $job]);
        $worker->processOne($operation);
        $stored = DB::table('campaign_model_transitions')->where('operation_id', $operation)->value('receipt_json');
        self::assertSame('2030-01-01T12:00:00.000Z', json_decode($stored, true)['scheduledAt']);
        self::assertSame('scheduled', json_decode($stored, true)['status']);
        self::assertCount(1, Http::recorded(static fn (Request $request): bool => $request->method() === 'POST'));
    }
}
