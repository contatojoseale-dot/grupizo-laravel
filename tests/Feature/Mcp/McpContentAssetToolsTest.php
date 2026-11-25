<?php

declare(strict_types=1);

namespace Tests\Feature\Mcp;

use App\Domain\Mcp\McpAuthorizationRepository;
use App\Domain\Mcp\McpContentAssetTools;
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
 * Porte de tests/mcp_content_asset_tools_smoke.php do original.
 */
final class McpContentAssetToolsTest extends TestCase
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
        foreach (['20260903_add_organizations_and_team', '20260903_add_subscription_plans',
            '20260904_add_admin_backoffice', '20260914_centralized_audit'] as $migration) {
        }
        $pdo->exec("INSERT INTO mcp_authorizations (id,user_id,user_session_version,oauth_client_id,client_name,scopes_json) SELECT 1,id,session_version,'https://test.example/metadata','Teste','[\"campaigns:drafts:edit\"]' FROM users WHERE id=1");
        $pdo->exec('INSERT INTO mcp_authorization_clients (authorization_id,client_id) VALUES (1,10)');
        $repo = new McpAuthorizationRepository($pdo);
        $context = new McpTokenContext(1, 1, $repo, [McpScopes::EDIT_DRAFTS]);
        $tools = new McpContentAssetTools($context);
        $png = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+aN9kAAAAASUVORK5CYII=';
        $paths = [];
        $reject = static function (callable $action): void {
            try {
                $action();
            } catch (DomainException|InvalidArgumentException) {
                return;
            }
            throw new RuntimeException('Unauthorized or divergent upload was accepted.');
        };
        try {
            $image = $tools->imageUpload(10, 'message', 'safe.png', $png, 'asset-image-create-0001');
            $paths[] = app(McpContentAssets::class)->resolve(
                $context,
                10,
                McpScopes::EDIT_DRAFTS,
                $image['asset_id'],
                $image['asset_sha256'],
                'image'
            )['path'];
            if ($tools->imageUpload(10, 'message', 'safe.png', $png, 'asset-image-create-0001') !== $image
                || (int) $pdo->query('SELECT COUNT(*) FROM mcp_content_assets')->fetchColumn() !== 1) {
                throw new RuntimeException('Image upload was not idempotent.');
            }
            $reject(fn () => $tools->imageUpload(20, 'message', 'safe.png', $png, 'asset-image-cross-0001'));
            $reject(fn () => $tools->imageUpload(10, 'model', 'safe.png', $png, 'asset-image-create-0001'));
            $reject(fn () => $tools->imageUpload(10, 'message', '../unsafe.png', $png, 'asset-image-unsafe-0001'));
            try {
                $tools->imageUploadForMcp(10, 'message', '../unsafe.png', $png, 'asset-image-unsafe-mcp-0001');
                throw new RuntimeException('Invalid upload accepted through MCP.');
            } catch (\Mcp\Exception\ToolCallException $error) {
                if ($error->getMessage() === '') {
                    throw new RuntimeException('MCP upload error omitted guidance.');
                }
            }
            $samples = str_repeat("\0\0", 800);
            $wav = 'RIFF' . pack('V', 36 + strlen($samples)) . 'WAVEfmt ' . pack('VvvVVvv', 16, 1, 1, 8000, 16000, 2, 16)
                . 'data' . pack('V', strlen($samples)) . $samples;
            $audio = $tools->audioUpload(10, 'safe.wav', base64_encode($wav), 'asset-audio-create-0001');
            $paths[] = app(McpContentAssets::class)->resolve(
                $context,
                10,
                McpScopes::EDIT_DRAFTS,
                $audio['asset_id'],
                $audio['asset_sha256'],
                'audio'
            )['path'];
            if ($tools->audioUpload(10, 'safe.wav', base64_encode($wav), 'asset-audio-create-0001') !== $audio
                || (int) $pdo->query('SELECT COUNT(*) FROM mcp_content_assets')->fetchColumn() !== 2) {
                throw new RuntimeException('Audio upload was not idempotent.');
            }
            $reject(fn () => $tools->audioUpload(10, 'spoof.mp3', base64_encode($wav), 'asset-audio-spoof-0001'));
            if ((int) $pdo->query("SELECT COUNT(*) FROM security_audit_log WHERE event_name IN ('mcp_content_image_uploaded','mcp_content_audio_uploaded')")->fetchColumn() !== 2) {
                throw new RuntimeException('Asset upload audit is incomplete.');
            }
            $repo->revoke(1, 1);
            $reject(fn () => $tools->imageUpload(10, 'message', 'safe.png', $png, 'asset-image-revoked-0001'));
            $reject(fn () => app(McpContentAssets::class)->resolve(
                $context,
                10,
                McpScopes::EDIT_DRAFTS,
                $image['asset_id'],
                $image['asset_sha256'],
                'image'
            ));
        } finally {
            foreach ($paths as $path) {
                app(McpContentAssets::class)->removePath($path, str_ends_with($path, '.ogg') ? 'audio' : 'image');
            }
        }
        // Original: MCP content upload: ownership, MIME, stable identity, audit and revocation OK

        // As conferências acima lançam exceção se o comportamento do original não se mantiver.
        $this->addToAssertionCount(1);
    }
}
