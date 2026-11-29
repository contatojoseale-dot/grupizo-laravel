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
 * Tela de uma campanha (antes public/campaign.php).
 */
final class CampaignScreenTest extends TestCase
{
    use CampaignFixtures;
    use TruncatesDatabase;

    public function testGuestsAreSentToLogin(): void
    {
        $this->get(route('campaigns.show', ['campaign' => 1]))->assertRedirect(route('login'));
    }

    public function testCommunityCampaignRendersEveryDialogWithTheOriginalMarkup(): void
    {
        $workspace = $this->campaignWorkspace();
        $campaign = $this->activeCommunityCampaign($workspace, 'Lançamento VIP');
        $this->fakeConnector();

        $this->asOwner($workspace)->get(route('campaigns.show', ['campaign' => $campaign['campaign']]))
            ->assertOk()
            ->assertHeader('Cache-Control', 'max-age=0, no-store, private')
            ->assertSee('class="campaign-detail-main"', false)
            ->assertSee('Lançamento VIP')
            ->assertSee('Comunidade VIP 1')
            ->assertSee('id="campaign-whatsapp-accounts-dialog"', false)
            ->assertSee('campaign-detail.js', false)
            ->assertSee('campaign-broadcasts.js', false)
            ->assertSee(route('campaigns.engagement-page', ['campaign' => $campaign['campaign']]), false)
            ->assertDontSee('campaign-engagement-dialog', false)
            ->assertSee(route('campaigns.evasion', ['campaign' => $campaign['campaign']]), false)
            ->assertSee(route('campaigns.community-members', ['campaign' => $campaign['campaign'], 'community' => $campaign['instance']]));
    }

    public function testDraftCampaignWithoutCommunitiesRenders(): void
    {
        $workspace = $this->campaignWorkspace();
        $campaign = (int) DB::table('campaigns')->insertGetId([
            'client_id' => $workspace['client'], 'whatsapp_account_id' => $workspace['primary'], 'name' => 'Rascunho novo',
            'message_text' => '', 'status' => 'draft', 'audience_type' => 'groups',
        ]);
        DB::table('campaign_whatsapp_accounts')->insert([
            'campaign_id' => $campaign, 'whatsapp_account_id' => $workspace['primary'], 'execution_weight' => 100, 'is_primary' => true, 'provisioning_status' => 'active',
        ]);
        $this->fakeConnector();

        $this->asOwner($workspace)->get(route('campaigns.show', ['campaign' => $campaign]))
            ->assertOk()
            ->assertSee('Rascunho novo')
            ->assertSee(__('campaigns.detail.feedback.modelo_de_comunidade'));
    }

    public function testFlashedErrorsAreShownOnThePage(): void
    {
        $workspace = $this->campaignWorkspace();
        $campaign = $this->activeCommunityCampaign($workspace);
        $this->fakeConnector();

        $this->actingAs($workspace['owner'])
            ->withSession([ClientContext::SESSION_KEY => $workspace['client'], 'error' => 'A Comunidade ainda está em conciliação.'])
            ->get(route('campaigns.show', ['campaign' => $campaign['campaign']]))
            ->assertOk()
            ->assertSee('<div class="alert alert-error" role="alert">', false)
            ->assertSee('<div class="alert-message">A Comunidade ainda está em conciliação.</div>', false);
    }

    public function testCampaignOfAnotherClientRedirectsToTheList(): void
    {
        $workspace = $this->campaignWorkspace();
        $foreign = $this->activeCommunityCampaign(['client' => $workspace['foreignClient'], 'primary' => $workspace['foreignAccount']], 'Alheia');
        $this->fakeConnector();

        $this->asOwner($workspace)->get(route('campaigns.show', ['campaign' => $foreign['campaign']]))
            ->assertRedirect(route('campaigns.index'))
            ->assertSessionHasErrors('action');
        $this->asOwner($workspace)->get(route('campaigns.show', ['campaign' => 'abc']))->assertNotFound();
    }

    public function testNumberDistributionFragmentRendersOnlyTheDialog(): void
    {
        $workspace = $this->campaignWorkspace();
        $campaign = $this->activeCommunityCampaign($workspace);
        $this->fakeConnector();

        $this->asOwner($workspace)->get(route('campaigns.show', ['campaign' => $campaign['campaign'], 'number_distribution_fragment' => 1]))
            ->assertOk()
            ->assertSee('id="campaign-whatsapp-accounts-dialog"', false)
            ->assertDontSee('class="campaign-detail-main"', false);
        $this->asOwner($workspace)->get(route('campaigns.show', ['campaign' => $campaign['campaign'], 'number_operation_status' => 'inexistente']))
            ->assertNotFound();
    }

    public function testDistributionDialogSimplifiesSingleNumberState(): void
    {
        $workspace = $this->campaignWorkspace();
        $campaign = $this->activeCommunityCampaign($workspace);
        $this->fakeConnector();

        $this->asOwner($workspace)
            ->get(route('campaigns.show', ['campaign' => $campaign['campaign'], 'number_distribution_fragment' => 1]))
            ->assertOk()
            ->assertSee('data-campaign-whatsapp-single', false)
            ->assertSee('data-campaign-whatsapp-single-share>100%</span>', false)
            ->assertSee(__('campaigns.number_distribution.single_number_note'))
            ->assertSee('data-whatsapp-add-open', false)
            ->assertDontSee('name="distribution_mode"', false)
            ->assertDontSee('data-campaign-whatsapp-weight', false)
            ->assertDontSee('data-campaign-whatsapp-remove-open', false)
            ->assertDontSee('data-campaign-whatsapp-weight-submit', false);
    }

    public function testDistributionDialogHandlesZeroEligibleNumbers(): void
    {
        $workspace = $this->campaignWorkspace();
        $campaign = $this->activeCommunityCampaign($workspace);
        DB::table('campaign_whatsapp_accounts')
            ->where('campaign_id', $campaign['campaign'])
            ->delete();
        $this->fakeConnector();

        $this->asOwner($workspace)
            ->get(route('campaigns.show', ['campaign' => $campaign['campaign'], 'number_distribution_fragment' => 1]))
            ->assertOk()
            ->assertSee('data-campaign-whatsapp-empty', false)
            ->assertSee(__('campaigns.number_distribution.no_active_numbers'))
            ->assertSee('data-whatsapp-add-open', false)
            ->assertDontSee('name="distribution_mode"', false)
            ->assertDontSee('data-campaign-whatsapp-weight-submit', false);
    }

    public function testDistributionDialogShowsAccessibleModeChoicesAndShareIndicatorsForTwoAndThreeNumbers(): void
    {
        $workspace = $this->campaignWorkspace();
        $campaign = $this->activeCommunityCampaign($workspace);
        $second = (int) DB::table('whatsapp_accounts')->insertGetId([
            'client_id' => $workspace['client'],
            'connection_id' => str_repeat('d', 32),
            'display_name' => 'Operacao Secundaria',
            'phone_number' => '5511988881111',
            'connection_status' => 'connected',
        ]);
        DB::table('campaign_whatsapp_accounts')->where('campaign_id', $campaign['campaign'])->update(['execution_weight' => 1]);
        DB::table('campaign_whatsapp_accounts')->insert([
            'campaign_id' => $campaign['campaign'],
            'whatsapp_account_id' => $second,
            'execution_weight' => 1,
            'is_primary' => 0,
            'provisioning_status' => 'active',
        ]);
        $this->fakeConnector();

        $this->asOwner($workspace)
            ->get(route('campaigns.show', ['campaign' => $campaign['campaign'], 'number_distribution_fragment' => 1]))
            ->assertOk()
            ->assertSee('type="radio" name="distribution_mode" value="equal"', false)
            ->assertSee('type="radio" name="distribution_mode" value="custom"', false)
            ->assertSee(__('campaigns.number_distribution.equal'))
            ->assertSee(__('campaigns.number_distribution.custom'))
            ->assertSee('data-campaign-whatsapp-equal-share>50%</span>', false)
            ->assertSee('data-campaign-whatsapp-weight-field hidden', false)
            ->assertSee('data-campaign-whatsapp-remove-open', false)
            ->assertSee('data-campaign-whatsapp-weight-submit', false)
            ->assertSee(__('campaigns.number_distribution.help'));

        $third = (int) DB::table('whatsapp_accounts')->insertGetId([
            'client_id' => $workspace['client'],
            'connection_id' => str_repeat('e', 32),
            'display_name' => 'Operacao Terceira',
            'phone_number' => '5511977772222',
            'connection_status' => 'connected',
        ]);
        DB::table('campaign_whatsapp_accounts')->insert([
            'campaign_id' => $campaign['campaign'],
            'whatsapp_account_id' => $third,
            'execution_weight' => 1,
            'is_primary' => 0,
            'provisioning_status' => 'active',
        ]);

        $this->asOwner($workspace)
            ->get(route('campaigns.show', ['campaign' => $campaign['campaign'], 'number_distribution_fragment' => 1]))
            ->assertOk()
            ->assertSee('data-campaign-whatsapp-equal-share>≈ 33%</span>', false)
            ->assertSee(__('campaigns.number_distribution.status_equal_approx', ['percent' => 33]));

        $this->asOwner($workspace)
            ->post(route('campaigns.act', ['campaign' => $campaign['campaign']]), [
                'action' => 'update_campaign_whatsapp_weights',
                'distribution_mode' => 'custom',
                'execution_weights' => [
                    $workspace['primary'] => '50',
                    $second => '30',
                    $third => '20',
                ],
            ])
            ->assertRedirect(route('campaigns.show', ['campaign' => $campaign['campaign']]))
            ->assertSessionHas('success');

        $this->asOwner($workspace)
            ->get(route('campaigns.show', ['campaign' => $campaign['campaign'], 'number_distribution_fragment' => 1]))
            ->assertOk()
            ->assertSee('data-mode="custom"', false)
            ->assertSee(__('campaigns.number_distribution.status_complete'))
            ->assertSee('data-campaign-whatsapp-equal-share hidden', false);

        $this->asOwner($workspace)
            ->post(route('campaigns.act', ['campaign' => $campaign['campaign']]), [
                'action' => 'update_campaign_whatsapp_weights',
                'distribution_mode' => 'equal',
                'execution_weights' => [
                    $workspace['primary'] => '1',
                    $second => '1',
                    $third => '1',
                ],
            ])
            ->assertRedirect(route('campaigns.show', ['campaign' => $campaign['campaign']]))
            ->assertSessionHas('success');
        self::assertSame(
            [1, 1, 1],
            DB::table('campaign_whatsapp_accounts')->where('campaign_id', $campaign['campaign'])->pluck('execution_weight')->map(intval(...))->all(),
        );
    }

    public function testDialogCloseButtonsUseDelegatedClickHandlingAcrossFragmentRefreshes(): void
    {
        $campaignDetail = (string) file_get_contents(public_path('assets/js/campaign-detail.js'));

        self::assertStringContainsString("event.target.closest('[data-dialog-close]')", $campaignDetail);
        self::assertStringNotContainsString("querySelectorAll('[data-dialog-close]')", $campaignDetail);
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
                : Http::response(['error' => 'indisponível'], 503);
        });
    }
}
