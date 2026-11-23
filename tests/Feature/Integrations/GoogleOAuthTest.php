<?php

declare(strict_types=1);

namespace Tests\Feature\Integrations;

use App\Domain\Automations\AutomationCatalog;
use App\Domain\Automations\AutomationRepository;
use App\Domain\Clients\ClientContext;
use Illuminate\Support\Facades\DB;
use Tests\Support\CampaignFixtures;
use Tests\Support\TruncatesDatabase;
use Tests\TestCase;

/**
 * Conexão da conta Google (antes public/integrations/google/connect.php e callback.php).
 */
final class GoogleOAuthTest extends TestCase
{
    use CampaignFixtures;
    use TruncatesDatabase;

    public function testGuestsAreSentToLogin(): void
    {
        $this->get('/integrations/google/connect.php')->assertRedirect(route('login'));
        $this->get('/integrations/google/callback.php?state=a&code=b')->assertRedirect(route('login'));
    }

    public function testUnconfiguredGoogleReturnsToAutomationsWithAnError(): void
    {
        $workspace = $this->campaignWorkspace();
        config(['grupizo.legacy_env.GOOGLE_CLIENT_ID' => '', 'grupizo.legacy_env.GOOGLE_CLIENT_SECRET' => '']);

        $this->asOwner($workspace)->get('/integrations/google/connect.php')
            ->assertRedirect('/automations')
            ->assertSessionHas('error', \__('settings.google_oauth.not_configured'));
    }

    public function testConnectStoresTheHashedStateAndSendsToGoogle(): void
    {
        $workspace = $this->campaignWorkspace();
        $this->configure();
        $automationId = $this->automation($workspace['client'], (int) $workspace['owner']->id);

        $response = $this->asOwner($workspace)->get('/integrations/google/connect.php?automation=' . $automationId);
        $location = (string) $response->headers->get('Location');
        self::assertStringStartsWith('https://accounts.google.com/o/oauth2/v2/auth?', $location);
        parse_str((string) parse_url($location, PHP_URL_QUERY), $query);
        self::assertSame(\App\Support\LegacyConfig::appUrl() . '/integrations/google/callback.php', $query['redirect_uri'] ?? null);
        $pending = session('_google_oauth');
        self::assertIsArray($pending);
        self::assertSame(hash('sha256', (string) $query['state']), $pending['state']);
        self::assertSame($workspace['client'], $pending['client_id']);
        self::assertSame('/automation?automation=' . $automationId, $pending['return_to']);
    }

    public function testAnotherClientsAutomationIsRefused(): void
    {
        $workspace = $this->campaignWorkspace();
        $this->configure();
        $foreignOwner = (int) DB::table('clients')->where('id', $workspace['foreignClient'])->value('user_id');
        $foreign = $this->automation($workspace['foreignClient'], $foreignOwner);

        $this->asOwner($workspace)->get('/integrations/google/connect.php?automation=' . $foreign)
            ->assertSessionHas('error', \__('settings.google_oauth.automation_missing'));
        self::assertNull(session('_google_oauth'));
    }

    public function testCallbackRefusesWrongStateAnotherUserOrAnExpiredRequest(): void
    {
        $workspace = $this->campaignWorkspace();
        $this->configure();
        $userId = (int) $workspace['owner']->id;
        $pending = static fn (array $overrides = []): array => [...[
            'state' => hash('sha256', 'certo'), 'user_id' => $userId, 'client_id' => $workspace['client'],
            'return_to' => '/automations', 'created_at' => time(),
        ], ...$overrides];
        $expired = \__('settings.google_oauth.expired');

        $this->asOwner($workspace)->get('/integrations/google/callback.php?state=certo&code=x')->assertSessionHas('error', $expired);
        $this->asOwner($workspace)->withSession(['_google_oauth' => $pending()])
            ->get('/integrations/google/callback.php?state=errado&code=x')->assertRedirect('/automations')->assertSessionHas('error', $expired);
        self::assertNull(session('_google_oauth'));
        $this->asOwner($workspace)->withSession(['_google_oauth' => $pending(['user_id' => $userId + 1])])
            ->get('/integrations/google/callback.php?state=certo&code=x')->assertSessionHas('error', $expired);
        $this->asOwner($workspace)->withSession(['_google_oauth' => $pending(['created_at' => time() - 601])])
            ->get('/integrations/google/callback.php?state=certo&code=x')->assertSessionHas('error', $expired);
        $this->asOwner($workspace)->withSession(['_google_oauth' => $pending()])
            ->get('/integrations/google/callback.php?state=certo')->assertSessionHas('error', $expired);
        self::assertSame(0, DB::table('automation_google_connections')->count());
    }

    public function testSettingsLinkPointsToTheConnection(): void
    {
        $workspace = $this->campaignWorkspace();

        $this->asOwner($workspace)->get(route('settings.integrations'))
            ->assertOk()
            ->assertSee('href="' . route('integrations.google.connect') . '"', false);
    }

    private function configure(): void
    {
        config([
            'grupizo.legacy_env.GOOGLE_CLIENT_ID' => 'cliente-google',
            'grupizo.legacy_env.GOOGLE_CLIENT_SECRET' => 'segredo-google',
            'grupizo.legacy_env.GOOGLE_REDIRECT_URI' => null,
        ]);
    }

    private function automation(int $clientId, int $userId): int
    {
        $this->legacyOrganizations();
        $template = $this->app->make(AutomationCatalog::class)->templates()['blank'];

        return $this->app->make(AutomationRepository::class)->create($clientId, $userId, 'Fluxo', '', (array) $template['workflow']);
    }

    /** @param array<string, mixed> $workspace */
    private function asOwner(array $workspace): self
    {
        return $this->actingAs($workspace['owner'])->withSession([ClientContext::SESSION_KEY => $workspace['client']]);
    }
}
