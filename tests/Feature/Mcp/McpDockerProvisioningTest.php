<?php

declare(strict_types=1);

namespace Tests\Feature\Mcp;

use App\Domain\Mcp\McpCimdClients;
use App\Domain\Mcp\McpScopes;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use PHPUnit\Framework\Attributes\TestWith;
use ReflectionProperty;
use stdClass;
use Tests\Support\CampaignFixtures;
use Tests\Support\McpOAuthKeys;
use Tests\TestCase;

final class McpDockerProvisioningTest extends TestCase
{
    use CampaignFixtures;
    use McpOAuthKeys;
    use RefreshDatabase;

    private const COMMAND = 'grupizo:provision-mcp-oauth';
    private const CLIENT = 'https://client.example.test/metadata';
    private const CALLBACK = 'https://client.example.test/callback';

    private string $keyStorage;

    protected function setUp(): void
    {
        parent::setUp();
        $this->keyStorage = sys_get_temp_dir() . '/grupizo-mcp-volume-' . bin2hex(random_bytes(12));
        mkdir($this->keyStorage, 0700);
        $this->app->useStoragePath($this->keyStorage);
        $this->beforeApplicationDestroyed(fn (): bool => File::deleteDirectory($this->keyStorage));
        config([
            'app.url' => 'https://painel.example.test',
            'grupizo.legacy_env.MCP_ENABLED' => true,
            'grupizo.legacy_env.MCP_OAUTH_PRIVATE_KEY_PATH' => null,
            'grupizo.legacy_env.MCP_OAUTH_PUBLIC_KEY_PATH' => null,
            'grupizo.legacy_env.MCP_OAUTH_ENCRYPTION_KEY' => null,
        ]);
    }

    public function test_clean_volume_provisions_private_material_once(): void
    {
        $this->artisan(self::COMMAND)->doesntExpectOutput()->assertSuccessful();
        $before = $this->materialHashes();
        $this->artisan(self::COMMAND)->doesntExpectOutput()->assertSuccessful();

        self::assertSame($before, $this->materialHashes());
        self::assertNull(config('grupizo.legacy_env.MCP_OAUTH_ENCRYPTION_KEY'));
        if (PHP_OS_FAMILY !== 'Windows') {
            foreach (['mcp-oauth', 'mcp-oauth/managed'] as $directory) {
                self::assertSame(0700, fileperms(storage_path($directory)) & 0777);
            }
            foreach (['private.pem', 'public.pem', 'encryption.key'] as $name) {
                self::assertSame(0600, fileperms(storage_path('mcp-oauth/managed/' . $name)) & 0777);
            }
        }
    }

    public function test_explicit_opt_out_skips_material_and_discovery(): void
    {
        config(['grupizo.legacy_env.MCP_ENABLED' => false, 'grupizo.legacy_env.MCP_OAUTH_PRIVATE_KEY_PATH' => '/missing']);
        $this->artisan(self::COMMAND)->assertSuccessful();
        self::assertDirectoryDoesNotExist(storage_path('mcp-oauth'));
        $this->get('/.well-known/oauth-authorization-server')->assertNotFound();
        $this->postJson('/mcp', [])->assertNotFound();
    }

    public function test_complete_custom_paths_are_not_replaced_or_copied_to_the_default_location(): void
    {
        $this->enableMcpWithKeys();
        $private = (string) config('grupizo.legacy_env.MCP_OAUTH_PRIVATE_KEY_PATH');
        $public = (string) config('grupizo.legacy_env.MCP_OAUTH_PUBLIC_KEY_PATH');
        $existing = [hash_file('sha256', $private), hash_file('sha256', $public)];

        $this->artisan(self::COMMAND)->assertSuccessful();

        self::assertSame($existing, [hash_file('sha256', $private), hash_file('sha256', $public)]);
        self::assertDirectoryDoesNotExist(storage_path('mcp-oauth'));

        config(['grupizo.legacy_env.MCP_OAUTH_ENCRYPTION_KEY' => 'invalid']);
        $this->artisan(self::COMMAND)->expectsOutput('MCP OAuth encryption key must contain 32 base64-encoded bytes.')->assertFailed();
        self::assertSame($existing, [hash_file('sha256', $private), hash_file('sha256', $public)]);
    }

    public function test_partial_explicit_settings_fail_without_generating_fallback_material(): void
    {
        config(['grupizo.legacy_env.MCP_OAUTH_PRIVATE_KEY_PATH' => '/missing']);
        $this->artisan(self::COMMAND)->expectsOutput('MCP OAuth requires all three explicit settings or none of them.')->assertFailed();
        self::assertDirectoryDoesNotExist(storage_path('mcp-oauth'));
    }

    #[TestWith(['mcp-oauth/private.pem', 'Existing MCP OAuth files require explicit configuration. They were preserved.'])]
    #[TestWith(['mcp-oauth/managed/private.pem', 'MCP OAuth managed files are incomplete or have unsafe permissions.'])]
    public function test_existing_partial_material_is_preserved(string $relative, string $error): void
    {
        mkdir(storage_path('mcp-oauth'), 0700);
        $path = storage_path($relative);
        if (!is_dir(dirname($path))) {
            mkdir(dirname($path), 0700);
        }
        file_put_contents($path, 'pre-existing fixture');
        chmod($path, 0600);

        $this->artisan(self::COMMAND)->expectsOutput($error)->assertFailed();
        self::assertSame('pre-existing fixture', file_get_contents($path));
        self::assertFileDoesNotExist(storage_path('mcp-oauth/managed/encryption.key'));
    }

    public function test_generated_keys_support_discovery_consent_pkce_and_read_tools(): void
    {
        $this->artisan(self::COMMAND)->assertSuccessful();
        $resource = 'https://painel.example.test/mcp';
        $verifier = str_repeat('v', 64);
        $query = [
            'response_type' => 'code', 'client_id' => self::CLIENT, 'redirect_uri' => self::CALLBACK,
            'code_challenge' => rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '='),
            'code_challenge_method' => 'S256', 'resource' => $resource, 'scope' => 'account:read', 'state' => 'fixture',
        ];
        $cimd = new McpCimdClients();
        $client = $cimd->parseMetadata(self::CLIENT, [
            'client_id' => self::CLIENT, 'client_name' => 'Fixture local', 'redirect_uris' => [self::CALLBACK],
            'token_endpoint_auth_method' => 'none', 'grant_types' => ['authorization_code'], 'response_types' => ['code'],
        ]);
        // Seed the request-local CIMD cache to exercise OAuth without any DNS or HTTP egress.
        (new ReflectionProperty($cimd, 'resolved'))->setValue($cimd, [self::CLIENT => $client]);
        $this->app->instance(McpCimdClients::class, $cimd);

        $this->get('/.well-known/oauth-authorization-server')->assertOk()->assertJsonPath('scopes_supported', app(McpScopes::class)->allRead());
        $this->get('/.well-known/oauth-protected-resource/mcp')->assertOk()->assertJsonPath('resource', $resource);
        $this->postJson($resource, ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list'])->assertUnauthorized();
        $this->post('/oauth/token.php', ['grant_type' => 'authorization_code', 'client_id' => self::CLIENT,
            'redirect_uri' => self::CALLBACK, 'code' => 'invalid', 'code_verifier' => $verifier])
            ->assertBadRequest()->assertJsonStructure(['error']);

        $authorize = '/oauth/authorize.php?' . http_build_query($query);
        $this->get($authorize)->assertRedirect(route('login'));
        $workspace = $this->campaignWorkspace();
        $this->actingAs($workspace['owner'])->get($authorize)->assertOk()->assertSee('Fixture local')->assertDontSee('value="write"', false);
        $nonce = session('mcp_oauth_pending.nonce');
        self::assertIsString($nonce);
        $location = $this->post('/oauth/authorize.php', [
            'decision' => 'approve', 'nonce' => $nonce, 'client_ids' => [$workspace['client']],
            'scopes' => ['account:read'], 'permission_mode' => 'read',
        ])->assertRedirect()->headers->get('Location');
        self::assertIsString($location);
        self::assertStringStartsWith(self::CALLBACK . '?', $location);
        parse_str((string) parse_url($location, PHP_URL_QUERY), $callback);
        self::assertIsString($callback['code'] ?? null);

        $this->app['auth']->guard()->logout();
        $token = $this->post('/oauth/token.php', [
            'grant_type' => 'authorization_code', 'code' => $callback['code'], 'client_id' => self::CLIENT,
            'redirect_uri' => self::CALLBACK, 'code_verifier' => $verifier, 'resource' => $resource,
        ])->assertOk()->json('access_token');
        self::assertIsString($token);

        $this->postJson($resource, [
            'jsonrpc' => '2.0', 'id' => 2, 'method' => 'tools/list', 'params' => ['_meta' => [
                'io.modelcontextprotocol/protocolVersion' => '2026-07-28',
                'io.modelcontextprotocol/clientInfo' => ['name' => 'Fixture local', 'version' => '1.0'],
                'io.modelcontextprotocol/clientCapabilities' => new stdClass(),
            ]],
        ], [
            'Accept' => 'application/json, text/event-stream', 'Authorization' => 'Bearer ' . $token,
            'MCP-Protocol-Version' => '2026-07-28', 'Mcp-Method' => 'tools/list',
        ])->assertOk()->assertJsonPath('result.tools.0.name', 'account')->assertJsonCount(1, 'result.tools');
    }

    /** @return list<string|false> */
    private function materialHashes(): array
    {
        return array_map(
            static fn (string $name): string|false => hash_file('sha256', storage_path('mcp-oauth/managed/' . $name)),
            ['private.pem', 'public.pem', 'encryption.key']
        );
    }
}
