<?php

declare(strict_types=1);

namespace Tests\Feature\WhatsApp;

use App\Domain\WhatsApp\WhatsAppAccountRepository;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Tests\TestCase;

final class WhatsAppAccountRepositoryTest extends TestCase
{
    use RefreshDatabase;

    private function seedOwnerOrganization(User $owner): int
    {
        $organizationId = (int) DB::table('organizations')->insertGetId([
            'owner_user_id' => $owner->id,
            'name' => 'Org ' . $owner->id,
        ]);
        DB::table('organization_members')->insert([
            'organization_id' => $organizationId,
            'user_id' => $owner->id,
            'invited_name' => 'Owner',
            'email' => $owner->email,
            'role' => 'owner',
            'all_clients' => true,
            'status' => 'active',
        ]);

        return $organizationId;
    }

    public function testUsageStatsForClientOwnedMatchesReferenceContractAndIsolatesClients(): void
    {
        $ownerA = User::factory()->create(['email' => 'owner@example.test']);
        $ownerB = User::factory()->create(['email' => 'other@example.test']);
        $this->seedOwnerOrganization($ownerA);
        $this->seedOwnerOrganization($ownerB);

        $clientA = (int) DB::table('clients')->insertGetId(['user_id' => $ownerA->id, 'name' => 'Cliente A']);
        $clientB = (int) DB::table('clients')->insertGetId(['user_id' => $ownerB->id, 'name' => 'Cliente B']);

        $accountPrimary = (int) DB::table('whatsapp_accounts')->insertGetId([
            'client_id' => $clientA,
            'connection_id' => str_repeat('1', 32),
            'display_name' => 'Principal',
            'phone_number' => '5511999999900',
            'connection_status' => 'connected',
        ]);
        $accountSecondary = (int) DB::table('whatsapp_accounts')->insertGetId([
            'client_id' => $clientA,
            'connection_id' => str_repeat('2', 32),
            'display_name' => 'Secundário',
            'phone_number' => '5511999999901',
            'connection_status' => 'connected',
        ]);
        $accountOther = (int) DB::table('whatsapp_accounts')->insertGetId([
            'client_id' => $clientB,
            'connection_id' => str_repeat('3', 32),
            'display_name' => 'Outro cliente',
            'phone_number' => '5511999999999',
            'connection_status' => 'connected',
        ]);

        $campaignMain = (int) DB::table('campaigns')->insertGetId([
            'client_id' => $clientA,
            'whatsapp_account_id' => $accountPrimary,
            'name' => 'Campanha principal',
            'message_text' => 'Mensagem',
            'status' => 'active',
            'structure_type' => 'community',
        ]);
        $campaignSecondary = (int) DB::table('campaigns')->insertGetId([
            'client_id' => $clientA,
            'whatsapp_account_id' => $accountSecondary,
            'name' => 'Campanha secundária',
            'message_text' => 'Mensagem',
            'status' => 'active',
            'structure_type' => 'community',
        ]);
        $campaignExternal = (int) DB::table('campaigns')->insertGetId([
            'client_id' => $clientB,
            'whatsapp_account_id' => $accountOther,
            'name' => 'Campanha externa',
            'message_text' => 'Mensagem',
            'status' => 'active',
            'structure_type' => 'community',
        ]);

        DB::table('campaign_whatsapp_accounts')->insert([
            [
                'campaign_id' => $campaignMain,
                'whatsapp_account_id' => $accountPrimary,
                'execution_weight' => 100,
                'is_primary' => true,
                'provisioning_status' => 'active',
            ],
            [
                'campaign_id' => $campaignSecondary,
                'whatsapp_account_id' => $accountPrimary,
                'execution_weight' => 0,
                'is_primary' => false,
                'provisioning_status' => 'pending',
            ],
            [
                'campaign_id' => $campaignSecondary,
                'whatsapp_account_id' => $accountSecondary,
                'execution_weight' => 100,
                'is_primary' => true,
                'provisioning_status' => 'active',
            ],
            [
                'campaign_id' => $campaignExternal,
                'whatsapp_account_id' => $accountOther,
                'execution_weight' => 100,
                'is_primary' => true,
                'provisioning_status' => 'active',
            ],
        ]);

        $communityActive = (int) DB::table('campaign_community_instances')->insertGetId([
            'campaign_id' => $campaignMain,
            'community_jid' => '120000000001@g.us',
            'community_sequence' => 1,
            'community_name' => 'Comunidade ativa',
            'status' => 'active',
        ]);
        $communityFailed = (int) DB::table('campaign_community_instances')->insertGetId([
            'campaign_id' => $campaignMain,
            'community_jid' => '120000000002@g.us',
            'community_sequence' => 2,
            'community_name' => 'Comunidade com falha',
            'status' => 'failed',
        ]);
        $communityFull = (int) DB::table('campaign_community_instances')->insertGetId([
            'campaign_id' => $campaignSecondary,
            'community_jid' => '120000000003@g.us',
            'community_sequence' => 1,
            'community_name' => 'Comunidade cheia',
            'status' => 'full',
        ]);
        $communityExternal = (int) DB::table('campaign_community_instances')->insertGetId([
            'campaign_id' => $campaignExternal,
            'community_jid' => '120000000004@g.us',
            'community_sequence' => 1,
            'community_name' => 'Comunidade externa',
            'status' => 'active',
        ]);

        $broadcastA = (int) DB::table('campaign_broadcasts')->insertGetId([
            'campaign_id' => $campaignMain,
            'whatsapp_account_id' => $accountPrimary,
            'message_text' => 'Mensagem A',
            'delivery_mode' => 'now',
            'status' => 'completed',
        ]);
        $broadcastB = (int) DB::table('campaign_broadcasts')->insertGetId([
            'campaign_id' => $campaignSecondary,
            'whatsapp_account_id' => $accountSecondary,
            'message_text' => 'Mensagem B',
            'delivery_mode' => 'now',
            'status' => 'completed',
        ]);
        $broadcastExternal = (int) DB::table('campaign_broadcasts')->insertGetId([
            'campaign_id' => $campaignExternal,
            'whatsapp_account_id' => $accountOther,
            'message_text' => 'Mensagem externa',
            'delivery_mode' => 'now',
            'status' => 'completed',
        ]);

        DB::table('campaign_broadcast_targets')->insert([
            [
                'broadcast_id' => $broadcastA,
                'whatsapp_account_id' => $accountPrimary,
                'community_instance_id' => $communityActive,
                'community_jid' => '120000000001@g.us',
                'status' => 'sent',
                'sent_at' => now(),
            ],
            [
                'broadcast_id' => $broadcastA,
                'whatsapp_account_id' => $accountPrimary,
                'community_instance_id' => $communityFailed,
                'community_jid' => '120000000002@g.us',
                'status' => 'failed',
                'sent_at' => null,
            ],
            [
                'broadcast_id' => $broadcastB,
                'whatsapp_account_id' => null,
                'community_instance_id' => $communityFull,
                'community_jid' => '120000000003@g.us',
                'status' => 'sent',
                'sent_at' => now(),
            ],
            [
                'broadcast_id' => $broadcastExternal,
                'whatsapp_account_id' => $accountOther,
                'community_instance_id' => $communityExternal,
                'community_jid' => '120000000004@g.us',
                'status' => 'sent',
                'sent_at' => now(),
            ],
        ]);

        $repository = $this->app->make(WhatsAppAccountRepository::class);

        $stats = $repository->usageStatsForClientOwned($clientA, $ownerA->id);
        self::assertSame([$accountPrimary, $accountSecondary], array_keys($stats));
        self::assertSame(['community_count' => 1, 'campaign_count' => 1, 'message_count' => 1], $stats[$accountPrimary]);
        self::assertSame(['community_count' => 1, 'campaign_count' => 1, 'message_count' => 1], $stats[$accountSecondary]);

        // Cross-tenant access denied: ownerB cannot read clientA usage stats.
        self::assertSame([], $repository->usageStatsForClientOwned($clientA, $ownerB->id));

        $otherStats = $repository->usageStatsForClientOwned($clientB, $ownerB->id);
        self::assertSame(['community_count' => 1, 'campaign_count' => 1, 'message_count' => 1], $otherStats[$accountOther]);
    }

    public function testCrudStatusTransitionsAndScopedMemberTenantIsolation(): void
    {
        $owner = User::factory()->create(['email' => 'org-owner@example.test']);
        $scopedMember = User::factory()->create(['email' => 'scoped-member@example.test']);
        $disabledMember = User::factory()->create(['email' => 'disabled-member@example.test']);
        $outsider = User::factory()->create(['email' => 'outsider@example.test']);

        $organizationId = (int) DB::table('organizations')->insertGetId([
            'owner_user_id' => $owner->id,
            'name' => 'Grupizo Org',
        ]);
        $clientAllowed = (int) DB::table('clients')->insertGetId(['user_id' => $owner->id, 'name' => 'Cliente Permitido']);
        $clientForbidden = (int) DB::table('clients')->insertGetId(['user_id' => $owner->id, 'name' => 'Cliente Restrito']);

        DB::table('organization_members')->insert([
            'organization_id' => $organizationId,
            'user_id' => $owner->id,
            'invited_name' => 'Owner',
            'email' => $owner->email,
            'role' => 'owner',
            'all_clients' => true,
            'status' => 'active',
        ]);

        $scopedMemberRowId = (int) DB::table('organization_members')->insertGetId([
            'organization_id' => $organizationId,
            'user_id' => $scopedMember->id,
            'invited_name' => 'Scoped',
            'email' => $scopedMember->email,
            'role' => 'member',
            'all_clients' => false,
            'status' => 'active',
        ]);
        DB::table('member_client_access')->insert([
            'organization_member_id' => $scopedMemberRowId,
            'client_id' => $clientAllowed,
        ]);

        DB::table('organization_members')->insert([
            'organization_id' => $organizationId,
            'user_id' => $disabledMember->id,
            'invited_name' => 'Disabled',
            'email' => $disabledMember->email,
            'role' => 'member',
            'all_clients' => true,
            'status' => 'disabled',
        ]);

        $repository = $this->app->make(WhatsAppAccountRepository::class);

        $connAllowed = str_repeat('a', 32);
        $connForbidden = str_repeat('b', 32);

        $idAllowed = $repository->registerNumber($clientAllowed, $connAllowed, 'Atendimento', '5511988887777');
        $idForbidden = $repository->registerNumber($clientForbidden, $connForbidden, 'Diretoria', '5511977776666');

        self::assertCount(2, $repository->allForUser($owner->id));
        self::assertCount(1, $repository->allForUser($scopedMember->id));
        self::assertSame([], $repository->allForUser($disabledMember->id));
        self::assertSame([], $repository->allForUser($outsider->id));

        self::assertCount(1, $repository->allForClientOwned($clientAllowed, $scopedMember->id));
        self::assertSame([], $repository->allForClientOwned($clientForbidden, $scopedMember->id));

        self::assertNotNull($repository->findOwned($idAllowed, $scopedMember->id));
        self::assertNull($repository->findOwned($idForbidden, $scopedMember->id));
        self::assertNull($repository->findOwned($idAllowed, $outsider->id));

        self::assertSame([], $repository->findOwnedForClientByConnectionIds($clientAllowed, $scopedMember->id, []));
        self::assertCount(1, $repository->findOwnedForClientByConnectionIds(
            $clientAllowed,
            $scopedMember->id,
            [$connAllowed, $connForbidden],
        ));

        // Phone uniqueness helper inside same client.
        self::assertTrue($repository->phoneExistsForClientExceptConnection($clientAllowed, '5511988887777', str_repeat('c', 32)));
        self::assertFalse($repository->phoneExistsForClientExceptConnection($clientAllowed, '5511988887777', $connAllowed));

        // Status transitions preserve connected_at once connected.
        $repository->updateStatus($idAllowed, 'connected', '5511988887778');
        $connectedRow = $repository->findOwned($idAllowed, $owner->id);
        self::assertNotNull($connectedRow);
        self::assertSame('connected', $connectedRow['connection_status']);
        self::assertSame('5511988887778', $connectedRow['phone_number']);
        self::assertNotNull($connectedRow['connected_at']);

        // Denied mutations for outsider & scoped member on forbidden client.
        self::assertFalse($repository->updateOwnedByConnectionId($connForbidden, $scopedMember->id, 'Hack', '5511900000000', true));
        self::assertFalse($repository->deleteOwnedByConnectionId($connForbidden, $scopedMember->id));
        self::assertFalse($repository->deleteOwnedByConnectionId($connAllowed, $outsider->id));

        // Authorized update with resetConnection resets status to registered and clears connected_at.
        self::assertTrue($repository->updateOwnedByConnectionId($connAllowed, $scopedMember->id, 'Suporte VIP', '5511988889999', true));
        $resetRow = $repository->findOwnedByConnectionId($connAllowed, $scopedMember->id);
        self::assertNotNull($resetRow);
        self::assertSame('Suporte VIP', $resetRow['display_name']);
        self::assertSame('registered', $resetRow['connection_status']);
        self::assertNull($resetRow['connected_at']);

        self::assertTrue($repository->deleteOwnedByConnectionId($connAllowed, $scopedMember->id));
        self::assertNull($repository->findOwned($idAllowed, $owner->id));

        $this->expectException(InvalidArgumentException::class);
        $repository->updateStatus($idForbidden, 'unknown_status');
    }
}
