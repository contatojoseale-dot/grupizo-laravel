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
