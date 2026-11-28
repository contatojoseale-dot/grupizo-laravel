<?php

declare(strict_types=1);

namespace Tests\Feature\Mcp;

use App\Domain\Mcp\McpAuthorizationRepository;
use App\Domain\Mcp\McpOAuthAccessTokens;
use App\Domain\Mcp\McpOAuthClient;
use App\Domain\Mcp\McpOAuthScope;
use App\Support\LegacyDb;
use DateTimeImmutable;
use League\OAuth2\Server\CryptKey;
use stdClass;
use Tests\Support\CampaignFixtures;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\McpOAuthKeys;
use Tests\TestCase;

/**
 * Endpoints HTTP do MCP para clientes de IA (antes public/mcp.php, public/oauth/metadata.php e public/oauth/token.php).
 */
final class McpHttpEndpointsTest extends TestCase
{
    use CampaignFixtures;
    use McpOAuthKeys;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->enableMcpWithKeys();
    }

    public function testEverythingAnswersNotFoundWhileMcpIsDisabled(): void
    {
        config(['grupizo.legacy_env.MCP_ENABLED' => false]);

        $this->postJson('/mcp', [])->assertNotFound();
        $this->get('/.well-known/oauth-authorization-server')->assertNotFound();
        $this->post('/oauth/token.php', ['grant_type' => 'authorization_code'])->assertNotFound();
        $this->get('/mcp-report-pdf.php?client=1&report=1')->assertNotFound();
    }

    public function testReportPdfAcceptsOnlyGetValidIdsAndAValidToken(): void
    {
        $this->post('/mcp-report-pdf.php?client=1&report=1')->assertStatus(405)->assertHeader('Allow', 'GET');
        $this->get('/mcp-report-pdf.php?client=0&report=1')->assertNotFound();
        $this->get('/mcp-report-pdf.php?client=1')->assertNotFound();
        $this->withHeader('Authorization', 'Bearer token-falso')->get('/mcp-report-pdf.php?client=1&report=1')
            ->assertUnauthorized()
            ->assertHeader('WWW-Authenticate', 'Bearer resource_metadata="https://painel.example.test/.well-known/oauth-protected-resource/mcp"');
    }

    public function testServerAcceptsOnlyPostAndRequiresAValidToken(): void
    {
        $this->get('/mcp')->assertStatus(405)->assertHeader('Allow', 'POST');

        $this->postJson('/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list'])
            ->assertUnauthorized()
            ->assertJson(['error' => 'invalid_token'])
            ->assertHeader('WWW-Authenticate', 'Bearer resource_metadata="https://painel.example.test/.well-known/oauth-protected-resource/mcp"');
        $this->withHeader('Authorization', 'Bearer token-falso')->postJson('/mcp/v2', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list'])
            ->assertUnauthorized();
    }

    public function testMcpRouteIsNotTakenByTheCampaignLinkSlug(): void
    {
        $this->postJson('/mcp', [])->assertUnauthorized();
    }

    public function testAuthenticatedMcpAcceptsThePublicHostAndRejectsUnapprovedHeaders(): void
    {
        $workspace = $this->campaignWorkspace('mcp-host');
        $userId = (int) $workspace['owner']->id;
        $oauthClient = new McpOAuthClient('https://cliente.example/app.json', 'Cliente sintético', []);
        $pdo = LegacyDb::connection();
        $authorizationId = (new McpAuthorizationRepository($pdo))
            ->create($userId, $oauthClient->getIdentifier(), $oauthClient->getName(), [$workspace['client']], ['account:read']);
        $tokens = new McpOAuthAccessTokens($pdo);
        $token = $tokens->getNewToken($oauthClient, [new McpOAuthScope('account:read')], $userId . ':' . $authorizationId);
        $token->setIdentifier(bin2hex(random_bytes(32)));
        $token->setExpiryDateTime(new DateTimeImmutable('+5 minutes'));
        $token->setPrivateKey(new CryptKey((string) config('grupizo.legacy_env.MCP_OAUTH_PRIVATE_KEY_PATH'), null, false));
        $tokens->persistNewAccessToken($token);

        $payload = [
            'jsonrpc' => '2.0',
            'id' => 1,
            'method' => 'tools/list',
            'params' => [
                '_meta' => [
                    'io.modelcontextprotocol/protocolVersion' => '2026-07-28',
                    'io.modelcontextprotocol/clientInfo' => ['name' => 'Cliente sintético', 'version' => '1.0'],
                    'io.modelcontextprotocol/clientCapabilities' => new stdClass(),
                ],
            ],
        ];
        $headers = [
            'Accept' => 'application/json, text/event-stream',
            'Authorization' => 'Bearer ' . $token->toString(),
            'MCP-Protocol-Version' => '2026-07-28',
            'Mcp-Method' => 'tools/list',
        ];

        $this->postJson('https://painel.example.test/mcp', $payload, $headers)
            ->assertOk()->assertJsonPath('result.tools.0.name', 'account')->assertJsonCount(1, 'result.tools');
        $this->postJson('https://outro.example.test/mcp', $payload, $headers)
            ->assertForbidden()->assertSeeText('Forbidden: Invalid Host header.');
        $this->postJson('https://painel.example.test/mcp', $payload, $headers + ['Origin' => 'https://outro.example.test'])
            ->assertForbidden()->assertSeeText('Forbidden: Invalid Origin header.');
    }

    public function testDiscoveryMetadataDescribesTheAuthorizationServerAndTheResource(): void
    {
        $this->get('/.well-known/oauth-authorization-server')
            ->assertOk()
            ->assertHeader('Cache-Control', 'max-age=300, public')
            ->assertJson([
                'issuer' => 'https://painel.example.test',
                'authorization_endpoint' => 'https://painel.example.test/oauth/authorize.php',
                'token_endpoint' => 'https://painel.example.test/oauth/token.php',
                'code_challenge_methods_supported' => ['S256'],
            ]);
        $this->get('/.well-known/oauth-protected-resource/mcp')
            ->assertOk()->assertJson(['resource' => 'https://painel.example.test/mcp', 'authorization_servers' => ['https://painel.example.test']]);
        $this->get('/oauth/metadata.php?type=resource')->assertOk()->assertJson(['resource' => 'https://painel.example.test/mcp']);
        $this->get('/oauth/metadata.php?type=outro')->assertNotFound();
        $this->get('/.well-known/openid-configuration')->assertNotFound();
    }

    public function testTokenExchangeRejectsOtherGrantsResourcesAndBadCodes(): void
    {
        $this->post('/oauth/token.php', ['grant_type' => 'client_credentials'])->assertStatus(400)->assertJson(['error' => 'invalid_request']);
        $this->post('/oauth/token.php', ['grant_type' => 'authorization_code', 'resource' => 'https://outro.example/mcp'])->assertStatus(400);
        $this->post('/oauth/token.php', ['grant_type' => 'authorization_code', 'code' => 'falso', 'client_id' => 'https://cliente.example/app.json', 'redirect_uri' => 'https://cliente.example/cb', 'code_verifier' => str_repeat('a', 43)])
            ->assertJsonStructure(['error']);
        self::assertStringContainsString('no-store', (string) $this->post('/oauth/token.php', ['grant_type' => 'client_credentials'])->headers->get('Cache-Control'));
    }
}
