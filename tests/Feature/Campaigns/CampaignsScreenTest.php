<?php

declare(strict_types=1);

namespace Tests\Feature\Campaigns;

use App\Domain\Clients\ClientContext;
use App\Domain\Media\ManagedMedia;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\Support\CampaignFixtures;
use Tests\Support\TruncatesDatabase;
use Tests\TestCase;

/**
 * Lista de Campanhas (antes public/campaigns.php) e imagem da campanha (antes public/campaign-image.php).
 */
final class CampaignsScreenTest extends TestCase
{
    use CampaignFixtures;
    use TruncatesDatabase;

    public function testGuestsAreSentToLogin(): void
    {
        $this->get(route('campaigns.index'))->assertRedirect(route('login'));
        $this->post(route('campaigns.update'), ['action' => 'create_campaign'])->assertRedirect(route('login'));
        $this->get(route('campaigns.image', ['campaign' => 1]))->assertRedirect(route('login'));
    }

    public function testListShowsOnlyTheActiveClientsCampaignsWithTheOriginalMarkup(): void
    {
        $workspace = $this->campaignWorkspace();
        $this->activeCommunityCampaign($workspace, 'Campanha Visível');
        DB::table('campaigns')->insert([
            'client_id' => $workspace['foreignClient'], 'whatsapp_account_id' => $workspace['foreignAccount'], 'name' => 'Campanha Alheia',
            'message_text' => '', 'status' => 'draft', 'audience_type' => 'groups',
        ]);
        $this->fakeConnector();

        $this->asOwner($workspace)->get(route('campaigns.index'))
            ->assertOk()
            ->assertSee('class="campaigns-main"', false)
            ->assertSee('class="campaign-grid"', false)
            ->assertSee('data-campaign-dialog', false)
            ->assertSee('data-edit-campaign-dialog', false)
            ->assertSee('data-delete-campaign-dialog', false)
            ->assertSee('campaigns.js', false)
            ->assertSee('Campanha Visível')
            ->assertSee(trans_choice('campaigns.header.count', 1))
            ->assertDontSee('Campanha Alheia');
    }

    public function testCampaignCardPlacesEditAndDeleteInTopRightActionMenuAndKeepsOnlyOpenInFooter(): void
    {
        $workspace = $this->campaignWorkspace();
        $created = $this->activeCommunityCampaign($workspace, 'Campanha Menu');
        $campaignId = $created['campaign'];
        $this->fakeConnector();

        $response = $this->asOwner($workspace)->get(route('campaigns.index'))->assertOk();
        $html = $response->getContent();
        self::assertIsString($html);

        self::assertMatchesRegularExpression(
            '/<article class="campaign-card">.*?<header>.*?class="campaign-card-menu"\s+data-card-action-menu.*?data-edit-campaign-open\s+data-campaign-id="' . $campaignId . '"\s+data-campaign-name="Campanha Menu"\s+data-campaign-has-image="false".*?data-delete-campaign-open\s+data-campaign-id="' . $campaignId . '"\s+data-campaign-name="Campanha Menu".*?<\/header>.*?<footer>\s*<a class="profile-number-button campaign-open-button" href="' . preg_quote(route('campaigns.show', ['campaign' => $campaignId]), '/') . '">' . preg_quote(__('campaigns.actions.open'), '/') . '<\/a>\s*<\/footer>/s',
            $html,
        );
    }

    public function testEmptyListWithoutConnectedNumbersPointsToTheNumbersScreen(): void
    {
        $workspace = $this->campaignWorkspace();
        DB::table('whatsapp_accounts')->where('client_id', $workspace['client'])->update(['connection_status' => 'disconnected']);
        $this->fakeConnector('disconnected');

        $this->asOwner($workspace)->get(route('campaigns.index'))
            ->assertOk()
            ->assertSee(__('campaigns.empty.connect'))
            ->assertSee(route('numbers.index'), false)
            ->assertDontSee('data-campaign-dialog', false);
    }

    public function testFiltersNarrowTheListAndEmptyResultsOfferToClearThem(): void
    {
        $workspace = $this->campaignWorkspace();
        $this->activeCommunityCampaign($workspace, 'Lançamento de Verão');
        $this->fakeConnector();

        $this->asOwner($workspace)->get(route('campaigns.index', ['q' => 'Verão', 'structure' => 'community', 'status' => 'active']))
            ->assertOk()
            ->assertSee('Lançamento de Verão');
        $this->asOwner($workspace)->get(route('campaigns.index', ['q' => 'Inverno']))
            ->assertOk()
            ->assertSee(__('campaigns.empty.filtered_title'))
            ->assertDontSee('Lançamento de Verão');
    }

    public function testCreatingADraftWithImageStoresItForTheActiveClient(): void
    {
        $workspace = $this->campaignWorkspace();
        $this->fakeConnector();

        $this->asOwner($workspace)->post(route('campaigns.update'), [
            'action' => 'create_campaign',
            'whatsapp_account_id' => $workspace['primary'],
            'name' => 'Nova campanha',
            'campaign_image' => UploadedFile::fake()->image('capa.png', 640, 640),
        ])->assertRedirect();

        $campaign = DB::table('campaigns')->where('name', 'Nova campanha')->first();
        self::assertNotNull($campaign);
        self::assertSame($workspace['client'], (int) $campaign->client_id);
        self::assertSame('draft', $campaign->status);
        self::assertTrue(DB::table('security_audit_log')->where('event_name', 'campaign_created')->exists());

        $file = $this->app->make(ManagedMedia::class)->resolveStoredPath((string) $campaign->campaign_image_path, 'campaign-images');
        self::assertNotNull($file);
        $this->asOwner($workspace)->get(route('campaigns.image', ['campaign' => $campaign->id]))->assertOk();
        unlink($file);
    }

    public function testCreatingWithAnotherClientsNumberOrAnInvalidNameIsRefused(): void
    {
        $workspace = $this->campaignWorkspace();
        $this->fakeConnector();

        $this->asOwner($workspace)->from(route('campaigns.index'))->post(route('campaigns.update'), [
            'action' => 'create_campaign', 'whatsapp_account_id' => $workspace['foreignAccount'], 'name' => 'Invasora',
        ])->assertRedirect(route('campaigns.index'))->assertSessionHasErrors('action');
        $this->asOwner($workspace)->from(route('campaigns.index'))->post(route('campaigns.update'), [
            'action' => 'create_campaign', 'whatsapp_account_id' => $workspace['primary'], 'name' => 'X',
        ])->assertSessionHasErrors(['action' => __('campaigns.errors.name_length')]);
        $this->asOwner($workspace)->from(route('campaigns.index'))->post(route('campaigns.update'), [
            'action' => 'create_campaign', 'name' => 'Sem número',
        ])->assertSessionHasErrors(['action' => __('campaigns.errors.select_sender')]);

        self::assertSame(0, DB::table('campaigns')->count());
    }

    public function testEditingRenamesAndRemovesTheImage(): void
    {
        $workspace = $this->campaignWorkspace();
        $campaign = $this->activeCommunityCampaign($workspace, 'Nome Antigo')['campaign'];
        $media = $this->app->make(ManagedMedia::class);
        $staged = $media->stageUploadedImage(UploadedFile::fake()->image('capa.png', 320, 320), 'campaign-images');
        DB::table('campaigns')->where('id', $campaign)->update(['campaign_image_path' => $staged]);
        $file = $media->resolveStoredPath($staged, 'campaign-images');
        self::assertNotNull($file);
        $this->fakeConnector();

        $this->asOwner($workspace)->post(route('campaigns.update'), [
            'action' => 'edit_campaign', 'campaign_id' => $campaign, 'name' => 'Nome Novo', 'remove_campaign_image' => '1',
        ])->assertRedirect(route('campaigns.index'))->assertSessionHas('success', __('campaigns.success.updated'));

        $row = DB::table('campaigns')->where('id', $campaign)->first();
        self::assertNotNull($row);
        self::assertSame('Nome Novo', $row->name);
        self::assertNull($row->campaign_image_path);
        self::assertFileDoesNotExist($file);
    }

    public function testCampaignsOfAnotherClientCannotBeEditedDeletedOrViewed(): void
    {
        $workspace = $this->campaignWorkspace();
        $foreign = (int) DB::table('campaigns')->insertGetId([
            'client_id' => $workspace['foreignClient'], 'whatsapp_account_id' => $workspace['foreignAccount'], 'name' => 'Alheia',
            'message_text' => '', 'status' => 'draft', 'audience_type' => 'groups', 'campaign_image_path' => 'campaign-images/alheia.png',
        ]);
        $this->fakeConnector();

        $this->asOwner($workspace)->from(route('campaigns.index'))->post(route('campaigns.update'), [
            'action' => 'edit_campaign', 'campaign_id' => $foreign, 'name' => 'Tomada',
        ])->assertSessionHasErrors(['action' => __('campaigns.errors.not_found')]);
        $this->asOwner($workspace)->from(route('campaigns.index'))->post(route('campaigns.update'), [
            'action' => 'delete_campaign', 'campaign_id' => $foreign,
        ])->assertSessionHasErrors(['action' => __('campaigns.errors.not_found')]);
        $this->asOwner($workspace)->get(route('campaigns.image', ['campaign' => $foreign]))->assertNotFound();

        self::assertSame('Alheia', DB::table('campaigns')->where('id', $foreign)->value('name'));
    }

    public function testCampaignOfAnotherClientOfTheSameOwnerIsNotManagedFromTheActiveClient(): void
    {
        $workspace = $this->campaignWorkspace();
        $otherClient = (int) DB::table('clients')->insertGetId(['user_id' => $workspace['owner']->id, 'name' => 'Outro Cliente', 'created_at' => now(), 'updated_at' => now()]);
        $otherAccount = $this->insertAccount($otherClient, str_repeat('c', 32), 'Outro', '5511911110003');
        $campaign = (int) DB::table('campaigns')->insertGetId([
            'client_id' => $otherClient, 'whatsapp_account_id' => $otherAccount, 'name' => 'Do outro cliente',
            'message_text' => '', 'status' => 'draft', 'audience_type' => 'groups',
        ]);
        $this->fakeConnector();

        $this->asOwner($workspace)->from(route('campaigns.index'))->post(route('campaigns.update'), [
            'action' => 'delete_campaign', 'campaign_id' => $campaign,
        ])->assertSessionHasErrors(['action' => __('campaigns.errors.not_found')]);
        self::assertTrue(DB::table('campaigns')->where('id', $campaign)->exists());
    }

    public function testDeletingADraftRemovesIt(): void
    {
        $workspace = $this->campaignWorkspace();
        $campaign = (int) DB::table('campaigns')->insertGetId([
            'client_id' => $workspace['client'], 'whatsapp_account_id' => $workspace['primary'], 'name' => 'Rascunho',
            'message_text' => '', 'status' => 'draft', 'audience_type' => 'groups',
        ]);
        $this->fakeConnector();

        $this->asOwner($workspace)->post(route('campaigns.update'), ['action' => 'delete_campaign', 'campaign_id' => $campaign])
            ->assertRedirect(route('campaigns.index'))
            ->assertSessionHas('success', __('campaigns.success.deleted'));
        self::assertFalse(DB::table('campaigns')->where('id', $campaign)->exists());
        self::assertTrue(DB::table('security_audit_log')->where('event_name', 'campaign_deleted')->exists());
    }

    /** @param array{owner: \App\Models\User, client: int} $workspace */
    private function asOwner(array $workspace): self
    {
        return $this->actingAs($workspace['owner'])->withSession([ClientContext::SESSION_KEY => $workspace['client']]);
    }

    /** Conector simulado: sem resposta em lote, cada número informa o próprio estado. */
    private function fakeConnector(string $status = 'connected'): void
    {
        config(['grupizo.whatsapp.connector_url' => 'http://conector.test', 'grupizo.whatsapp.api_token' => str_repeat('t', 40)]);
        Http::fake(static function (HttpRequest $request) use ($status) {
            $path = (string) parse_url($request->url(), PHP_URL_PATH);

            return preg_match('#^/connections/[a-z0-9]{32}$#', $path) === 1
                ? Http::response(['status' => $status])
                : Http::response(['error' => 'indisponível'], 503);
        });
    }
}
