<?php

declare(strict_types=1);

namespace Tests\Feature\Mcp;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Endpoints HTTP do MCP para clientes de IA (antes public/mcp.php, public/oauth/metadata.php e public/oauth/token.php).
 */
final class McpHttpEndpointsTest extends TestCase
{
    use RefreshDatabase;

    private string $keyDirectory;

    protected function setUp(): void
    {
        parent::setUp();
        // Par de chaves RSA descartável, como o instalador gera para o servidor OAuth.
        $this->keyDirectory = sys_get_temp_dir() . '/grupizo-mcp-keys-' . bin2hex(random_bytes(6));
        mkdir($this->keyDirectory, 0700);
        $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        self::assertNotFalse($key);
        openssl_pkey_export_to_file($key, $this->keyDirectory . '/private.key');
        $details = openssl_pkey_get_details($key);
        self::assertIsArray($details);
        file_put_contents($this->keyDirectory . '/public.key', $details['key']);
        chmod($this->keyDirectory . '/private.key', 0600);
        chmod($this->keyDirectory . '/public.key', 0600);
        config([
            'app.url' => 'https://painel.example.test',
            'grupizo.legacy_env.MCP_ENABLED' => true,
            'grupizo.legacy_env.MCP_OAUTH_PRIVATE_KEY_PATH' => $this->keyDirectory . '/private.key',
            'grupizo.legacy_env.MCP_OAUTH_PUBLIC_KEY_PATH' => $this->keyDirectory . '/public.key',
            'grupizo.legacy_env.MCP_OAUTH_ENCRYPTION_KEY' => 'base64:' . base64_encode(random_bytes(32)),
        ]);
    }

    protected function tearDown(): void
    {
        foreach (['private.key', 'public.key'] as $file) {
            @unlink($this->keyDirectory . '/' . $file);
        }
        @rmdir($this->keyDirectory);
        parent::tearDown();
    }

    public function testEverythingAnswersNotFoundWhileMcpIsDisabled(): void
    {
        config(['grupizo.legacy_env.MCP_ENABLED' => false]);

        $this->postJson('/mcp', [])->assertNotFound();
        $this->get('/.well-known/oauth-authorization-server')->assertNotFound();
        $this->post('/oauth/token.php', ['grant_type' => 'authorization_code'])->assertNotFound();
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
