<?php

declare(strict_types=1);

namespace Tests\Feature\Campaigns;

use App\Domain\Clients\ClientContext;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\Support\CampaignFixtures;
use Tests\Support\TruncatesDatabase;
use Tests\TestCase;

/**
 * Disparos, enquetes e agendamentos da tela da campanha (antes includes/campaign/actions/broadcasts.php,
 * polls.php e schedules.php), com o conector simulado.
 */
final class CampaignBroadcastActionsTest extends TestCase
{
    use CampaignFixtures;
    use TruncatesDatabase;

    private const JOB_ID = '0b6f9a7e-1c2d-4e5f-8a9b-0c1d2e3f4a5b';

    public function testBroadcastSentNowIsQueuedAndOpensTheProgressModal(): void
    {
        $workspace = $this->campaignWorkspace();
        $campaign = $this->activeCommunityCampaign($workspace);
        $this->fakeConnector();

        $this->asOwner($workspace)->post($this->url($campaign), [
            'action' => 'create_campaign_broadcast', 'broadcast_message' => 'Oferta da semana', 'broadcast_delivery_mode' => 'now',
            'community_ids' => [$campaign['instance']],
        ])->assertRedirect(route('campaigns.show', ['campaign' => $campaign['campaign']]))
            ->assertSessionHas('success', __('campaigns.detail.feedback.disparo_adicionado_a_fila_o_whatsapp_confirmara_cada_comunid'))
            ->assertSessionHas('operation_progress');

        $broadcast = DB::table('campaign_broadcasts')->where('campaign_id', $campaign['campaign'])->first();
        self::assertNotNull($broadcast);
        self::assertSame(self::JOB_ID, $broadcast->connector_job_id);
        self::assertSame('Oferta da semana', $broadcast->message_text);
        Http::assertSent(static fn (HttpRequest $request): bool => str_ends_with($request->url(), '/broadcasts/queue')
            && $request['message'] === 'Oferta da semana' && $request['communityIds'] === [self::COMMUNITY_JID]);
        self::assertTrue(DB::table('security_audit_log')->where('event_name', 'campaign_broadcast_queued')->exists());
    }

    public function testBroadcastDraftIsSavedWithoutCallingTheConnector(): void
    {
        $workspace = $this->campaignWorkspace();
        $campaign = $this->activeCommunityCampaign($workspace);
        $this->fakeConnector();

        $this->asOwner($workspace)->post($this->url($campaign), [
            'action' => 'create_campaign_broadcast', 'broadcast_message' => 'Rascunho', 'broadcast_delivery_mode' => 'draft',
            'community_ids' => [$campaign['instance']],
        ])->assertSessionHas('success', trans_choice('campaigns.detail.feedback.draft_saved', 1));

        self::assertSame('draft', DB::table('campaign_broadcasts')->where('campaign_id', $campaign['campaign'])->value('status'));
        Http::assertNotSent(static fn (HttpRequest $request): bool => str_contains($request->url(), '/broadcasts/'));
    }

    public function testBroadcastValidationFollowsTheOriginalRules(): void
    {
        $workspace = $this->campaignWorkspace();
        $campaign = $this->activeCommunityCampaign($workspace);
        $this->fakeConnector();
        $base = ['action' => 'create_campaign_broadcast', 'broadcast_message' => 'Oi', 'broadcast_delivery_mode' => 'now', 'community_ids' => [$campaign['instance']]];

        $cases = [
            [['broadcast_delivery_mode' => 'nunca'], 'campaigns.detail.feedback.escolha_quando_deseja_enviar_esta_mensagem'],
            [['broadcast_message' => ''], 'campaigns.detail.feedback.escreva_uma_mensagem_envie_uma_imagem_ou_adicione_uma_mensag'],
            [['community_ids' => []], 'campaigns.detail.feedback.selecione_entre_1_e_100_comunidades_para_este_disparo'],
            [['community_ids' => [999999]], 'campaigns.detail.feedback.uma_ou_mais_comunidades_nao_estao_disponiveis_para_este_disp'],
            [['broadcast_draft_id' => '999999'], 'campaigns.detail.feedback.este_rascunho_de_disparo_nao_esta_mais_disponivel'],
            [['schedule_edit_intent' => '1'], 'campaigns.detail.feedback.este_agendamento_de_disparo_nao_esta_mais_disponivel'],
        ];
        foreach ($cases as [$override, $message]) {
            $this->asOwner($workspace)->from(route('campaigns.show', ['campaign' => $campaign['campaign']]))
                ->post($this->url($campaign), [...$base, ...$override])
                ->assertSessionHasErrors(['action' => __($message)]);
        }
        self::assertSame(0, DB::table('campaign_broadcasts')->count());
    }

    public function testDisconnectedNumberLeavesTheBroadcastUnsent(): void
    {
        $workspace = $this->campaignWorkspace();
        $campaign = $this->activeCommunityCampaign($workspace);
        DB::table('whatsapp_accounts')->where('id', $workspace['primary'])->update(['connection_status' => 'disconnected']);
        $this->fakeConnector('disconnected');

        $this->asOwner($workspace)->from(route('campaigns.show', ['campaign' => $campaign['campaign']]))->post($this->url($campaign), [
            'action' => 'create_campaign_broadcast', 'broadcast_message' => 'Oi', 'broadcast_delivery_mode' => 'now', 'community_ids' => [$campaign['instance']],
        ])->assertSessionHasErrors('action');
        Http::assertNotSent(static fn (HttpRequest $request): bool => str_ends_with($request->url(), '/broadcasts/queue'));
    }

    public function testPollIsQueuedWithItsOptions(): void
    {
        $workspace = $this->campaignWorkspace();
        $campaign = $this->activeCommunityCampaign($workspace);
        $this->fakeConnector();

        $this->asOwner($workspace)->post($this->url($campaign), [
            'action' => 'create_campaign_poll', 'poll_question' => 'Qual horário?', 'poll_options' => ['Manhã', 'Tarde'],
            'poll_delivery_mode' => 'now', 'poll_community_ids' => [$campaign['instance']],
        ])->assertSessionHas('success', __('campaigns.detail.feedback.enquete_adicionada_a_fila_do_whatsapp'));

        self::assertSame('["Manhã","Tarde"]', DB::table('campaign_broadcasts')->where('campaign_id', $campaign['campaign'])->value('poll_options_json'));
    }

    public function testPollOptionsMustBeDistinct(): void
    {
        $workspace = $this->campaignWorkspace();
        $campaign = $this->activeCommunityCampaign($workspace);
        $this->fakeConnector();

        $this->asOwner($workspace)->from(route('campaigns.show', ['campaign' => $campaign['campaign']]))->post($this->url($campaign), [
            'action' => 'create_campaign_poll', 'poll_question' => 'Qual?', 'poll_options' => ['Sim', 'SIM'],
            'poll_delivery_mode' => 'now', 'poll_community_ids' => [$campaign['instance']],
        ])->assertSessionHasErrors(['action' => __('campaigns.detail.feedback.adicione_de_2_a_12_opcoes_diferentes_com_ate_100_caracteres')]);
    }

    public function testScheduledBroadcastCanBeRescheduledAndCancelled(): void
    {
        $workspace = $this->campaignWorkspace();
        $campaign = $this->activeCommunityCampaign($workspace);
        $schedule = (int) DB::table('campaign_broadcasts')->insertGetId([
            'campaign_id' => $campaign['campaign'], 'whatsapp_account_id' => $workspace['primary'], 'message_text' => 'Agendado',
            'delivery_mode' => 'scheduled', 'status' => 'scheduled', 'target_count' => 1, 'scheduled_for' => now()->addDays(2),
            'connector_job_id' => self::JOB_ID,
        ]);
        DB::table('campaign_broadcast_targets')->insert([
            'broadcast_id' => $schedule, 'community_instance_id' => $campaign['instance'], 'community_jid' => self::COMMUNITY_JID, 'status' => 'pending',
        ]);
        $this->fakeConnector();
        $newDate = now('America/Sao_Paulo')->addDays(3)->format('Y-m-d\TH:i:s');

        $this->asOwner($workspace)->post($this->url($campaign), ['action' => 'reschedule_campaign_broadcast', 'schedule_id' => $schedule, 'scheduled_at' => $newDate])
            ->assertSessionHasNoErrors()->assertSessionHas('success');
        Http::assertSent(static fn (HttpRequest $request): bool => $request->method() === 'PATCH' && str_ends_with($request->url(), '/broadcasts/' . self::JOB_ID));

        $this->asOwner($workspace)->post($this->url($campaign), ['action' => 'delete_campaign_schedule', 'schedule_id' => $schedule, 'schedule_type' => 'broadcast'])
            ->assertSessionHasNoErrors()->assertSessionHas('success', __('campaigns.detail.feedback.agendamento_cancelado_e_removido'));
        self::assertFalse(DB::table('campaign_broadcasts')->where('id', $schedule)->exists());
    }

    public function testInvalidSchedulesAreRefused(): void
    {
        $workspace = $this->campaignWorkspace();
        $campaign = $this->activeCommunityCampaign($workspace);
        $this->fakeConnector();

        $this->asOwner($workspace)->from(route('campaigns.show', ['campaign' => $campaign['campaign']]))
            ->post($this->url($campaign), ['action' => 'delete_campaign_schedule', 'schedule_id' => 1, 'schedule_type' => 'outro'])
            ->assertSessionHasErrors(['action' => __('campaigns.detail.feedback.agendamento_invalido')]);
        $this->asOwner($workspace)->from(route('campaigns.show', ['campaign' => $campaign['campaign']]))
            ->post($this->url($campaign), ['action' => 'reschedule_campaign_broadcast', 'schedule_id' => 999999, 'scheduled_at' => now()->addDay()->format('Y-m-d\TH:i:s')])
            ->assertSessionHasErrors(['action' => __('campaigns.detail.feedback.este_agendamento_nao_esta_mais_disponivel_para_edicao')]);
    }

    /** @param array{campaign: int} $campaign */
    private function url(array $campaign): string
    {
        return route('campaigns.act', ['campaign' => $campaign['campaign']]);
    }

    /** @param array{owner: \App\Models\User, client: int} $workspace */
    private function asOwner(array $workspace): self
    {
        return $this->actingAs($workspace['owner'])->withSession([ClientContext::SESSION_KEY => $workspace['client']]);
    }

    private function fakeConnector(string $status = 'connected'): void
    {
        config(['grupizo.whatsapp.connector_url' => 'http://conector.test', 'grupizo.whatsapp.api_token' => str_repeat('t', 40)]);
        Http::fake(static function (HttpRequest $request) use ($status) {
            $path = (string) parse_url($request->url(), PHP_URL_PATH);

            return match (true) {
                preg_match('#^/connections/[a-z0-9]{32}$#', $path) === 1 => Http::response(['status' => $status]),
                str_ends_with($path, '/broadcasts/queue'), str_ends_with($path, '/broadcasts/schedule') => Http::response(['jobId' => self::JOB_ID]),
                $request->method() === 'PATCH' => Http::response(['jobId' => self::JOB_ID, 'scheduledAt' => 'x']),
                $request->method() === 'DELETE' => Http::response(['cancelled' => true]),
                default => Http::response(['error' => 'indisponível'], 503),
            };
        });
    }
}
