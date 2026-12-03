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
            ->assertOk()->assertJsonPath('terminal', true)->assertJsonPath('failed', 1);

        $submitAgain = str_repeat('d', 48);
        CampaignModelWorkflow::submit($campaign, $owner->id, ['name' => 'Novo após recusa'], $submitAgain);
        self::assertTrue(CampaignModelWorkflow::hasPendingForUser($campaign, $owner->id));
        $page()->assertOk()->assertSee($pendingText, false)->assertDontSee($message, false);
    }
}
