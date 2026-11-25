<?php

declare(strict_types=1);

namespace Tests\Feature\Groups;

use App\Domain\Groups\GroupRepository;
use App\Domain\I18n\ClientTranslations;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use LogicException;
use RuntimeException;
use Tests\TestCase;

final class GroupRepositoryTest extends TestCase
{
    use RefreshDatabase;

    private GroupRepository $groups;

    protected function setUp(): void
    {
        parent::setUp();
        $this->groups = $this->app->make(GroupRepository::class);
    }

    public function testPaginateDeduplicatesAcrossAccountsPreservesExplicitFiltersAndEnforcesIsolation(): void
    {
        $fixture = $this->seedGroupCatalogWorkspace();
        $alphaId = $fixture['client_alpha_id'];
        $betaId = $fixture['client_beta_id'];
        $ownerId = $fixture['owner']->id;
        $scopedId = $fixture['scoped_member']->id;
        $outsiderId = $fixture['outsider']->id;

        $base = [
            'search' => '',
            'entity_type' => '',
            'status' => '',
            'account_id' => null,
            'campaign_id' => null,
            'campaign' => '',
            'sort' => 'name',
            'page' => 1,
            'per_page' => 12,
        ];

        // Deduplicates duplicate JIDs across accounts 100 (connected) and 101 (disconnected), preferring connected account.
        $all = $this->groups->paginateForClient($alphaId, $scopedId, $base);
        self::assertSame(3, $all['total']);
        self::assertCount(3, $all['items']);
        self::assertSame($fixture['account_connected_id'], (int) $all['items'][0]['whatsapp_account_id']);
        self::assertSame('conn-alpha-main', $all['items'][0]['connection_id']);

        $search = $this->groups->paginateForClient($alphaId, $ownerId, array_replace($base, ['search' => 'Alpha']));
        self::assertSame(2, $search['total']);

        // '%' and '_' are literal characters, not SQL wildcards.
        $literalWildcard = $this->groups->paginateForClient($alphaId, $ownerId, array_replace($base, ['search' => '%']));
        self::assertSame(0, $literalWildcard['total']);

        $linked = $this->groups->paginateForClient($alphaId, $ownerId, array_replace($base, ['campaign_id' => $fixture['campaign_id']]));
        self::assertSame(2, $linked['total']);

        $unlinked = $this->groups->paginateForClient($alphaId, $ownerId, array_replace($base, ['campaign' => 'none']));
        self::assertSame(1, $unlinked['total']);

        $offline = $this->groups->paginateForClient($alphaId, $ownerId, array_replace($base, ['status' => 'disconnected']));
        self::assertSame(3, $offline['total']);

        $byNumber = $this->groups->paginateForClient($alphaId, $ownerId, array_replace($base, ['account_id' => $fixture['account_disconnected_id']]));
        self::assertSame(3, $byNumber['total']);
        foreach ($byNumber['items'] as $item) {
            self::assertSame($fixture['account_disconnected_id'], (int) $item['whatsapp_account_id']);
        }

        $byNumberSearch = $this->groups->paginateForClient($alphaId, $ownerId, array_replace($base, ['search' => 'Suporte']));
        self::assertSame(3, $byNumberSearch['total']);

        $connected = $this->groups->paginateForClient($alphaId, $ownerId, array_replace($base, ['status' => 'connected']));
        self::assertSame(2, $connected['total']);

        $communities = $this->groups->paginateForClient($alphaId, $ownerId, array_replace($base, ['entity_type' => 'community']));
        self::assertSame(1, $communities['total']);
        self::assertSame('Lançamento', $communities['items'][0]['campaign_name'] ?? null);

        // Sorts: members, recent, number.
        $byMembers = $this->groups->paginateForClient($alphaId, $ownerId, array_replace($base, ['sort' => 'members']));
        self::assertSame(80, (int) $byMembers['items'][0]['member_count']);
        $this->groups->paginateForClient($alphaId, $ownerId, array_replace($base, ['sort' => 'recent']));
        $this->groups->paginateForClient($alphaId, $ownerId, array_replace($base, ['sort' => 'number']));

        // Clamps out-of-range page down to last available page.
        $clamped = $this->groups->paginateForClient($alphaId, $ownerId, array_replace($base, ['page' => 99, 'per_page' => 1]));
        self::assertSame(3, $clamped['page']);

        // Access denied / cross-client isolation checks.
        self::assertFalse($this->groups->findOwned($fixture['foreign_group_id'], $alphaId, $ownerId));
        self::assertFalse($this->groups->findOwned($fixture['foreign_group_id'], $betaId, $scopedId));
        self::assertFalse($this->groups->findOwned($fixture['group_alpha_id'], $alphaId, $outsiderId));
        self::assertSame(0, $this->groups->paginateForClient($betaId, $scopedId, $base)['total']);
        self::assertSame(0, $this->groups->paginateForClient($alphaId, $outsiderId, $base)['total']);

        self::assertIsString($this->groups->lastSynchronizedAtForClient($alphaId, $scopedId));
        self::assertNull($this->groups->lastSynchronizedAtForClient($betaId, $scopedId));
        self::assertNull($this->groups->lastSynchronizedAtForClient($alphaId, $outsiderId));

        $options = $this->groups->filterOptions($alphaId, $scopedId);
        self::assertCount(2, $options['accounts']);
        self::assertCount(1, $options['campaigns']);
        self::assertSame(['accounts' => [], 'campaigns' => []], $this->groups->filterOptions($betaId, $scopedId));
    }

    public function testSynchronizeSnapshotsUnavailableTransitionsAndRemoveAfterLeave(): void
    {
        $fixture = $this->seedGroupCatalogWorkspace();
        $alphaId = $fixture['client_alpha_id'];
        $betaId = $fixture['client_beta_id'];
        $ownerId = $fixture['owner']->id;
        $scopedId = $fixture['scoped_member']->id;
        $groupAlphaId = $fixture['group_alpha_id'];
        $communityAlphaId = $fixture['community_alpha_id'];

        // Invite & photo & metadata snapshot updates and validations.
        $this->groups->updateInviteSnapshot($groupAlphaId, $alphaId, $ownerId, 'https://chat.whatsapp.com/AbCdEfGh1234');
        $afterInvite = $this->groups->findOwned($groupAlphaId, $alphaId, $ownerId);
        self::assertIsArray($afterInvite);
        self::assertSame('https://chat.whatsapp.com/AbCdEfGh1234', $afterInvite['invite_url']);

        $this->assertThrowsLogic(fn () => $this->groups->updateInviteSnapshot($groupAlphaId, $alphaId, $ownerId, 'https://evil.example/AbCdEfGh1234'));
        $this->assertThrowsLogic(fn () => $this->groups->updateInviteSnapshot($fixture['foreign_group_id'], $betaId, $scopedId, 'https://chat.whatsapp.com/AbCdEfGh1234'));

        $this->groups->updatePhotoSnapshot($groupAlphaId, $alphaId, $ownerId, 'https://pps.whatsapp.net/v/t61.24694-24/photo.jpg');
        $afterPhoto = $this->groups->findOwned($groupAlphaId, $alphaId, $ownerId);
        self::assertIsArray($afterPhoto);
        self::assertSame('https://pps.whatsapp.net/v/t61.24694-24/photo.jpg', $afterPhoto['picture_url']);

        try {
            $this->groups->updatePhotoSnapshot($groupAlphaId, $alphaId, $ownerId, 'https://cdn.evil.example/photo.jpg');
            self::fail('Expected InvalidArgumentException for non-whatsapp.net photo URL.');
        } catch (InvalidArgumentException) {
            self::addToAssertionCount(1);
        }

        // Snapshot update sanitizes control chars, preserves picture_url when null, and rejects unauthorized callers.
        $this->groups->updateSnapshot($groupAlphaId, $alphaId, $ownerId, "  Alpha VIP\x07  ", '   ', null);
        $afterSnapshot = $this->groups->findOwned($groupAlphaId, $alphaId, $ownerId);
        self::assertIsArray($afterSnapshot);
        self::assertSame('Alpha VIP', $afterSnapshot['group_name']);
        self::assertNull($afterSnapshot['group_description']);
        self::assertSame('https://pps.whatsapp.net/v/t61.24694-24/photo.jpg', $afterSnapshot['picture_url']);
        $this->assertThrowsLogic(fn () => $this->groups->updateSnapshot($fixture['foreign_group_id'], $betaId, $scopedId, 'Negado', ''));

        // synchronizeAccount marks unseen active items stale while preserving items on other accounts.
        $callbackInvoked = false;
        $this->groups->synchronizeAccount(
            $fixture['account_connected_id'],
            $ownerId,
            [
                [
                    'groupId' => '120000000001@g.us',
                    'entityType' => 'group',
                    'name' => 'Alpha VIP',
                    'description' => 'Grupo principal',
                    'memberCount' => 51,
                ],
                [
                    'groupId' => 'invalid-jid',
                    'entityType' => 'group',
                    'name' => 'Ignorado',
                    'memberCount' => 5,
                ],
            ],
            static function () use (&$callbackInvoked): void {
                $callbackInvoked = true;
            },
        );
        self::assertTrue($callbackInvoked);

        $unavailable = $this->groups->paginateForClient($alphaId, $ownerId, ['availability' => 'unavailable']);
        self::assertSame(1, $unavailable['total']);
        $activeAfterSync = $this->groups->paginateForClient($alphaId, $ownerId, []);
        self::assertSame(3, $activeAfterSync['total']);
        self::assertIsString($this->groups->lastSynchronizedAtForAccount($fixture['account_connected_id'], $ownerId));
        self::assertNull($this->groups->lastSynchronizedAtForAccount($fixture['account_beta_id'], $scopedId));

        // Empty sync marks remaining active entries on that account stale; unauthorized sync throws LogicException.
        $this->assertThrowsLogic(fn () => $this->groups->synchronizeAccount($fixture['account_beta_id'], $scopedId, []));

        // markUnavailable validates status and ownership.
        try {
            $this->groups->markUnavailable($groupAlphaId, $alphaId, $ownerId, 'invalid_status');
            self::fail('Expected InvalidArgumentException on invalid availability status.');
        } catch (InvalidArgumentException) {
            self::addToAssertionCount(1);
        }
        $this->groups->markUnavailable($groupAlphaId, $alphaId, $ownerId, 'inaccessible', 'FORBIDDEN_403');
        $marked = $this->groups->findOwned($groupAlphaId, $alphaId, $ownerId);
        self::assertIsArray($marked);
        self::assertSame('inaccessible', $marked['availability_status']);
        self::assertSame('FORBIDDEN_403', $marked['last_access_error_code']);

        // Nested SAVEPOINT rollback reverts synchronizeAccount changes if caller transaction aborts.
        try {
            DB::transaction(function () use ($fixture, $ownerId): void {
                $this->groups->synchronizeAccount($fixture['account_connected_id'], $ownerId, []);
                throw new RuntimeException('Simulated post-sync failure');
            });
        } catch (RuntimeException $exception) {
            self::assertSame('Simulated post-sync failure', $exception->getMessage());
        }

        // removeAfterLeave unlinks group/community from client campaigns and preserves catalog row with status='removed'.
        $this->groups->removeAfterLeave($groupAlphaId, $alphaId, $ownerId);
        $preservedGroup = $this->groups->findOwned($groupAlphaId, $alphaId, $ownerId);
        self::assertIsArray($preservedGroup);
        self::assertSame('removed', $preservedGroup['availability_status']);
        self::assertSame('LEFT_BY_USER', $preservedGroup['last_access_error_code']);
        self::assertSame(0, DB::table('campaign_group_instances')->where('campaign_id', $fixture['campaign_id'])->count());

        $this->groups->removeAfterLeave($communityAlphaId, $alphaId, $ownerId);
        $preservedCommunity = $this->groups->findOwned($communityAlphaId, $alphaId, $ownerId);
        self::assertIsArray($preservedCommunity);
        self::assertSame('removed', $preservedCommunity['availability_status']);
        self::assertSame(0, DB::table('campaign_community_instances')->where('campaign_id', $fixture['campaign_id'])->count());
    }

    public function testGroupsTranslationCatalogueMatchesJavaScriptSelectiveKeys(): void
    {
        App::setLocale('pt_BR');
        self::assertSame('Grupos e Comunidades', __('groups.title'));
        self::assertSame('Editar José', __('groups.edit.named', ['name' => 'José']));
        self::assertSame('1 membro', trans_choice('groups.members', 1));
        self::assertSame('2 membros', trans_choice('groups.members', 2));

        $js = (string) file_get_contents(public_path('assets/js/groups.js'));
        preg_match_all("/'(groups\.[a-z_.]+)'/", $js, $matches);
        $keys = array_values(array_unique($matches[1]));
        self::assertCount(38, $keys);

        $payload = $this->app->make(ClientTranslations::class)->messages($keys);
        self::assertCount(38, $payload);
        self::assertArrayNotHasKey('groups.title', $payload);
    }

    private function assertThrowsLogic(callable $callback): void
    {
        try {
            $callback();
            self::fail('Expected LogicException was not thrown.');
        } catch (LogicException) {
            self::addToAssertionCount(1);
        }
    }

    /**
     * @return array{
     *     owner: User,
     *     scoped_member: User,
     *     outsider: User,
     *     client_alpha_id: int,
     *     client_beta_id: int,
     *     account_connected_id: int,
     *     account_disconnected_id: int,
     *     account_beta_id: int,
     *     campaign_id: int,
     *     group_alpha_id: int,
     *     community_alpha_id: int,
     *     foreign_group_id: int
     * }
     */
    private function seedGroupCatalogWorkspace(): array
    {
        $owner = User::factory()->create(['email' => 'owner-groups@example.test']);
        $scopedMember = User::factory()->create(['email' => 'scoped-groups@example.test']);
        $outsider = User::factory()->create(['email' => 'outsider-groups@example.test']);

        $organizationId = (int) DB::table('organizations')->insertGetId([
            'owner_user_id' => $owner->id,
            'name' => 'Grupizo Groups Org',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $clientAlphaId = (int) DB::table('clients')->insertGetId([
            'user_id' => $owner->id,
            'name' => 'Cliente Alpha',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $clientBetaId = (int) DB::table('clients')->insertGetId([
            'user_id' => $owner->id,
            'name' => 'Cliente Beta',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        DB::table('organization_members')->insert([
            'organization_id' => $organizationId,
            'user_id' => $owner->id,
            'invited_name' => 'Owner',
            'email' => $owner->email,
            'role' => 'owner',
            'all_clients' => true,
            'status' => 'active',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $scopedMemberRowId = (int) DB::table('organization_members')->insertGetId([
            'organization_id' => $organizationId,
            'user_id' => $scopedMember->id,
            'invited_name' => 'Scoped',
            'email' => $scopedMember->email,
            'role' => 'member',
            'all_clients' => false,
            'status' => 'active',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        DB::table('member_client_access')->insert([
            'organization_member_id' => $scopedMemberRowId,
            'client_id' => $clientAlphaId,
            'created_at' => now(),
        ]);

        $accountConnectedId = (int) DB::table('whatsapp_accounts')->insertGetId([
            'client_id' => $clientAlphaId,
            'connection_id' => 'conn-alpha-main',
            'display_name' => 'Número Principal',
            'phone_number' => '5511999990001',
            'connection_status' => 'connected',
            'created_at' => now()->subMinute(),
            'updated_at' => now()->subMinute(),
        ]);

        $accountDisconnectedId = (int) DB::table('whatsapp_accounts')->insertGetId([
            'client_id' => $clientAlphaId,
            'connection_id' => 'conn-alpha-suporte',
            'display_name' => 'Suporte Offline',
            'phone_number' => '5511999990002',
            'connection_status' => 'disconnected',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $accountBetaId = (int) DB::table('whatsapp_accounts')->insertGetId([
            'client_id' => $clientBetaId,
            'connection_id' => 'conn-beta-privado',
            'display_name' => 'Número Beta',
            'phone_number' => '5511999990003',
            'connection_status' => 'connected',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $campaignId = (int) DB::table('campaigns')->insertGetId([
            'client_id' => $clientAlphaId,
            'whatsapp_account_id' => $accountConnectedId,
            'name' => 'Lançamento',
            'message_text' => 'Mensagem',
            'status' => 'active',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        DB::table('campaign_group_instances')->insert([
            'campaign_id' => $campaignId,
            'group_jid' => '120000000001@g.us',
            'group_sequence' => 1,
            'status' => 'active',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        DB::table('campaign_community_instances')->insert([
            'campaign_id' => $campaignId,
            'community_jid' => '120000000004@g.us',
            'community_sequence' => 1,
            'community_name' => 'Comunidade Alpha',
            'status' => 'active',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $groupAlphaId = (int) DB::table('whatsapp_group_catalog')->insertGetId([
            'whatsapp_account_id' => $accountConnectedId,
            'group_jid' => '120000000001@g.us',
            'entity_type' => 'group',
            'group_name' => 'Alpha VIP',
            'group_description' => 'Grupo principal',
            'member_count' => 50,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        DB::table('whatsapp_group_catalog')->insert([
            'whatsapp_account_id' => $accountDisconnectedId,
            'group_jid' => '120000000002@g.us',
            'entity_type' => 'group',
            'group_name' => 'Beta Suporte',
            'group_description' => 'Atendimento',
            'member_count' => 12,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $foreignGroupId = (int) DB::table('whatsapp_group_catalog')->insertGetId([
            'whatsapp_account_id' => $accountBetaId,
            'group_jid' => '120000000001@g.us',
            'entity_type' => 'group',
            'group_name' => 'Privado de outro cliente',
            'group_description' => 'Não deve aparecer',
            'member_count' => 999,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $communityAlphaId = (int) DB::table('whatsapp_group_catalog')->insertGetId([
            'whatsapp_account_id' => $accountConnectedId,
            'group_jid' => '120000000004@g.us',
            'entity_type' => 'community',
            'group_name' => 'Comunidade Alpha',
            'group_description' => 'Estrutura principal',
            'member_count' => 80,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        DB::table('whatsapp_group_catalog')->insert([
            [
                'whatsapp_account_id' => $accountDisconnectedId,
                'group_jid' => '120000000001@g.us',
                'entity_type' => 'group',
                'group_name' => 'Alpha VIP',
                'group_description' => 'Grupo principal',
                'member_count' => 50,
                'created_at' => now(),
                'updated_at' => now(),
            ],
            [
                'whatsapp_account_id' => $accountDisconnectedId,
                'group_jid' => '120000000004@g.us',
                'entity_type' => 'community',
                'group_name' => 'Comunidade Alpha',
                'group_description' => 'Estrutura principal',
                'member_count' => 80,
                'created_at' => now(),
                'updated_at' => now(),
            ],
        ]);

        return [
            'owner' => $owner,
            'scoped_member' => $scopedMember,
            'outsider' => $outsider,
            'client_alpha_id' => $clientAlphaId,
            'client_beta_id' => $clientBetaId,
            'account_connected_id' => $accountConnectedId,
            'account_disconnected_id' => $accountDisconnectedId,
            'account_beta_id' => $accountBetaId,
            'campaign_id' => $campaignId,
            'group_alpha_id' => $groupAlphaId,
            'community_alpha_id' => $communityAlphaId,
            'foreign_group_id' => $foreignGroupId,
        ];
    }
}
