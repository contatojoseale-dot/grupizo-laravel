<?php

declare(strict_types=1);

namespace Tests\Feature\Campaigns;

use App\Domain\Clients\ClientContext;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Tests\Support\CampaignFixtures;
use Tests\Support\TruncatesDatabase;
use Tests\TestCase;

/**
 * Ações de Comunidades da tela da campanha (antes includes/campaign/actions/communities.php).
 */
final class CampaignCommunityActionsTest extends TestCase
{
    use CampaignFixtures;
    use TruncatesDatabase;

    public function testEntriesOfACommunityCanBePausedAndResumed(): void
    {
        [$workspace, $campaign] = $this->setUpCampaign();

        $this->submit($workspace, $campaign, ['action' => 'set_community_entry_pause', 'community_instance_id' => $campaign['instance'], 'entries_paused' => 'x'])
            ->assertSessionHasErrors(['action' => __('common.errors.invalid_request')]);
        $this->submit($workspace, $campaign, ['action' => 'set_community_entry_pause', 'community_instance_id' => $campaign['instance'], 'entries_paused' => '1'])
            ->assertSessionHas('success', __('campaigns.entry_pause.saved'));
        self::assertTrue((bool) DB::table('campaign_community_instances')->where('id', $campaign['instance'])->value('entries_paused'));
    }

    public function testCommunityEditValidatesNameAndDescription(): void
    {
        [$workspace, $campaign] = $this->setUpCampaign();
        $base = ['action' => 'save_community_instance', 'community_instance_id' => $campaign['instance'], 'community_name' => 'VIP', 'community_description' => ''];

        foreach ([
            [['community_instance_id' => 'x'], 'campaigns.detail.feedback.comunidade_invalida'],
            [['community_name' => 'X #3'], 'campaigns.detail.feedback.informe_um_nome_de_comunidade_entre_2_e_120_caracteres'],
            [['community_description' => str_repeat('a', 1001)], 'campaigns.detail.feedback.a_descricao_da_comunidade_deve_ter_ate_1_000_caracteres'],
            [['community_instance_id' => 999999], 'campaigns.detail.feedback.esta_comunidade_nao_esta_disponivel_para_edicao'],
        ] as [$override, $message]) {
            $this->submit($workspace, $campaign, [...$base, ...$override])->assertSessionHasErrors(['action' => __($message)]);
        }
    }

    public function testCommunityEditTracksProgressAfterRedirect(): void
    {
        [$workspace, $campaign] = $this->setUpCampaign();
        $this->submit($workspace, $campaign, [
            'action' => 'save_community_instance',
            'community_instance_id' => $campaign['instance'],
            'community_name' => 'Modelo atualizado',
            'community_description' => 'Descrição',
        ])->assertSessionHas('operation_progress');

        $this->get(route('campaigns.show', ['campaign' => $campaign['campaign']]))
            ->assertOk()
            ->assertSee('data-operation-progress', false)
            ->assertSee('data-campaign-refresh="community-cover-' . $campaign['instance'] . '"', false);
    }

    public function testCommunityRemovalChecksTheReplacement(): void
    {
        [$workspace, $campaign] = $this->setUpCampaign();
        $base = ['action' => 'remove_community_from_campaign', 'community_instance_id' => $campaign['instance']];

        $this->submit($workspace, $campaign, [...$base, 'community_instance_id' => ''])
            ->assertSessionHasErrors(['action' => __('campaigns.detail.feedback.comunidade_invalida')]);
        $this->submit($workspace, $campaign, [...$base, 'replacement_community_instance_id' => 'abc'])
            ->assertSessionHasErrors(['action' => __('campaigns.detail.feedback.primary_replacement_invalid')]);
        $this->submit($workspace, $campaign, [...$base, 'replacement_community_instance_id' => $campaign['instance']])
            ->assertSessionHasErrors(['action' => __('campaigns.detail.feedback.primary_replacement_invalid')]);
        $this->submit($workspace, $campaign, [...$base, 'community_instance_id' => 999999])
            ->assertSessionHasErrors(['action' => __('campaigns.detail.feedback.esta_comunidade_nao_esta_mais_vinculada_a_esta_campanha')]);
    }

    public function testFirstCommunityNeedsASavedModel(): void
    {
        [$workspace, $campaign] = $this->setUpCampaign();
        DB::table('campaigns')->where('id', $campaign['campaign'])->update(['community_name' => '']);

        $this->submit($workspace, $campaign, ['action' => 'create_community'])
            ->assertSessionHasErrors(['action' => __('campaigns.detail.feedback.configure_e_salve_o_modelo_da_comunidade_antes_de_cria_la')]);
    }

    public function testModelChangesOnLinkedCommunitiesNeedConfirmation(): void
    {
        [$workspace, $campaign] = $this->setUpCampaign();

        $this->submit($workspace, $campaign, ['action' => 'save_community_template', 'community_name' => 'Novo nome', 'model_update_mode' => 'now'])
            ->assertSessionHasErrors(['action' => __('campaigns.detail.feedback.confirme_a_aplicacao_do_modelo_em_todas_as_comunidades_antes')]);
        $this->submit($workspace, $campaign, ['action' => 'save_community_template', 'model_update_mode' => 'scheduled', 'apply_model_to_all' => 'accepted', 'schedule_edit_intent' => '1'])
            ->assertSessionHasErrors(['action' => 'Agendamento de origem não informado.']);
    }

    public function testExistingCommunitiesMustBeValidAndAvailable(): void
    {
        [$workspace, $campaign] = $this->setUpCampaign(['communities' => [['communityId' => '120363000000000055@g.us', 'name' => 'Outra']]]);

        $this->submit($workspace, $campaign, ['action' => 'add_existing_community', 'existing_community_ids' => ['invalida']])
            ->assertSessionHasErrors(['action' => __('campaigns.detail.feedback.selecione_entre_1_e_100_comunidades_validas_do_whatsapp')]);
        $this->submit($workspace, $campaign, ['action' => 'add_existing_community'])
            ->assertSessionHasErrors(['action' => __('campaigns.detail.feedback.selecione_entre_1_e_100_comunidades_validas_do_whatsapp')]);
        $this->submit($workspace, $campaign, ['action' => 'add_existing_community', 'existing_community_id' => '120363000000000066@g.us'])
            ->assertSessionHasErrors(['action' => __('campaigns.detail.feedback.uma_ou_mais_comunidades_selecionadas_nao_estao_mais_disponiv')]);
    }

    public function testCommunityConfigurationValidatesTheRules(): void
    {
        [$workspace, $campaign] = $this->setUpCampaign();
        $base = ['action' => 'save_community_configuration', 'community_capacity' => 500];

        $this->submit($workspace, $campaign, [...$base, 'community_capacity' => 5])
            ->assertSessionHasErrors(['action' => __('campaigns.detail.feedback.revise_as_configuracoes_da_comunidade')]);
        $this->submit($workspace, $campaign, [...$base, 'community_group_creation_mode' => 'todos'])
            ->assertSessionHasErrors(['action' => __('campaigns.detail.feedback.revise_as_configuracoes_da_comunidade')]);
    }

    public function testResumingWithoutPendingWorkJustReturns(): void
    {
        [$workspace, $campaign] = $this->setUpCampaign();

        $this->submit($workspace, $campaign, ['action' => 'resume_community_creation', 'operation_id' => 'x'])
            ->assertSessionHasErrors(['action' => __('common.errors.invalid_request')]);
        $this->submit($workspace, $campaign, ['action' => 'resume_community_imports'])
            ->assertRedirect(route('campaigns.show', ['campaign' => $campaign['campaign']]))
            ->assertSessionHasNoErrors()
            ->assertSessionMissing('pending');
    }

    /**
     * Campanha de Comunidades ativa com a Comunidade principal vinculada e o conector simulado.
     *
     * @param array<string, mixed> $available resposta da lista de Comunidades do número
     * @return array{0: array<string, mixed>, 1: array{campaign: int, instance: int}}
     */
    private function setUpCampaign(array $available = []): array
    {
        $workspace = $this->campaignWorkspace();
        $campaign = $this->activeCommunityCampaign($workspace);
        DB::table('campaigns')->where('id', $campaign['campaign'])->update(['community_jid' => self::COMMUNITY_JID]);
        config(['grupizo.whatsapp.connector_url' => 'http://conector.test', 'grupizo.whatsapp.api_token' => str_repeat('t', 40)]);
        Http::fake(static function (HttpRequest $request) use ($available) {
            $path = (string) parse_url($request->url(), PHP_URL_PATH);

            return match (true) {
                preg_match('#^/connections/[a-z0-9]{32}$#', $path) === 1 => Http::response(['status' => 'connected']),
                str_ends_with($path, '/communities') && $available !== [] => Http::response($available),
                default => Http::response(['error' => 'indisponível'], 503),
            };
        });

        return [$workspace, $campaign];
    }

    /**
     * Envia o formulário como dono do cliente, vindo da tela da campanha (para onde os erros voltam).
     *
     * @param array<string, mixed> $workspace
     * @param array{campaign: int} $campaign
     * @param array<string, mixed> $data
     * @return TestResponse<\Symfony\Component\HttpFoundation\Response>
     */
    private function submit(array $workspace, array $campaign, array $data): TestResponse
    {
        return $this->actingAs($workspace['owner'])
            ->withSession([ClientContext::SESSION_KEY => $workspace['client']])
            ->from(route('campaigns.show', ['campaign' => $campaign['campaign']]))
            ->post(route('campaigns.act', ['campaign' => $campaign['campaign']]), $data);
    }
}
