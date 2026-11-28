<?php

declare(strict_types=1);

namespace Tests\Feature\Campaigns;

use App\Domain\Campaigns\CampaignModelTransition;
use App\Domain\Campaigns\CampaignModelWorkflow;
use App\Domain\Clients\ClientContext;
use App\Support\LegacyDb;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\Support\CampaignFixtures;
use Tests\Support\TruncatesDatabase;
use Tests\TestCase;

final class CampaignLocalModelTest extends TestCase
{
    use CampaignFixtures;
    use TruncatesDatabase;

    public function test_first_model_is_saved_by_the_panel_without_contacting_the_connector(): void
    {
        $workspace = $this->campaignWorkspace();
        $campaign = $this->localCampaign($workspace['client'], $workspace['primary']);
        config(['grupizo.whatsapp.connector_url' => 'http://connector.test', 'grupizo.whatsapp.api_token' => str_repeat('a', 40)]);
        Http::fake();
        $nonce = 'first-model-request';
        $operation = substr(hash('sha256', $workspace['owner']->id . '|' . $campaign . '|save_community_template||' . $nonce), 0, 48);

        $this->actingAs($workspace['owner'])->withSession([
            ClientContext::SESSION_KEY => $workspace['client'],
            'campaign_operation_nonce' => $nonce,
        ])->post(route('campaigns.act', ['campaign' => $campaign]), [
            'action' => 'save_community_template',
            'community_name' => 'Modelo inicial',
            'community_description' => 'Descrição do modelo inicial',
            'community_capacity' => '512',
        ])->assertRedirect(route('campaigns.show', ['campaign' => $campaign]))
            ->assertSessionHasNoErrors()
            ->assertSessionHas('success', __('campaigns.detail.feedback.modelo_de_comunidade_salvo_voce_ja_pode_criar_a_primeira_com'));

        $this->assertDatabaseHas('campaigns', [
            'id' => $campaign, 'community_name' => 'Modelo inicial', 'group_capacity' => 512, 'community_template_revision' => 1,
        ]);
        $this->assertDatabaseHas('campaign_model_transitions', [
            'operation_id' => $operation, 'stage' => 'completed', 'active_campaign_id' => null, 'new_job_id' => null,
        ]);
        $this->assertDatabaseHas('security_audit_log', ['event_name' => 'campaign_model_transition_requested']);
        $this->assertDatabaseHas('security_audit_log', ['event_name' => 'campaign_model_transition_registered']);
        Http::assertNothingSent();
    }

    public function test_model_write_and_reservation_roll_back_together_and_same_request_can_retry(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            $this->markTestSkipped('Exercises rollback after a PostgreSQL trigger aborts the final receipt.');
        }
        $workspace = $this->campaignWorkspace();
        $campaign = $this->localCampaign($workspace['client'], $workspace['primary']);
        $operation = str_repeat('a', 48);
        $input = ['name' => 'Modelo inicial', 'capacity' => 512];
        Http::fake();
        $this->failingTrigger('deny_local_model_receipt', 'UPDATE', 'campaign_model_transitions', "NEW.stage = 'completed'", 'fallo de prueba');

        try {
            CampaignModelWorkflow::submit($campaign, $workspace['owner']->id, $input, $operation);
            self::fail('The injected receipt failure should abort the transaction.');
        } catch (\PDOException $error) {
            self::assertStringContainsString('fallo de prueba', $error->getMessage());
        }
        $this->assertDatabaseMissing('campaign_model_transitions', ['operation_id' => $operation]);
        $this->assertDatabaseHas('campaigns', ['id' => $campaign, 'community_template_revision' => 0, 'group_capacity' => 1000]);
        $this->assertDatabaseMissing('security_audit_log', ['event_name' => 'campaign_model_transition_registered']);

        $this->dropFailingTrigger('deny_local_model_receipt', 'campaign_model_transitions');
        for ($attempt = 0; $attempt < 2; ++$attempt) {
            self::assertSame('completed', CampaignModelWorkflow::submit($campaign, $workspace['owner']->id, $input, $operation)['stage']);
        }
        $this->assertDatabaseHas('campaigns', ['id' => $campaign, 'community_template_revision' => 1, 'group_capacity' => 512]);
        $this->assertDatabaseCount('campaign_model_transitions', 1);
        self::assertSame(1, DB::table('security_audit_log')->where('event_name', 'campaign_model_transition_registered')->count());
        Http::assertNothingSent();
    }

    public function test_retry_recovers_a_local_reservation_but_never_cancels_preexisting_connector_jobs(): void
    {
        $workspace = $this->campaignWorkspace();
        $local = $this->localCampaign($workspace['client'], $workspace['primary']);
        $external = $this->localCampaign($workspace['client'], $workspace['secondary']);
        $userId = $workspace['owner']->id;
        $input = ['name' => 'Modelo inicial'];
        $localOperation = str_repeat('b', 48);
        $externalOperation = str_repeat('c', 48);
        Http::fake();

        DB::transaction(static function () use ($local, $external, $userId, $input, $localOperation, $externalOperation): void {
            CampaignModelTransition::reserve(
                LegacyDb::connection(),
                $localOperation,
                $local,
                $userId,
                CampaignModelWorkflow::snapshot($local, $userId, $input),
                [],
            );
            CampaignModelTransition::reserve(
                LegacyDb::connection(),
                $externalOperation,
                $external,
                $userId,
                CampaignModelWorkflow::snapshot($external, $userId, $input),
                [['connection_id' => self::SECONDARY_CONNECTION, 'job_id' => '12345678-1234-1234-1234-1234567890ab']],
            );
        });

        self::assertSame('completed', CampaignModelWorkflow::submit($local, $userId, $input, $localOperation)['stage']);
        self::assertSame('queued', CampaignModelWorkflow::submit($external, $userId, $input, $externalOperation)['stage']);
        $this->assertDatabaseHas('campaign_model_transitions', ['operation_id' => $externalOperation, 'active_campaign_id' => $external]);
        $this->assertDatabaseHas('campaigns', ['id' => $external, 'community_template_revision' => 0]);
        Http::assertNothingSent();
    }

    public function test_a_competing_campaign_lock_prevents_local_model_commit_until_released(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            $this->markTestSkipped('Exercises PostgreSQL row-lock contention on two database connections.');
        }
        $workspace = $this->campaignWorkspace();
        $campaign = $this->localCampaign($workspace['client'], $workspace['primary']);
        $operation = str_repeat('d', 48);
        $input = ['name' => 'Modelo inicial'];

        config(['database.connections.competing_model_save' => DB::connection()->getConfig()]);
        $competitor = DB::connection('competing_model_save');
        $competitor->beginTransaction();
        try {
            $competitor->table('campaigns')->where('id', $campaign)->lockForUpdate()->first();
            DB::statement("SET lock_timeout = '150ms'");
            try {
                CampaignModelWorkflow::submit($campaign, $workspace['owner']->id, $input, $operation);
                self::fail('A competing transaction holds the campaign lock.');
            } catch (\PDOException $error) {
                self::assertSame('55P03', (string) $error->getCode());
            }
            $this->assertDatabaseMissing('campaign_model_transitions', ['operation_id' => $operation]);
        } finally {
            $competitor->rollBack();
            DB::purge('competing_model_save');
            DB::statement('RESET lock_timeout');
        }

        self::assertSame('completed', CampaignModelWorkflow::submit($campaign, $workspace['owner']->id, $input, $operation)['stage']);
        $this->assertDatabaseHas('campaigns', ['id' => $campaign, 'community_template_revision' => 1]);
    }

    private function localCampaign(int $clientId, int $accountId): int
    {
        return (int) DB::table('campaigns')->insertGetId([
            'client_id' => $clientId, 'whatsapp_account_id' => $accountId, 'name' => 'Campanha',
            'message_text' => 'Mensagem', 'status' => 'draft', 'audience_type' => 'groups', 'structure_type' => 'community',
            'group_name' => 'VIP', 'group_capacity' => 1000,
        ]);
    }
}
