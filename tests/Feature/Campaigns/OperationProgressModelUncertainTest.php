<?php

declare(strict_types=1);

namespace Tests\Feature\Campaigns;

use App\Domain\Campaigns\OperationProgress;
use Illuminate\Support\Facades\DB;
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

    /** @return array{0: int, 1: int} */
    private function uncertainModelTransition(string $stage): array
    {
        $workspace = $this->campaignWorkspace();
        $campaignId = (int) DB::table('campaigns')->insertGetId(['client_id' => $workspace['client'], 'whatsapp_account_id' => $workspace['primary'], 'name' => 'Campanha sintética', 'message_text' => 'Mensagem', 'status' => 'draft', 'audience_type' => 'groups', 'structure_type' => 'community', 'group_name' => 'VIP', 'group_capacity' => 1000]);
        $operationId = 'modelop-' . bin2hex(random_bytes(8));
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
