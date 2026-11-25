<?php

declare(strict_types=1);

namespace Tests\Feature\Campaigns;

use App\Domain\Campaigns\CampaignLinkSeats;
use App\Domain\Campaigns\CampaignRepository;
use App\Domain\Campaigns\CampaignSmartLinkRepository;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\Support\CampaignFixtures;
use Tests\Support\TruncatesDatabase;
use Tests\TestCase;
use Throwable;

/**
 * Link público de campanha (antes public/join.php).
 */
final class CampaignJoinTest extends TestCase
{
    use CampaignFixtures;
    use TruncatesDatabase;

    private const HOST = 'links.example.test';

    protected function setUp(): void
    {
        parent::setUp();
        config(['grupizo.domains.campaign_default_host' => self::HOST]);
        $this->forgetCachedLinks();
    }

    protected function tearDown(): void
    {
        $this->forgetCachedLinks();
        parent::tearDown();
    }

    public function testInvalidTokenShowsTheNoticePageWithoutSession(): void
    {
        $response = $this->get('http://' . self::HOST . '/join?c=nao-e-token')
            ->assertNotFound()
            ->assertSee(__('public.join.not_found'))
            ->assertSee(__('public.join.invalid_link'))
            ->assertHeader('X-Robots-Tag', 'noindex, nofollow, noarchive')
            ->assertHeader('Content-Security-Policy', "default-src 'none'; style-src 'unsafe-inline'; base-uri 'none'; form-action 'none'; frame-ancestors 'none'");

        self::assertNull($response->getCookie((string) config('session.cookie'), false));
    }

    public function testUnknownSlugIsNotFoundAndInvalidOnesAreRejected(): void
    {
        $this->get('http://' . self::HOST . '/campanha-inexistente')->assertNotFound()->assertSee(__('public.join.unpublished'));
        $this->get('http://' . self::HOST . '/Maiusculas')->assertNotFound()->assertSee(__('public.join.invalid_address'));
        $this->get('http://localhost/campanha')->assertNotFound()->assertSee(__('public.join.invalid_address'));
    }

    public function testPanelRoutesAreNotTakenByTheSlug(): void
    {
        $this->get('http://' . self::HOST . '/dashboard')->assertRedirect(route('login'));
        $this->get('http://' . self::HOST . '/login')->assertOk()->assertDontSee(__('public.join.kicker'));
    }

    public function testActiveCommunityCampaignRedirectsToTheCommunityInvite(): void
    {
        $workspace = $this->campaignWorkspace();
        $campaign = $this->activeCommunityCampaign($workspace);
        DB::table('campaigns')->where('id', $campaign['campaign'])->update(['community_jid' => self::COMMUNITY_JID]);
        $stored = $this->app->make(CampaignRepository::class)->forUser($campaign['campaign'], (int) $workspace['owner']->id);
        self::assertIsArray($stored);
        $this->app->make(CampaignSmartLinkRepository::class)->save((int) $workspace['owner']->id, $stored, 'oferta-vip', false);
        Http::fake(['*' => Http::response(['error' => 'indisponível'], 503)]);

        $this->get('http://' . self::HOST . '/oferta-vip')
            ->assertRedirect('https://chat.whatsapp.com/ConviteComunidade01')
            ->assertHeader('Referrer-Policy', 'no-referrer');
    }

    public function testPausedCampaignLinkIsGone(): void
    {
        $workspace = $this->campaignWorkspace();
        $campaign = $this->activeCommunityCampaign($workspace);
        DB::table('campaigns')->where('id', $campaign['campaign'])->update(['community_jid' => self::COMMUNITY_JID]);
        $stored = $this->app->make(CampaignRepository::class)->forUser($campaign['campaign'], (int) $workspace['owner']->id);
        self::assertIsArray($stored);
        $this->app->make(CampaignSmartLinkRepository::class)->save((int) $workspace['owner']->id, $stored, 'pausada', false);
        DB::table('campaigns')->where('id', $campaign['campaign'])->update(['status' => 'paused']);
        $this->forgetCachedLinks();

        $this->get('http://' . self::HOST . '/pausada')->assertStatus(410)->assertSee(__('public.join.paused'));
    }

    public function testLegacyTokenOfACommunityCampaignAsksWhatsAppForTheInvite(): void
    {
        $workspace = $this->campaignWorkspace();
        $campaign = $this->activeCommunityCampaign($workspace);
        $token = str_repeat('ab', 16);
        DB::table('campaigns')->where('id', $campaign['campaign'])->update(['community_jid' => self::COMMUNITY_JID, 'smart_link_token' => $token]);
        config(['grupizo.whatsapp.connector_url' => 'http://conector.test', 'grupizo.whatsapp.api_token' => str_repeat('t', 40)]);
        Http::fake(static fn (HttpRequest $request) => str_ends_with((string) parse_url($request->url(), PHP_URL_PATH), '/invite')
            ? Http::response(['inviteUrl' => 'https://chat.whatsapp.com/ConviteRenovado1'])
            : Http::response(['error' => 'indisponível'], 503));

        $this->get('http://' . self::HOST . '/join?c=' . $token)->assertRedirect('https://chat.whatsapp.com/ConviteRenovado1');
    }

    /** Os destinos dos links ficam em cache no Redis; cada teste começa sem eles. */
    private function forgetCachedLinks(): void
    {
        try {
            foreach (['oferta-vip', 'pausada', 'campanha-inexistente'] as $slug) {
                $this->app->make(CampaignLinkSeats::class)->forget(self::HOST, $slug);
            }
        } catch (Throwable) {
            // Sem Redis não há cache para limpar.
        }
    }
}
