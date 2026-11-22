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
 * Contatos e grupos de entrada pela tela da campanha (antes includes/campaign/actions/contacts.php e groups.php).
 */
final class CampaignContactAndGroupActionsTest extends TestCase
{
    use CampaignFixtures;
    use TruncatesDatabase;

    private const GROUP_JID = '120363000000000077@g.us';

    public function testCommunityMembersAreSavedAsContactsWithANewTag(): void
    {
        $workspace = $this->campaignWorkspace();
        $campaign = $this->activeCommunityCampaign($workspace);
        $this->fakeConnector(['members' => ['members' => [['phone' => '5511988887777', 'name' => 'Maria']]]]);

        $this->asOwner($workspace)->post($this->url($campaign), ['action' => 'sync_campaign_contacts', 'new_tag_name' => 'Lançamento'])
            ->assertRedirect(route('campaigns.show', ['campaign' => $campaign['campaign']]))
            ->assertSessionHasNoErrors()
            ->assertSessionHas('contact_sync_result');

        self::assertTrue(DB::table('contact_tags')->where(['client_id' => $workspace['client'], 'name' => 'Lançamento'])->exists());
        self::assertSame(1, DB::table('contacts')->where('client_id', $workspace['client'])->count());
    }

    public function testContactSyncReportsWhenWhatsAppDoesNotListTheMembers(): void
    {
        $workspace = $this->campaignWorkspace();
        $campaign = $this->activeCommunityCampaign($workspace);
        $this->fakeConnector();

        $this->asOwner($workspace)->from(route('campaigns.show', ['campaign' => $campaign['campaign']]))
            ->post($this->url($campaign), ['action' => 'sync_campaign_contacts'])
            ->assertSessionHasErrors(['action' => __('campaigns.detail.feedback.nao_foi_possivel_obter_os_membros_de_uma_das_comunidades_con')])
            ->assertSessionHas('contact_manager_return', '1');
    }

    public function testContactCaptureConfigurationIsSaved(): void
    {
        $workspace = $this->campaignWorkspace();
        $campaign = $this->activeCommunityCampaign($workspace);
        $this->fakeConnector();

        $this->asOwner($workspace)->from(route('campaigns.show', ['campaign' => $campaign['campaign']]))
            ->post($this->url($campaign), ['action' => 'save_campaign_contact_configuration', 'automatic_contact_tag_id' => 'new', 'new_tag_name' => ''])
            ->assertSessionHasErrors(['action' => __('common.errors.invalid_request')]);

        $this->asOwner($workspace)->post($this->url($campaign), [
            'action' => 'save_campaign_contact_configuration', 'automatic_capture' => '1', 'monitor_mode' => 'all', 'automatic_contact_tag_id' => '',
        ])->assertSessionHas('success', __('campaigns.detail.feedback.configuracao_de_captura_de_contatos_atualizada'))
            ->assertSessionHas('contact_manager_return', '1');
    }

    public function testCommunityCampaignsDoNotCreateAnEntryGroup(): void
    {
        $workspace = $this->campaignWorkspace();
        $campaign = $this->activeCommunityCampaign($workspace);
        DB::table('campaigns')->where('id', $campaign['campaign'])->update(['community_jid' => self::COMMUNITY_JID]);
        $this->fakeConnector();

        $this->asOwner($workspace)->from(route('campaigns.show', ['campaign' => $campaign['campaign']]))
            ->post($this->url($campaign), ['action' => 'create_group', 'group_name' => 'VIP', 'group_capacity' => 100, 'compliance_ack' => 'accepted'])
            ->assertSessionHasErrors(['action' => __('campaigns.detail.feedback.esta_campanha_usa_comunidades_o_whatsapp_ja_cria_o_grupo_pad')]);
    }

    public function testEntryGroupCreationValidatesAndIsReservedForTheWorker(): void
    {
        $workspace = $this->campaignWorkspace();
        $campaign = $this->groupCampaign($workspace);
        $this->fakeConnector();
        $url = route('campaigns.act', ['campaign' => $campaign]);
        $base = ['action' => 'create_group', 'group_name' => 'Grupo VIP', 'group_capacity' => 100, 'compliance_ack' => 'accepted'];

        foreach ([
            [['group_name' => 'X'], 'campaigns.detail.feedback.de_ao_grupo_um_nome_entre_2_e_120_caracteres'],
            [['group_capacity' => 5], 'campaigns.detail.feedback.revise_as_configuracoes_e_o_limite_do_grupo'],
            [['compliance_ack' => ''], 'campaigns.detail.feedback.confirme_que_voce_possui_consentimento_para_falar_com_esse_p'],
        ] as [$override, $message]) {
            $this->asOwner($workspace)->from(route('campaigns.show', ['campaign' => $campaign]))->post($url, [...$base, ...$override])
                ->assertSessionHasErrors(['action' => __($message)]);
        }

        $this->asOwner($workspace)->post($url, $base)
            ->assertRedirect(route('campaigns.show', ['campaign' => $campaign]))
            ->assertSessionHas('pending', __('public.join.preparing_next_group'));
    }

    public function testExistingGroupMustBeAvailableOnTheCampaignNumber(): void
    {
        $workspace = $this->campaignWorkspace();
        $campaign = $this->groupCampaign($workspace);
        $this->fakeConnector(['groups' => ['groups' => [['groupId' => '120363000000000099@g.us', 'name' => 'Outro']]]]);
        $url = route('campaigns.act', ['campaign' => $campaign]);

        $this->asOwner($workspace)->from(route('campaigns.show', ['campaign' => $campaign]))->post($url, ['action' => 'add_existing_group', 'existing_group_id' => 'invalido'])
            ->assertSessionHasErrors(['action' => __('campaigns.detail.feedback.selecione_um_grupo_valido_do_whatsapp')]);
        $this->asOwner($workspace)->from(route('campaigns.show', ['campaign' => $campaign]))->post($url, ['action' => 'add_existing_group', 'existing_group_id' => self::GROUP_JID])
            ->assertSessionHasErrors(['action' => __('campaigns.detail.feedback.este_grupo_nao_esta_disponivel_neste_whatsapp_atualize_a_lis')]);
    }

    /** @param array{client: int, primary: int} $workspace */
    private function groupCampaign(array $workspace): int
    {
        $campaign = (int) DB::table('campaigns')->insertGetId([
            'client_id' => $workspace['client'], 'whatsapp_account_id' => $workspace['primary'], 'name' => 'Grupos VIP',
            'message_text' => '', 'status' => 'draft', 'audience_type' => 'groups', 'structure_type' => 'group',
        ]);
        DB::table('campaign_whatsapp_accounts')->insert([
            'campaign_id' => $campaign, 'whatsapp_account_id' => $workspace['primary'], 'execution_weight' => 100, 'is_primary' => true, 'provisioning_status' => 'active',
        ]);

        return $campaign;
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

    /**
     * Conector simulado. Chaves: members (membros de cada Comunidade) e groups (grupos do número).
     *
     * @param array<string, mixed> $responses
     */
    private function fakeConnector(array $responses = []): void
    {
        config(['grupizo.whatsapp.connector_url' => 'http://conector.test', 'grupizo.whatsapp.api_token' => str_repeat('t', 40)]);
        Http::fake(static function (HttpRequest $request) use ($responses) {
            $path = (string) parse_url($request->url(), PHP_URL_PATH);
            $body = match (true) {
                preg_match('#^/connections/[a-z0-9]{32}$#', $path) === 1 => ['status' => 'connected'],
                str_ends_with($path, '/members') => $responses['members'] ?? null,
                str_ends_with($path, '/groups') => $responses['groups'] ?? null,
                default => null,
            };

            return $body === null ? Http::response(['error' => 'indisponível'], 503) : Http::response($body);
        });
    }
}
