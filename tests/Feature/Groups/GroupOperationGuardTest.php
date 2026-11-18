<?php

declare(strict_types=1);

namespace Tests\Feature\Groups;

use App\Domain\Groups\GroupOperationGuard;
use App\Domain\WhatsApp\Contracts\CommunityPermissionGuardInterface;
use App\Domain\WhatsApp\WhatsAppConnector;
use App\Domain\Workers\EgressHttp;
use App\Models\User;
use DomainException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

final class GroupOperationGuardTest extends TestCase
{
    use RefreshDatabase;

    public function testDetectsActiveLedgerFencesAndClearsOnceOperationsComplete(): void
    {
        $guard = $this->app->make(GroupOperationGuard::class);
        $user = User::factory()->create(['email' => 'guard-groups@example.test']);

        $clientId = (int) DB::table('clients')->insertGetId([
            'user_id' => $user->id,
            'name' => 'Cliente Guard',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $accountId = (int) DB::table('whatsapp_accounts')->insertGetId([
            'client_id' => $clientId,
            'connection_id' => 'conn-guard-01',
            'display_name' => 'Principal',
            'phone_number' => '5511999990001',
            'connection_status' => 'connected',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $catalogId = (int) DB::table('whatsapp_group_catalog')->insertGetId([
            'whatsapp_account_id' => $accountId,
            'group_jid' => '120000009999@g.us',
            'entity_type' => 'group',
            'group_name' => 'Grupo Guard',
            'member_count' => 10,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $campaignId = (int) DB::table('campaigns')->insertGetId([
            'client_id' => $clientId,
            'whatsapp_account_id' => $accountId,
            'name' => 'Campanha Guard',
            'message_text' => 'Texto',
            'status' => 'active',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $authorizationId = (int) DB::table('mcp_authorizations')->insertGetId([
            'user_id' => $user->id,
            'user_session_version' => 1,
            'oauth_client_id' => 'https://mcp.example.test',
            'client_name' => 'MCP Test',
            'scopes_json' => '[]',
            'created_at' => now(),
        ]);

        self::assertFalse($guard->hasBlockingCatalogMutation($catalogId, '120000009999@g.us'));
        self::assertFalse($guard->hasBlockingPhotoIntent($catalogId));

        // 1. Metadata edit fence.
        $metadataEditId = (int) DB::table('mcp_group_metadata_edits')->insertGetId([
            'authorization_id' => $authorizationId,
            'user_id' => $user->id,
            'client_id' => $clientId,
            'catalog_id' => $catalogId,
            'connection_id' => 'conn-guard-01',
            'entity_jid' => '120000009999@g.us',
            'entity_type' => 'group',
            'idempotency_key' => 'meta-0001',
            'params_sha256' => str_repeat('a', 64),
            'expected_name' => 'Grupo Guard',
            'expected_description' => '',
            'new_name' => 'Grupo Novo',
            'new_description' => '',
            'status' => 'dispatching',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        self::assertTrue($guard->hasBlockingMetadataIntent($catalogId));
        self::assertTrue($guard->hasBlockingCatalogMutation($catalogId, '120000009999@g.us'));

        DB::table('mcp_group_metadata_edits')->where('id', $metadataEditId)->update(['status' => 'completed']);
        self::assertFalse($guard->hasBlockingMetadataIntent($catalogId));

        // 2. Photo edit fence (active_catalog_id + entity_jid).
        DB::table('mcp_operation_approvals')->insert([
            'id' => 'appr-photo-0001',
            'authorization_id' => $authorizationId,
            'user_id' => $user->id,
            'client_id' => $clientId,
            'scope' => 'groups.photo.write',
            'tool_name' => 'grupizo_group_photo_update',
            'params_sha256' => str_repeat('b', 64),
            'summary_json' => '{}',
            'status' => 'approved',
            'expires_at_epoch' => time() + 600,
            'created_at' => now(),
        ]);

        DB::table('mcp_group_photo_edits')->insert([
            'approval_id' => 'appr-photo-0001',
            'authorization_id' => $authorizationId,
            'user_id' => $user->id,
            'client_id' => $clientId,
            'catalog_id' => $catalogId,
            'active_catalog_id' => $catalogId,
            'connection_id' => 'conn-guard-01',
            'entity_jid' => '120000009999@g.us',
            'entity_type' => 'group',
            'expected_name' => 'Grupo Guard',
            'expected_description' => '',
            'active_entity_jid' => '120000009999@g.us',
            'image_sha256' => str_repeat('c', 64),
            'image_path' => 'campaign-group-uploads/photo.jpg',
            'status' => 'dispatching',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        self::assertTrue($guard->hasBlockingPhotoIntent($catalogId));
        self::assertTrue($guard->hasBlockingPhotoJid('120000009999@g.us'));
        self::assertTrue($guard->hasBlockingCatalogMutation($catalogId, '120000009999@g.us'));

        DB::table('mcp_group_photo_edits')->where('approval_id', 'appr-photo-0001')->update([
            'active_catalog_id' => null,
            'active_entity_jid' => null,
            'status' => 'completed',
        ]);
        self::assertFalse($guard->hasBlockingPhotoIntent($catalogId));
        self::assertFalse($guard->hasBlockingPhotoJid('120000009999@g.us'));

        // 3. Community permission fence.
        DB::table('mcp_community_permission_edits')->insert([
            'approval_id' => 'appr-perm-0001',
            'authorization_id' => $authorizationId,
            'user_id' => $user->id,
            'client_id' => $clientId,
            'catalog_id' => $catalogId,
            'active_entity_jid' => '120000009999@g.us',
            'connection_id' => 'conn-guard-01',
            'entity_jid' => '120000009999@g.us',
            'expected_json' => '{}',
            'desired_json' => '{}',
            'params_sha256' => str_repeat('d', 64),
            'status' => 'dispatching',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        self::assertInstanceOf(CommunityPermissionGuardInterface::class, $guard);
        self::assertTrue($guard->hasBlockingJid('120000009999@g.us'));
        self::assertTrue($guard->hasBlockingCommunityPermissionJid('120000009999@g.us'));
        self::assertTrue($guard->hasBlockingCatalogMutation($catalogId, '120000009999@g.us'));

        $connector = new WhatsAppConnector(
            $this->app->make(HttpFactory::class),
            $this->app->make(EgressHttp::class),
            $guard,
            null,
            'http://127.0.0.1:4100',
            'test-token',
        );

        $thrown = false;
        try {
            $connector->updateCommunitySettings('conn-guard-01', '120000009999@g.us', [
                'announce' => true,
                'locked' => true,
                'memberAddMode' => 'admin_add',
                'joinApproval' => 'off',
                'generalChatEnabled' => false,
                'groupCreationMode' => 'admins',
            ]);
        } catch (DomainException $exception) {
            $thrown = true;
            self::assertSame('Permissões desta comunidade aguardam confirmação de uma operação MCP.', $exception->getMessage());
        }
        self::assertTrue($thrown);

        DB::table('mcp_community_permission_edits')->where('approval_id', 'appr-perm-0001')->update([
            'active_entity_jid' => null,
            'status' => 'completed',
        ]);
        self::assertFalse($guard->hasBlockingJid('120000009999@g.us'));
        self::assertFalse($guard->hasBlockingCommunityPermissionJid('120000009999@g.us'));

        // 4. Campaign group provision fence (in-flight vs completed).
        DB::table('campaign_group_provision_operations')->insert([
            'operation_key' => str_repeat('e', 32),
            'campaign_id' => $campaignId,
            'user_id' => $user->id,
            'kind' => 'import',
            'connection_id' => 'conn-guard-01',
            'payload_json' => '{}',
            'status' => 'provisioning',
            'external_group_jid' => '120000009999@g.us',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        self::assertTrue($guard->hasBlockingGroupProvisionJid('120000009999@g.us'));
        self::assertTrue($guard->hasBlockingCatalogMutation($catalogId, '120000009999@g.us'));

        DB::table('campaign_group_provision_operations')
            ->where('operation_key', str_repeat('e', 32))
            ->update(['status' => 'completed']);
        self::assertFalse($guard->hasBlockingGroupProvisionJid('120000009999@g.us'));
        self::assertFalse($guard->hasBlockingCatalogMutation($catalogId, '120000009999@g.us'));
    }
}
