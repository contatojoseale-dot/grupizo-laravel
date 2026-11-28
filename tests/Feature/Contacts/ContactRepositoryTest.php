<?php

declare(strict_types=1);

namespace Tests\Feature\Contacts;

use App\Domain\Contacts\ContactRepository;
use App\Domain\I18n\ClientTranslations;
use App\Models\User;
use DomainException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use LogicException;
use RuntimeException;
use Tests\TestCase;

final class ContactRepositoryTest extends TestCase
{
    use RefreshDatabase;

    private ContactRepository $contacts;

    protected function setUp(): void
    {
        parent::setUp();
        $this->contacts = $this->app->make(ContactRepository::class);
    }

    public function testDisplayPhoneFormatsBrazilianAndInternationalNormalizedNumbers(): void
    {
        self::assertSame('+55 11 99999-1111', ContactRepository::displayPhone('5511999991111'));
        self::assertSame('+55 11 3333-4444', ContactRepository::displayPhone('551133334444'));
        self::assertSame('+14155552671', ContactRepository::displayPhone('14155552671'));
    }

    public function testSynchronizeCampaignDeduplicatesEightAndNineDigitBrazilianPhonesAndPreservesCanonical(): void
    {
        $fixture = $this->seedWorkspaceWithCampaign();
        $campaign = [
            'id' => $fixture['campaign_id'],
            'client_id' => $fixture['client_alpha_id'],
            'user_id' => $fixture['owner']->id,
            'name' => 'Campanha Principal',
        ];
        $community = [
            'id' => $fixture['community_id'],
            'campaign_id' => $fixture['campaign_id'],
            'community_name' => 'Comunidade Alpha',
        ];

        $first = $this->contacts->synchronizeCampaign($campaign, [[
            'community' => $community,
            'members' => [
                ['phone' => '551691234567', 'name' => 'Contato Inicial'],
                ['phone' => 'invalid-phone', 'name' => 'Ignorado'],
            ],
        ]], null);
        self::assertSame(['found' => 2, 'new' => 1, 'updated' => 0, 'skipped' => 1], $first);

        $second = $this->contacts->synchronizeCampaign($campaign, [[
            'community' => $community,
            'members' => [['phone' => '5516991234567', 'name' => 'Contato Atualizado']],
        ]], null);
        self::assertSame(['found' => 1, 'new' => 0, 'updated' => 1, 'skipped' => 0], $second);

        $third = $this->contacts->synchronizeCampaign($campaign, [[
            'community' => $community,
            'members' => [['phone' => '551691234567', 'name' => '551691234567']],
        ]], null);
        self::assertSame(['found' => 1, 'new' => 0, 'updated' => 1, 'skipped' => 0], $third);

        $stored = DB::table('contacts')->where('client_id', $fixture['client_alpha_id'])->get();
        self::assertCount(1, $stored);
        self::assertSame('5516991234567', $stored[0]->phone_normalized);
        self::assertSame('+55 16 99123-4567', $stored[0]->phone);
        self::assertSame('Contato Atualizado', $stored[0]->name);
        self::assertSame((int) $stored[0]->id, $this->contacts->equivalentContactId($fixture['client_alpha_id'], '551691234567'));
        self::assertNull($this->contacts->equivalentContactId($fixture['client_alpha_id'], 'bad'));
    }

    public function testManualCampaignSyncPreservesAutomaticCaptureSettingAndSupportsFirstSeenCallback(): void
    {
        $fixture = $this->seedWorkspaceWithCampaign();
        $tagId = $this->contacts->createTag($fixture['client_alpha_id'], $fixture['owner']->id, 'Sincronizados');
        $campaign = [
            'id' => $fixture['campaign_id'],
            'client_id' => $fixture['client_alpha_id'],
            'user_id' => $fixture['owner']->id,
            'name' => 'Campanha Principal',
        ];
        $sources = [
            [
                'community' => ['id' => 999999, 'campaign_id' => 999999, 'community_name' => 'Outra'],
                'members' => [['phone' => '5511999990000', 'name' => 'Ignorado']],
            ],
            [
                'community' => [
                    'id' => $fixture['community_id'],
                    'campaign_id' => $fixture['campaign_id'],
                    'community_name' => 'Comunidade Alpha',
                ],
                'members' => [
                    ['phone' => '5516999996637', 'name' => 'Teste Interno'],
                    ['phone' => '5516999996637', 'name' => 'Teste Interno'],
                ],
            ],
        ];

        $globalSeen = [];
        foreach ([false, true] as $enabled) {
            $this->contacts->saveCampaignConfiguration(
                $fixture['campaign_id'],
                $fixture['owner']->id,
                $enabled,
                'all',
                $tagId,
                [],
            );
            $this->contacts->synchronizeCampaign(
                $campaign,
                $sources,
                $tagId,
                static function (string $key) use (&$globalSeen): bool {
                    if (isset($globalSeen[$key])) {
                        return false;
                    }
                    $globalSeen[$key] = true;

                    return true;
                },
            );
            $summary = $this->contacts->summaryForCampaign($fixture['campaign_id'], $fixture['owner']->id);
            self::assertSame($enabled, $summary['automatic_capture']);
            self::assertSame(1, $summary['count']);
            self::assertSame($tagId, $summary['automatic_tag_id']);
            self::assertNotNull($summary['last_sync_at']);
        }
    }

    public function testCampaignCaptureConfigurationEnforcesOwnershipModeTagsCommunitiesAndAutomaticCapture(): void
    {
        $fixture = $this->seedWorkspaceWithCampaign();
        $vipTag = $this->contacts->createTag($fixture['client_alpha_id'], $fixture['owner']->id, 'VIP');
        $otherClientTag = $this->contacts->createTag($fixture['client_beta_id'], $fixture['owner']->id, 'Beta Tag');

        $initial = $this->contacts->captureConfiguration($fixture['campaign_id'], $fixture['owner']->id);
        self::assertFalse($initial['automatic_capture']);
        self::assertSame('all', $initial['monitor_mode']);
        self::assertSame([], $initial['monitored_community_ids']);

        $this->contacts->saveCampaignConfiguration(
            $fixture['campaign_id'],
            $fixture['owner']->id,
            true,
            'selected',
            $vipTag,
            [$fixture['community_id']],
        );

        $updated = $this->contacts->captureConfiguration($fixture['campaign_id'], $fixture['owner']->id);
        self::assertTrue($updated['automatic_capture']);
        self::assertSame('selected', $updated['monitor_mode']);
        self::assertSame($vipTag, $updated['automatic_tag_id']);
        self::assertSame([$fixture['community_id']], $updated['monitored_community_ids']);
        self::assertNotSame($initial['revision'], $updated['revision']);

        // Unmonitored community in 'selected' mode is ignored; monitored community is captured.
        $secondCommunityId = (int) DB::table('campaign_community_instances')->insertGetId([
            'campaign_id' => $fixture['campaign_id'],
            'community_jid' => '120000000002@g.us',
            'community_sequence' => 2,
            'community_name' => 'Comunidade Secundária',
            'status' => 'active',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->contacts->captureAutomaticMember($fixture['connection_id'], '120000000002@g.us', '5511988881111@s.whatsapp.net');
        self::assertNull($this->contacts->equivalentContactId($fixture['client_alpha_id'], '5511988881111'));

        $this->contacts->captureAutomaticMember($fixture['connection_id'], '120000000001@g.us', '5511988882222@g.us');
        self::assertNull($this->contacts->equivalentContactId($fixture['client_alpha_id'], '5511988882222'));

        $this->contacts->captureAutomaticMember($fixture['connection_id'], 'unknown', '5511988882222@s.whatsapp.net');
        self::assertNull($this->contacts->equivalentContactId($fixture['client_alpha_id'], '5511988882222'));

        $this->contacts->captureAutomaticMember($fixture['connection_id'], '120000000001@g.us', '5511988882222@s.whatsapp.net');
        $capturedId = $this->contacts->equivalentContactId($fixture['client_alpha_id'], '5511988882222');
        self::assertNotNull($capturedId);

        self::assertSame(
            1,
            $this->contacts->updateNameFromConnector($fixture['connection_id'], '551188882222@s.whatsapp.net', '  Maria Capturada  ')
        );
        self::assertSame(0, $this->contacts->updateNameFromConnector($fixture['connection_id'], '5511988882222@g.us', 'Ignorado'));
        self::assertSame(0, $this->contacts->updateNameFromConnector($fixture['connection_id'], '5511988882222@s.whatsapp.net', '5511988882222'));

        $details = $this->contacts->detailsForClient($capturedId, $fixture['client_alpha_id'], $fixture['owner']->id);
        self::assertIsArray($details);
        self::assertSame('Maria Capturada', $details['name']);
        self::assertCount(1, $details['tags']);

        $engagementId = $this->contacts->ensureEngagementContact(
            $fixture['client_alpha_id'],
            $fixture['owner']->id,
            $fixture['campaign_id'],
            $secondCommunityId,
            '5511977776666',
            'Participante Engajado',
        );
        self::assertGreaterThan(0, $engagementId);

        $this->assertThrowsLogic(fn () => $this->contacts->ensureEngagementContact(
            $fixture['client_alpha_id'],
            $fixture['outsider']->id,
            $fixture['campaign_id'],
            $secondCommunityId,
            '5511977776666',
            'Negado',
        ));
        $this->assertThrowsLogic(fn () => $this->contacts->saveCampaignConfiguration(
            $fixture['campaign_id'],
            $fixture['outsider']->id,
            true,
            'all',
            null,
            [],
        ));
        $this->assertThrowsLogic(fn () => $this->contacts->saveCampaignConfiguration(
            $fixture['campaign_id'],
            $fixture['owner']->id,
            true,
            'all',
            $otherClientTag,
            [],
        ));
        $this->assertThrowsLogic(fn () => $this->contacts->saveCampaignConfiguration(
            $fixture['campaign_id'],
            $fixture['owner']->id,
            true,
            'selected',
            null,
            [],
        ));
        $this->assertThrowsLogic(fn () => $this->contacts->saveCampaignConfiguration(
            $fixture['campaign_id'],
            $fixture['owner']->id,
            true,
            'selected',
            null,
            [999999],
        ));
        $this->assertThrowsLogic(fn () => $this->contacts->synchronizeCampaign(
            ['id' => $fixture['campaign_id'], 'client_id' => $fixture['client_alpha_id'], 'user_id' => $fixture['owner']->id, 'name' => 'X'],
            [],
            $otherClientTag,
        ));
    }

    public function testImportTagsBulkOperationsPaginationFiltersUpdatesDeletionAndTenantIsolation(): void
    {
        $fixture = $this->seedWorkspaceWithCampaign();
        $alphaId = $fixture['client_alpha_id'];
        $betaId = $fixture['client_beta_id'];
        $ownerId = $fixture['owner']->id;
        $scopedId = $fixture['scoped_member']->id;
        $outsiderId = $fixture['outsider']->id;

        $vipTag = $this->contacts->createTag($alphaId, $scopedId, '  Clientes VIP  ');
        self::assertSame($vipTag, $this->contacts->createTag($alphaId, $ownerId, 'Clientes VIP'));
        $leadTag = $this->contacts->createTag($alphaId, $ownerId, 'Leads');
        $betaTag = $this->contacts->createTag($betaId, $ownerId, 'Beta');

        $this->assertThrowsLogic(fn () => $this->contacts->createTag($alphaId, $ownerId, "Ruim\x07"));
        $this->assertThrowsLogic(fn () => $this->contacts->createTag($betaId, $scopedId, 'Sem Acesso'));
        $this->assertThrowsLogic(fn () => $this->contacts->createTag($alphaId, $outsiderId, 'Invasor'));

        $imported = $this->contacts->importForClient($alphaId, $scopedId, [
            ['name' => 'Ana % Especial', 'phone' => '5511999991111'],
            ['name' => 'Ana Duplicada Sem 9', 'phone' => '551199991111'],
            ['name' => 'Bruno Costa', 'phone' => '5521988882222'],
            ['name' => 'Telefone Inválido', 'phone' => '123'],
        ], $vipTag);
        self::assertSame(['found' => 4, 'new' => 2, 'updated' => 0, 'skipped' => 1], $imported);

        $betaImported = $this->contacts->importForClient($betaId, $ownerId, [
            ['name' => 'Contato Beta', 'phone' => '5531977773333'],
        ], $betaTag);
        self::assertSame(['found' => 1, 'new' => 1, 'updated' => 0, 'skipped' => 0], $betaImported);

        $this->assertThrowsLogic(fn () => $this->contacts->importForClient($betaId, $scopedId, [
            ['name' => 'Bloqueado', 'phone' => '5511999990000'],
        ], null));
        $this->assertThrowsLogic(fn () => $this->contacts->importForClient($alphaId, $ownerId, [
            ['name' => 'Tag Cruzada', 'phone' => '5511999990000'],
        ], $betaTag));

        $anaId = $this->contacts->equivalentContactId($alphaId, '5511999991111');
        $brunoId = $this->contacts->equivalentContactId($alphaId, '5521988882222');
        $betaContactId = $this->contacts->equivalentContactId($betaId, '5531977773333');
        self::assertNotNull($anaId);
        self::assertNotNull($brunoId);
        self::assertNotNull($betaContactId);

        // Link Ana to campaign & community so filterOptions and campaign/community filters are exercised.
        $this->contacts->ensureEngagementContact(
            $alphaId,
            $ownerId,
            $fixture['campaign_id'],
            $fixture['community_id'],
            '5511999991111',
            null,
        );

        self::assertSame(2, $this->contacts->bulkTag($alphaId, $ownerId, [$anaId, $brunoId, $betaContactId], $leadTag, false));
        self::assertSame(1, $this->contacts->bulkTag($alphaId, $ownerId, [$brunoId], $vipTag, true));
        $this->assertThrowsLogic(fn () => $this->contacts->bulkTag($alphaId, $ownerId, [$anaId], $betaTag, false));

        self::assertSame([], $this->contacts->tagsForContactPage($alphaId, $ownerId, []));
        $pageTags = $this->contacts->tagsForContactPage($alphaId, $scopedId, [$anaId, $brunoId, $betaContactId]);
        self::assertCount(2, $pageTags[$anaId]);
        self::assertArrayNotHasKey($betaContactId, $pageTags);

        try {
            $this->contacts->tagsForContactPage($alphaId, $ownerId, [0]);
            self::fail('Expected InvalidArgumentException for invalid contact ID.');
        } catch (InvalidArgumentException) {
            self::addToAssertionCount(1);
        }

        $page = $this->contacts->paginateForClient($alphaId, $scopedId, [
            'campaign_id' => $fixture['campaign_id'],
            'community_id' => $fixture['community_id'],
            'tag_id' => $vipTag,
            'date' => '7',
            'page' => 1,
            'per_page' => 25,
        ]);
        self::assertSame(1, $page['total']);
        self::assertSame('Clientes VIP||Leads', $page['items'][0]['tag_names']);

        $nameSearch = $this->contacts->paginateForClient($alphaId, $scopedId, ['search' => 'Bruno']);
        self::assertSame(1, $nameSearch['total']);
        self::assertSame($brunoId, (int) $nameSearch['items'][0]['id']);

        $digitSearch = $this->contacts->paginateForClient($alphaId, $scopedId, ['search' => '(21) 98888']);
        self::assertSame(1, $digitSearch['total']);
        self::assertSame($brunoId, (int) $digitSearch['items'][0]['id']);

        $wildcardSearch = $this->contacts->paginateForClient($alphaId, $scopedId, ['search' => '%']);
        self::assertSame(0, $wildcardSearch['total']);

        // Denied access returns 0 rows and false details without leaking another client's data.
        self::assertSame(0, $this->contacts->paginateForClient($betaId, $scopedId, [])['total']);
        self::assertSame(0, $this->contacts->paginateForClient($alphaId, $outsiderId, [])['total']);
        self::assertFalse($this->contacts->detailsForClient($betaContactId, $betaId, $scopedId));
        self::assertFalse($this->contacts->detailsForClient($anaId, $alphaId, $outsiderId));

        $options = $this->contacts->filterOptions($alphaId, $scopedId);
        self::assertCount(1, $options['campaigns']);
        self::assertCount(1, $options['communities']);
        self::assertCount(2, $options['tags']);

        // Panel & conditional MCP name updates.
        self::assertFalse($this->contacts->updateNameForClient($betaContactId, $betaId, $scopedId, 'Negado'));
        $this->assertThrowsLogic(fn () => $this->contacts->updateNameForClient($anaId, $alphaId, $ownerId, '   '));
        self::assertTrue($this->contacts->updateNameForClient($anaId, $alphaId, $ownerId, 'Ana Maria'));

        self::assertFalse($this->contacts->updateNameForClientIfCurrent($anaId, $alphaId, $ownerId, 'Ana Maria', 'Ana Maria'));
        self::assertTrue($this->contacts->updateNameForClientIfCurrent($anaId, $alphaId, $ownerId, 'Ana Maria', 'Ana Clara'));

        try {
            $this->contacts->updateNameForClientIfCurrent($anaId, $alphaId, $ownerId, 'Ana Maria', 'Conflito');
            self::fail('Expected DomainException on stale expectedName.');
        } catch (DomainException) {
            self::addToAssertionCount(1);
        }

        try {
            $this->contacts->updateNameForClientIfCurrent($betaContactId, $betaId, $scopedId, 'Contato Beta', 'Invasão');
            self::fail('Expected DomainException on unauthorized client.');
        } catch (DomainException) {
            self::addToAssertionCount(1);
        }

        try {
            $this->contacts->updateNameForClientIfCurrent($anaId, $alphaId, $ownerId, 'Ana Clara', '5511999991111');
            self::fail('Expected InvalidArgumentException when name equals phone digits.');
        } catch (InvalidArgumentException) {
            self::addToAssertionCount(1);
        }

        // Recipient phones & conditional/bulk deletion.
        self::assertSame([], $this->contacts->recipientPhones($betaId, $scopedId, [$betaContactId]));
        $recipients = $this->contacts->recipientPhones($alphaId, $scopedId, [$anaId, $brunoId, $betaContactId]);
        self::assertSame(['5511999991111', '5521988882222'], $recipients);

        self::assertFalse($this->contacts->deleteForClientIfCurrent($anaId, $alphaId, $ownerId, 'Nome Antigo', '+55 11 99999-1111'));
        self::assertTrue($this->contacts->deleteForClientIfCurrent($anaId, $alphaId, $ownerId, 'Ana Clara', '+55 11 99999-1111'));

        self::assertSame(0, $this->contacts->deleteBulk($betaId, $scopedId, [$betaContactId]));
        self::assertSame(1, $this->contacts->deleteBulk($alphaId, $ownerId, [$brunoId, $betaContactId]));
        self::assertSame(1, DB::table('contacts')->where('id', $betaContactId)->count());
    }

    public function testTransactionRollbackInCallerRevertsNestedContactOperations(): void
    {
        $fixture = $this->seedWorkspaceWithCampaign();
        $alphaId = $fixture['client_alpha_id'];
        $ownerId = $fixture['owner']->id;

        try {
            DB::transaction(function () use ($alphaId, $ownerId): void {
                $this->contacts->importForClient($alphaId, $ownerId, [
                    ['name' => 'Revertido', 'phone' => '5511966665555'],
                ], null);
                throw new RuntimeException('Simulated audit failure');
            });
        } catch (RuntimeException $exception) {
            self::assertSame('Simulated audit failure', $exception->getMessage());
        }

        self::assertNull($this->contacts->equivalentContactId($alphaId, '5511966665555'));
    }

    public function testContactsTranslationCatalogueMatchesJavaScriptSelectiveKeys(): void
    {
        self::assertSame('Contatos', __('contacts.title'));
        self::assertSame('Página 2 de 5', __('contacts.pagination.page_of', ['page' => 2, 'total' => 5]));
        self::assertSame('contato único', trans_choice('contacts.header.unique', 1));
        self::assertSame('contatos únicos', trans_choice('contacts.header.unique', 2));

        $script = (string) file_get_contents(public_path('assets/js/contacts.js'));
        preg_match_all("/'((?:contacts|common)\.[a-z0-9_.]+)'/", $script, $matches);
        $jsKeys = array_values(array_unique($matches[1]));
        self::assertCount(22, $jsKeys);
        self::assertContains('contacts.bulk.apply_tag', $jsKeys);
        self::assertContains('contacts.errors.select_tag', $jsKeys);

        $payload = $this->app->make(ClientTranslations::class)->messages($jsKeys);
        self::assertCount(22, $payload);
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
     *     organization_id: int,
     *     client_alpha_id: int,
     *     client_beta_id: int,
     *     connection_id: string,
     *     campaign_id: int,
     *     community_id: int
     * }
     */
    private function seedWorkspaceWithCampaign(): array
    {
        $owner = User::factory()->create(['email' => 'owner-contacts@example.test']);
        $scopedMember = User::factory()->create(['email' => 'scoped-contacts@example.test']);
        $outsider = User::factory()->create(['email' => 'outsider-contacts@example.test']);

        $organizationId = (int) DB::table('organizations')->insertGetId([
            'owner_user_id' => $owner->id,
            'name' => 'Grupizo Contacts Org',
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

        $connectionId = str_repeat('a', 32);
        $whatsappAccountId = (int) DB::table('whatsapp_accounts')->insertGetId([
            'client_id' => $clientAlphaId,
            'connection_id' => $connectionId,
            'display_name' => 'Principal',
            'phone_number' => '5511999990001',
            'connection_status' => 'connected',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $campaignId = (int) DB::table('campaigns')->insertGetId([
            'client_id' => $clientAlphaId,
            'whatsapp_account_id' => $whatsappAccountId,
            'name' => 'Campanha Principal',
            'message_text' => 'Bem-vindo',
            'status' => 'active',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $communityId = (int) DB::table('campaign_community_instances')->insertGetId([
            'campaign_id' => $campaignId,
            'community_jid' => '120000000001@g.us',
            'community_sequence' => 1,
            'community_name' => 'Comunidade Alpha',
            'status' => 'active',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return [
            'owner' => $owner,
            'scoped_member' => $scopedMember,
            'outsider' => $outsider,
            'organization_id' => $organizationId,
            'client_alpha_id' => $clientAlphaId,
            'client_beta_id' => $clientBetaId,
            'connection_id' => $connectionId,
            'campaign_id' => $campaignId,
            'community_id' => $communityId,
        ];
    }
}
