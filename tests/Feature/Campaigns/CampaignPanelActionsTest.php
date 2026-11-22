<?php

declare(strict_types=1);

namespace Tests\Feature\Campaigns;

use App\Domain\Campaigns\Panel\CampaignPanelInput;
use App\Domain\Clients\ClientContext;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\Support\CampaignFixtures;
use Tests\Support\TruncatesDatabase;
use Tests\TestCase;

/**
 * Ações do formulário da tela da campanha (antes includes/campaign/actions/*.php): link, números, rascunhos do
 * modelo e boas-vindas.
 */
final class CampaignPanelActionsTest extends TestCase
{
    use CampaignFixtures;
    use TruncatesDatabase;

    public function testGuestsAndOtherClientsCannotRunActions(): void
    {
        $workspace = $this->campaignWorkspace();
        $foreign = $this->activeCommunityCampaign(['client' => $workspace['foreignClient'], 'primary' => $workspace['foreignAccount']], 'Alheia');
        $this->fakeConnector();

        $this->post(route('campaigns.act', ['campaign' => $foreign['campaign']]), ['action' => 'save_campaign_link'])->assertRedirect(route('login'));
        $this->asOwner($workspace)->post(route('campaigns.act', ['campaign' => $foreign['campaign']]), ['action' => 'save_campaign_link', 'campaign_slug' => 'tomada'])
            ->assertRedirect(route('campaigns.index'))
            ->assertSessionHasErrors('action');
        self::assertFalse(DB::table('campaign_smart_links')->where('campaign_id', $foreign['campaign'])->exists());
    }

    public function testUnknownActionsJustReturnToTheCampaign(): void
    {
        $workspace = $this->campaignWorkspace();
        $campaign = $this->activeCommunityCampaign($workspace);
        $this->fakeConnector();

        $this->asOwner($workspace)->post(route('campaigns.act', ['campaign' => $campaign['campaign']]), ['action' => 'explodir'])
            ->assertRedirect(route('campaigns.show', ['campaign' => $campaign['campaign']]))
            ->assertSessionHasNoErrors();
    }

    public function testSmartLinkIsSavedOnlyForActiveCampaignsWithACommunity(): void
    {
        $workspace = $this->campaignWorkspace();
        $campaign = $this->activeCommunityCampaign($workspace);
        DB::table('campaigns')->where('id', $campaign['campaign'])->update(['community_jid' => self::COMMUNITY_JID]);
        $draft = (int) DB::table('campaigns')->insertGetId([
            'client_id' => $workspace['client'], 'whatsapp_account_id' => $workspace['primary'], 'name' => 'Rascunho',
            'message_text' => '', 'status' => 'draft', 'audience_type' => 'groups',
        ]);
        $this->fakeConnector();

        $this->asOwner($workspace)->from(route('campaigns.show', ['campaign' => $draft]))
            ->post(route('campaigns.act', ['campaign' => $draft]), ['action' => 'save_campaign_link', 'campaign_slug' => 'rascunho'])
            ->assertRedirect(route('campaigns.show', ['campaign' => $draft]))
            ->assertSessionHasErrors(['action' => __('campaigns.detail.feedback.crie_e_ative_a_primeira_comunidade_antes_de_configurar_o_lin')])
            ->assertSessionHasInput('action', 'save_campaign_link');

        $this->asOwner($workspace)->post(route('campaigns.act', ['campaign' => $campaign['campaign']]), ['action' => 'save_campaign_link', 'campaign_slug' => 'Oferta VIP'])
            ->assertRedirect(route('campaigns.show', ['campaign' => $campaign['campaign']]))
            ->assertSessionHas('success');
        self::assertSame('oferta-vip', DB::table('campaign_smart_links')->where('campaign_id', $campaign['campaign'])->value('slug'));
    }

    public function testNumberRequestsValidateTheChosenNumber(): void
    {
        $workspace = $this->campaignWorkspace();
        $campaign = $this->activeCommunityCampaign($workspace);
        $this->fakeConnector();

        $this->asOwner($workspace)->post(route('campaigns.act', ['campaign' => $campaign['campaign']]), ['action' => 'add_campaign_whatsapp_account', 'response_format' => 'json'])
            ->assertStatus(422)
            ->assertJson(['error' => __('campaigns.detail.feedback.selecione_um_numero_conectado_para_continuar')]);
        $this->asOwner($workspace)->from(route('campaigns.show', ['campaign' => $campaign['campaign']]))
            ->post(route('campaigns.act', ['campaign' => $campaign['campaign']]), ['action' => 'remove_campaign_whatsapp_account', 'whatsapp_account_id' => 'x'])
            ->assertSessionHasErrors(['action' => __('campaigns.detail.feedback.selecione_um_numero_valido_para_remover')]);
    }

    public function testModelDraftsThatNoLongerExistAreRefused(): void
    {
        $workspace = $this->campaignWorkspace();
        $campaign = $this->activeCommunityCampaign($workspace);
        $this->fakeConnector();

        $this->asOwner($workspace)->from(route('campaigns.show', ['campaign' => $campaign['campaign']]))
            ->post(route('campaigns.act', ['campaign' => $campaign['campaign']]), ['action' => 'delete_community_model_draft', 'draft_id' => 999])
            ->assertSessionHasErrors(['action' => __('campaigns.detail.feedback.este_rascunho_nao_esta_mais_disponivel')]);
        $this->asOwner($workspace)->from(route('campaigns.show', ['campaign' => $campaign['campaign']]))
            ->post(route('campaigns.act', ['campaign' => $campaign['campaign']]), ['action' => 'execute_community_model_draft', 'draft_id' => 999])
            ->assertSessionHasErrors(['action' => 'Rascunho indisponível.']);
    }

    public function testWelcomeAutomationValidatesAndSaves(): void
    {
        $workspace = $this->campaignWorkspace();
        $campaign = $this->activeCommunityCampaign($workspace);
        $this->fakeConnector();
        $url = route('campaigns.act', ['campaign' => $campaign['campaign']]);

        $this->asOwner($workspace)->from(route('campaigns.show', ['campaign' => $campaign['campaign']]))
            ->post($url, ['action' => 'save_welcome_message', 'welcome_private_message' => str_repeat('a', 4001)])
            ->assertSessionHasErrors(['action' => __('campaigns.detail.feedback.cada_mensagem_de_boas_vindas_deve_ter_ate_4_000_caracteres')]);
        $this->asOwner($workspace)->from(route('campaigns.show', ['campaign' => $campaign['campaign']]))
            ->post($url, ['action' => 'save_welcome_message', 'welcome_private_enabled' => '1'])
            ->assertSessionHasErrors(['action' => __('campaigns.detail.feedback.escreva_a_mensagem_ou_envie_uma_imagem_para_o_privado')]);

        $this->asOwner($workspace)->post($url, ['action' => 'save_welcome_message', 'welcome_private_message' => 'Olá! Seja bem-vindo.'])
            ->assertRedirect(route('campaigns.show', ['campaign' => $campaign['campaign']]))
            ->assertSessionHas('success', __('campaigns.detail.feedback.automacao_de_boas_vindas_desativada'));
        self::assertSame('Olá! Seja bem-vindo.', DB::table('campaigns')->where('id', $campaign['campaign'])->value('welcome_private_message'));
    }

    public function testOperationIdRepeatsForTheSamePageAndChangesWithANewNonce(): void
    {
        $input = static fn (string $nonce): CampaignPanelInput => new CampaignPanelInput(7, 3, ['id' => 7], [], [], $nonce);

        self::assertSame($input('a')->operationId('execute_community_model_draft'), $input('a')->operationId('execute_community_model_draft'));
        self::assertNotSame($input('a')->operationId('execute_community_model_draft'), $input('b')->operationId('execute_community_model_draft'));
        self::assertNotSame($input('a')->operationId('save_community_template'), $input('a')->operationId('execute_community_model_draft'));
        self::assertSame(48, strlen($input('a')->operationId('x')));
    }

    /** @param array{owner: \App\Models\User, client: int} $workspace */
    private function asOwner(array $workspace): self
    {
        return $this->actingAs($workspace['owner'])->withSession([ClientContext::SESSION_KEY => $workspace['client']]);
    }

    private function fakeConnector(): void
    {
        config(['grupizo.whatsapp.connector_url' => 'http://conector.test', 'grupizo.whatsapp.api_token' => str_repeat('t', 40)]);
        Http::fake(static function (HttpRequest $request) {
            $path = (string) parse_url($request->url(), PHP_URL_PATH);

            return preg_match('#^/connections/[a-z0-9]{32}$#', $path) === 1
                ? Http::response(['status' => 'connected'])
                : Http::response(['ok' => true]);
        });
    }
}
