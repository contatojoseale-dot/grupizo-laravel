<?php

declare(strict_types=1);

namespace Tests\Feature\Mcp;

use App\Domain\Mcp\McpAuthorizationRepository;
use App\Domain\Mcp\McpOAuthClient;
use App\Domain\Mcp\McpScopes;
use App\Support\LegacyDb;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\Support\CampaignFixtures;
use Tests\Support\McpOAuthKeys;
use Tests\Support\TruncatesDatabase;
use Tests\TestCase;

/**
 * Configurações do MCP (antes public/settings-mcp.php) e consentimento OAuth (antes public/oauth/authorize.php).
 */
final class McpSettingsAndConsentTest extends TestCase
{
    use CampaignFixtures;
    use McpOAuthKeys;
    use TruncatesDatabase;

    private const CHALLENGE = 'E9Melhoa2OwvFrEMTJguCHaoeK1t8URWbuGJSstw-cM';

    public function testGuestsAreSentToLogin(): void
    {
        $this->get(route('settings.mcp'))->assertRedirect(route('login'));
        $this->post(route('settings.mcp.update'), ['action' => 'revoke'])->assertRedirect(route('login'));
    }

    public function testDisabledMcpShowsThePreparedState(): void
    {
        $workspace = $this->campaignWorkspace();
        config(['grupizo.legacy_env.MCP_ENABLED' => false]);

        $this->actingAs($workspace['owner'])->get(route('settings.mcp'))
            ->assertOk()
            ->assertSee(\__('settings.mcp.prepared'))
            ->assertDontSee('settings-mcp.js', false);
    }

    public function testAuthorizedAppsAreListedAndCanBeRevoked(): void
    {
        $this->enableMcpWithKeys();
        $workspace = $this->campaignWorkspace();
        $userId = (int) $workspace['owner']->id;
        $authorizationId = (new McpAuthorizationRepository(LegacyDb::connection()))
            ->create($userId, 'https://cliente.example/app.json', 'Assistente de Testes', [$workspace['client']], ['account:read']);

        $this->actingAs($workspace['owner'])->get(route('settings.mcp'))
            ->assertOk()
            ->assertSee('https://painel.example.test/mcp')
            ->assertSee('Assistente de Testes')
            ->assertSee('Cliente Campanhas')
            ->assertSee('settings-mcp.js', false);

        $this->actingAs($workspace['owner'])->post(route('settings.mcp.update'), ['action' => 'revoke', 'authorization_id' => $authorizationId])
            ->assertRedirect(route('settings.mcp'))
            ->assertSessionHas('settings_success', \__('settings.mcp.revoked'));
        self::assertNotNull(DB::table('mcp_authorizations')->where('id', $authorizationId)->value('revoked_at'));
    }

    public function testAnotherUsersAuthorizationCannotBeRevoked(): void
    {
        $this->enableMcpWithKeys();
        $workspace = $this->campaignWorkspace();
        $stranger = (int) DB::table('clients')->where('id', $workspace['foreignClient'])->value('user_id');
        $this->legacyOrganizations();
        $foreign = (new McpAuthorizationRepository(LegacyDb::connection()))
            ->create($stranger, 'https://cliente.example/app.json', 'Alheio', [$workspace['foreignClient']], ['account:read']);

        $this->actingAs($workspace['owner'])->post(route('settings.mcp.update'), ['action' => 'revoke', 'authorization_id' => $foreign])
            ->assertSessionHas('settings_error', \__('settings.mcp.revoke_failed'));
        self::assertNull(DB::table('mcp_authorizations')->where('id', $foreign)->value('revoked_at'));
    }

    public function testConsentRejectsRequestsWithoutPkceOrForAnotherResource(): void
    {
        $this->enableMcpWithKeys();

        $this->get('/oauth/authorize.php?' . http_build_query([...$this->oauthQuery(), 'code_challenge_method' => 'plain']))
            ->assertStatus(400)->assertSee(\__('settings.mcp.consent_invalid_request'));
        $this->get('/oauth/authorize.php?' . http_build_query([...$this->oauthQuery(), 'resource' => 'https://outro.example/mcp']))
            ->assertStatus(400);
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testConsentOffersWriteModeOnlyWhenRequested(bool $requestsWrite): void
    {
        $requestedScopes = [McpScopes::READ_ACCOUNT];
        if ($requestsWrite) {
            $requestedScopes[] = McpScopes::EDIT_CONTACTS;
        }
        $view = $this->view('mcp.consent', [
            'pending' => ['nonce' => 'fixture'],
            'oauthClient' => new McpOAuthClient('https://cliente.example/app.json', 'Cliente MCP local', ['https://cliente.example/callback']),
            'verifiedApp' => null,
            'displayName' => 'Cliente MCP local',
            'requestedScopes' => $requestedScopes,
            'scopeCatalog' => app(McpScopes::class),
            'availableClients' => [['id' => 10, 'name' => 'Cliente sintético']],
        ]);

        $view->assertSee('Cliente MCP local')->assertSee('Cliente sintético')->assertSee('value="read"', false);
        $view->assertDontSee('settings.mcp.read_only');
        $view->assertSee('name="decision" value="deny" formnovalidate', false);
        if ($requestsWrite) {
            $view->assertSee('value="write"', false)->assertSee('value="contacts:edit"', false);
        } else {
            $view->assertSee(\__('settings.mcp.read_only'));
            $view->assertDontSee('value="write"', false)->assertDontSee('value="contacts:edit"', false);
        }
    }

    #[TestWith(['pt_BR', 'Somente leitura'])]
    #[TestWith(['en_US', 'Read only'])]
    #[TestWith(['es_ES', 'Solo lectura'])]
    public function testReadOnlyBadgeIsTranslatedInSettingsAndConsent(string $locale, string $expected): void
    {
        $this->enableMcpWithKeys();
        $workspace = $this->campaignWorkspace('mcp-i18n-' . strtolower($locale));
        $workspace['owner']->forceFill(['locale' => str_replace('_', '-', $locale)])->save();
        (new McpAuthorizationRepository(LegacyDb::connection()))
            ->create((int) $workspace['owner']->id, 'https://cliente.example/app.json', 'Leitor MCP', [$workspace['client']], [McpScopes::READ_ACCOUNT]);

        $this->actingAs($workspace['owner'])->get(route('settings.mcp'))
            ->assertOk()
            ->assertSee($expected)
            ->assertDontSee('settings.mcp.read_only');

        app()->setLocale($locale);
        $this->view('mcp.consent', [
            'pending' => ['nonce' => 'fixture'],
            'oauthClient' => new McpOAuthClient('https://cliente.example/app.json', 'Leitor MCP', ['https://cliente.example/callback']),
            'verifiedApp' => null,
            'displayName' => 'Leitor MCP',
            'requestedScopes' => [McpScopes::READ_ACCOUNT],
            'scopeCatalog' => app(McpScopes::class),
            'availableClients' => [['id' => 10, 'name' => 'Cliente sintético']],
        ])
            ->assertSee($expected)
            ->assertDontSee('settings.mcp.read_only');
    }

    public function testMcpInterfaceAssetsKeepCopyFeedbackAndKeyboardDecisionContracts(): void
    {
        $settingsJs = file_get_contents(public_path('assets/js/settings-mcp.js'));
        $consentJs = file_get_contents(public_path('assets/js/mcp-consent.js'));
        $consentCss = file_get_contents(public_path('assets/css/pages/mcp-consent.css'));
        $shellCss = file_get_contents(public_path('assets/css/components/dashboard-shell.css'));

        self::assertIsString($settingsJs);
        self::assertIsString($consentJs);
        self::assertIsString($consentCss);
        self::assertIsString($shellCss);

        self::assertStringContainsString('window.GrupizoToast?.show', $settingsJs);
        self::assertStringContainsString("execCommand('copy')", $settingsJs);
        self::assertStringContainsString("event.key === 'Enter'", $consentJs);
        self::assertStringContainsString('clearGroupValidity', $consentJs);
        self::assertStringNotContainsString('.mcp-consent-readonly{margin-left:52px}', $consentCss);
        self::assertStringContainsString('.mcp-permission-modes label:focus-within', $consentCss);
        self::assertStringContainsString('transition-duration: 0s;', $shellCss);
    }

    public function testGuestIsSentToLoginAndBroughtBackAfterwards(): void
    {
        $this->enableMcpWithKeys();

        $this->get('/oauth/authorize.php?' . http_build_query($this->oauthQuery()))
            ->assertRedirect(route('login'))
            ->assertSessionHas('mcp_oauth_return', '/oauth/authorize?' . http_build_query($this->oauthQuery()));
    }

    public function testUnreachableClientDocumentIsAnOAuthErrorAndExpiredConsentIsRefused(): void
    {
        $this->enableMcpWithKeys();
        $workspace = $this->campaignWorkspace();

        // O documento CIMD do cliente não é acessível no teste: o servidor OAuth responde invalid_client.
        $response = $this->actingAs($workspace['owner'])->get('/oauth/authorize.php?' . http_build_query($this->oauthQuery()));
        self::assertContains($response->status(), [400, 401]);
        self::assertStringContainsString('invalid_client', (string) $response->getContent());

        $this->actingAs($workspace['owner'])
            ->withSession(['mcp_oauth_pending' => ['query' => $this->oauthQuery(), 'nonce' => 'n', 'created_at' => time() - 700]])
            ->post('/oauth/authorize.php', ['decision' => 'approve', 'nonce' => 'n'])
            ->assertStatus(400)->assertSee(\__('settings.mcp.consent_expired'));
    }

    /** @return array<string, string> */
    private function oauthQuery(): array
    {
        return [
            'response_type' => 'code',
            'client_id' => 'https://cliente.example/app.json',
            'redirect_uri' => 'https://cliente.example/callback',
            'code_challenge' => self::CHALLENGE,
            'code_challenge_method' => 'S256',
            'resource' => 'https://painel.example.test/mcp',
            'scope' => 'account:read',
            'state' => 'estado-01',
        ];
    }
}
