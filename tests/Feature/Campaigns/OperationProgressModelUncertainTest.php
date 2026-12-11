<?php

declare(strict_types=1);

namespace Tests\Feature\Campaigns;

use App\Domain\Campaigns\CampaignModelTransition;
use App\Domain\Campaigns\OperationProgress;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\Support\CampaignFixtures;
use Tests\Support\TruncatesDatabase;
use Tests\TestCase;

/**
 * Progresso de uma troca de modelo parada em create_uncertain (sem recibo do conector): precisa virar um estado
 * terminal com item não confirmado, para o modal parar de girar. Nada disso reenvia ou repete a operação.
 */
final class OperationProgressModelUncertainTest extends TestCase
{
    use CampaignFixtures;
    use TruncatesDatabase;

    public function test_model_transition_stuck_in_create_uncertain_is_terminal_with_an_unconfirmed_item(): void
    {
        [$campaignId, $userId] = $this->uncertainModelTransition('create_uncertain');

        $progress = $this->progress($campaignId, $userId);

        self::assertTrue($progress['terminal'], 'create_uncertain without a receipt must stop the progress polling');
        self::assertSame(1, $progress['unconfirmed']);
        self::assertSame(0, $progress['succeeded']);
    }

    public function test_model_transition_in_creating_is_still_in_progress(): void
    {
        [$campaignId, $userId] = $this->uncertainModelTransition('creating');

        $progress = $this->progress($campaignId, $userId);

        self::assertFalse($progress['terminal'], 'a transition that is still running must keep polling');
    }

    public function test_model_progress_waits_for_local_synchronization_after_remote_completion(): void
    {
        [$campaignId, $userId] = $this->uncertainModelTransition('completed');
        $jobId = 'aaaaaaaa-aaaa-aaaa-aaaa-aaaaaaaaaaaa';
        $transition = DB::table('campaign_model_transitions')->where('operation_id', $this->operationId);
        $transition->update(['new_job_id' => $jobId, 'receipt_json' => '{"status":"scheduled"}']);

        config(['grupizo.whatsapp.connector_url' => 'http://connector.test', 'grupizo.whatsapp.api_token' => 'fixture']);
        $receipt = ['id' => $jobId, 'status' => 'completed', 'results' => [['status' => 'confirmed']]];
        Http::fake(['connector.test/*' => Http::response($receipt)]);
        $progress = app(OperationProgress::class);

        self::assertFalse($progress->for('model', $this->operationId, $campaignId, $userId)['terminal']);
        $transition->update(['receipt_json' => json_encode($receipt, JSON_THROW_ON_ERROR)]);
        $result = $progress->for('model', $this->operationId, $campaignId, $userId);
        self::assertTrue($result['terminal']);
        self::assertSame(1, $result['succeeded']);
        Http::assertSentCount(1);
    }

    public function test_reconciliation_requires_explicit_connector_absence_and_preserves_dry_run(): void
    {
        [$campaignId] = $this->uncertainModelTransition('create_uncertain');
        DB::table('campaign_model_transitions')->where('operation_id', $this->operationId)
            ->update(['active_campaign_id' => $campaignId]);
        config(['grupizo.whatsapp.connector_url' => 'http://connector.test', 'grupizo.whatsapp.api_token' => 'fixture']);
        Http::fakeSequence()
            ->push(['error' => 'Route not found'], 404)
            ->push(['code' => 'MODEL_OPERATION_NOT_FOUND'], 404)
            ->push(['code' => 'MODEL_OPERATION_NOT_FOUND'], 404);

        $this->artisan('grupizo:reconcile-uncertain-model-transition', ['operation_id' => $this->operationId])
            ->assertFailed();
        $this->artisan('grupizo:reconcile-uncertain-model-transition', [
            'operation_id' => $this->operationId, '--dry-run' => true,
        ])->assertSuccessful();
        $this->assertDatabaseHas('campaign_model_transitions', [
            'operation_id' => $this->operationId, 'active_campaign_id' => $campaignId, 'stage' => 'create_uncertain',
        ]);
        $this->artisan('grupizo:reconcile-uncertain-model-transition', ['operation_id' => $this->operationId])
            ->assertSuccessful();
        $this->assertDatabaseHas('campaign_model_transitions', [
            'operation_id' => $this->operationId, 'active_campaign_id' => null, 'stage' => 'failed',
        ]);
        $this->assertDatabaseHas('security_audit_log', ['event_name' => 'campaign.model_transition.reconciled']);
    }

    public function test_pre_reservation_rejection_without_a_receipt_releases_the_campaign(): void
    {
        [$campaignId] = $this->uncertainModelTransition('queued');
        DB::table('campaign_model_transitions')->where('operation_id', $this->operationId)
            ->update(['active_campaign_id' => $campaignId]);
        $protocol = new CampaignModelTransition(
            DB::connection()->getPdo(),
            static fn () => null,
            static fn () => null,
            static fn () => true,
            static fn () => false,
            static fn () => true,
            static fn () => null,
        );

        $result = $protocol->processOne($this->operationId);
        self::assertSame('failed', $result['stage']);
        self::assertNull($result['active_campaign_id']);
    }

    public function test_pre_reservation_rejection_with_inconclusive_lookup_keeps_the_campaign_pending(): void
    {
        [$campaignId] = $this->uncertainModelTransition('queued');
        DB::table('campaign_model_transitions')->where('operation_id', $this->operationId)
            ->update(['active_campaign_id' => $campaignId]);
        $protocol = new CampaignModelTransition(
            DB::connection()->getPdo(),
            static fn () => null,
            static fn () => null,
            static fn () => true,
            static fn () => null,
            static fn () => true,
            static fn () => null,
        );

        $result = $protocol->processOne($this->operationId);
        self::assertSame('create_uncertain', $result['stage']);
        self::assertSame($campaignId, (int) $result['active_campaign_id']);
    }

    public function test_connector_receipt_wins_over_a_pre_reservation_error(): void
    {
        [$campaignId] = $this->uncertainModelTransition('queued');
        DB::table('campaign_model_transitions')->where('operation_id', $this->operationId)
            ->update(['active_campaign_id' => $campaignId]);
        $jobId = 'aaaaaaaa-aaaa-aaaa-aaaa-aaaaaaaaaaaa';
        $protocol = new CampaignModelTransition(
            DB::connection()->getPdo(),
            static fn () => null,
            static fn () => null,
            static fn () => true,
            fn () => ['operationId' => $this->operationId, 'dispatchGuardEnabled' => true, 'status' => 'scheduled', 'jobId' => $jobId],
            static fn () => true,
            static fn () => null,
        );
        // Transport never releases the fence when an existing job wins the reconciliation.
        $result = $protocol->processOne($this->operationId);
        self::assertSame('created', $result['stage']);
        self::assertSame($jobId, $result['new_job_id']);
        self::assertSame($campaignId, (int) $result['active_campaign_id']);
    }

    /** @return array{0: int, 1: int} */
    private function uncertainModelTransition(string $stage): array
    {
        $workspace = $this->campaignWorkspace();
        $campaignId = (int) DB::table('campaigns')->insertGetId(['client_id' => $workspace['client'], 'whatsapp_account_id' => $workspace['primary'], 'name' => 'Campanha sintética', 'message_text' => 'Mensagem', 'status' => 'draft', 'audience_type' => 'groups', 'structure_type' => 'community', 'group_name' => 'VIP', 'group_capacity' => 1000]);
        $operationId = bin2hex(random_bytes(24));
        $snapshot = json_encode([
            'connection_id' => str_repeat('a', 32),
            'targets' => [['community_id' => 'c-1']],
            'transport_required' => true,
        ], JSON_THROW_ON_ERROR);
        DB::table('campaign_model_transitions')->insert([
            'operation_id' => $operationId,
            'campaign_id' => $campaignId,
            'active_campaign_id' => null,
            'user_id' => $workspace['owner']->id,
            'parameters_hash' => str_repeat('b', 64),
            'snapshot_json' => $snapshot,
            'previous_jobs_json' => '[]',
            'previous_job_index' => 0,
            'stage' => $stage,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $this->operationId = $operationId;

        return [$campaignId, (int) $workspace['owner']->id];
    }

    /** @return array<string, mixed> */
    private function progress(int $campaignId, int $userId): array
    {
        // Sem conector disponível, a leitura do estado vem do registro local, como em uma queda real.
        config(["grupizo.whatsapp.connector_url" => "http://127.0.0.1:1", "grupizo.whatsapp.api_token" => str_repeat("a", 40)]);

        return app(OperationProgress::class)->for("model", $this->operationId, $campaignId, $userId);
    }

    private string $operationId = '';
}
