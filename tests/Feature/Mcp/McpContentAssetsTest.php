<?php

declare(strict_types=1);

namespace Tests\Feature\Mcp;

use App\Domain\Mcp\McpAuthorizationRepository;
use App\Domain\Mcp\McpContentAssets;
use App\Domain\Mcp\McpScopes;
use App\Domain\Mcp\McpTokenContext;
use App\Support\LegacyDb;
use DomainException;
use InvalidArgumentException;
use RuntimeException;
use Tests\Support\CampaignFixtures;
use Tests\Support\TruncatesDatabase;
use Tests\TestCase;

/**
 * Porte de tests/mcp_content_assets_smoke.php do original.
 */
final class McpContentAssetsTest extends TestCase
{
    use CampaignFixtures;
    use TruncatesDatabase;

    public function testOriginalScenario(): void
    {
        config(['grupizo.legacy_env.MCP_WRITE_DRAFTS_ENABLED' => '1']);


        $pdo = LegacyDb::connection();
        $pdo->exec("INSERT INTO users (id,email,password_hash,email_verified_at) VALUES (1,'owner@example.test','x',CURRENT_TIMESTAMP)");
        $pdo->exec("INSERT INTO clients (id,user_id,name) VALUES (10,1,'Permitido'),(20,1,'Não permitido')");
        $this->legacyOrganizations();
        $authorizations = new McpAuthorizationRepository($pdo);
        $pdo->exec("INSERT INTO mcp_authorizations (id,user_id,user_session_version,oauth_client_id,client_name,scopes_json) SELECT 1,id,session_version,'https://test.example/metadata','Teste','[\"campaigns:drafts:edit\"]' FROM users WHERE id=1");
        $pdo->exec('INSERT INTO mcp_authorization_clients (authorization_id,client_id) VALUES (1,10)');
        $grant = 1;
        $context = new McpTokenContext(1, $grant, $authorizations, [McpScopes::EDIT_DRAFTS]);
        $imageBytes = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAusB9Wl0WgAAAABJRU5ErkJggg==', true);
        if (!is_string($imageBytes)) {
            throw new RuntimeException('Invalid test image.');
        }
        $path = null;
        $audioPath = null;
        try {
            $stored = app(McpContentAssets::class)->stageImage($context, 10, McpScopes::EDIT_DRAFTS, 'message', $imageBytes, 'test.png');
            $path = $stored['path'];
            $resolved = app(McpContentAssets::class)->resolve($context, 10, McpScopes::EDIT_DRAFTS, $stored['id'], $stored['sha256'], 'image');
            if (realpath($resolved['path']) !== realpath($path) || $resolved['byte_size'] !== strlen($imageBytes)) {
                throw new RuntimeException('Asset did not resolve: ' . json_encode(['stored' => $stored, 'resolved' => $resolved]));
            }
            foreach ([
                fn () => app(McpContentAssets::class)->resolve($context, 20, McpScopes::EDIT_DRAFTS, $stored['id'], $stored['sha256'], 'image'),
                fn () => app(McpContentAssets::class)->resolve($context, 10, McpScopes::EDIT_DRAFTS, $stored['id'], str_repeat('a', 64), 'image'),
                fn () => app(McpContentAssets::class)->resolve($context, 10, McpScopes::EDIT_DRAFTS, $stored['id'], $stored['sha256'], 'image', 'model'),
                fn () => app(McpContentAssets::class)->stageImage($context, 10, McpScopes::EDIT_DRAFTS, 'message', $imageBytes, '../bad.png'),
                fn () => app(McpContentAssets::class)->stageImage($context, 10, McpScopes::EDIT_DRAFTS, 'message', $imageBytes, 'bad.jpg'),
            ] as $action) {
                try {
                    $action();
                    throw new RuntimeException('Unsafe asset action was accepted.');
                } catch (DomainException|InvalidArgumentException $expected) { /* expected */
                }
            }
            $samples = str_repeat("\0\0", 800);
            $wav = 'RIFF' . pack('V', 36 + strlen($samples)) . 'WAVEfmt ' . pack('VvvVVvv', 16, 1, 1, 8000, 16000, 2, 16)
                . 'data' . pack('V', strlen($samples)) . $samples;
            $audio = app(McpContentAssets::class)->stageAudio($context, 10, McpScopes::EDIT_DRAFTS, $wav, 'test.wav');
            $audioPath = $audio['path'];
            $audioResolved = app(McpContentAssets::class)->resolve($context, 10, McpScopes::EDIT_DRAFTS, $audio['id'], $audio['sha256'], 'audio');
            if ($audioResolved['mime_type'] !== 'audio/ogg' || realpath($audioResolved['path']) !== realpath($audioPath)) {
                throw new RuntimeException('Converted voice note did not resolve.');
            }
        } finally {
            if (is_string($path)) {
                app(McpContentAssets::class)->removePath($path);
            }
            if (is_string($audioPath)) {
                app(McpContentAssets::class)->removePath($audioPath, 'audio');
            }
        }
        // Original: MCP content assets: immutable client-scoped image and MIME validation OK

        // As conferências acima lançam exceção se o comportamento do original não se mantiver.
        $this->addToAssertionCount(1);
    }
}
