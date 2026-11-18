<?php

declare(strict_types=1);

namespace Tests\Feature\Blacklist;

use App\Domain\Blacklist\BlacklistRepository;
use App\Domain\I18n\ClientTranslations;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use LogicException;
use RuntimeException;
use Tests\TestCase;

final class BlacklistRepositoryTest extends TestCase
{
    use RefreshDatabase;

    private BlacklistRepository $blacklist;

    protected function setUp(): void
    {
        parent::setUp();
        $this->blacklist = $this->app->make(BlacklistRepository::class);
    }

    public function testAddNormalizesPhonesPreservesPreferredCanonicalAndValidatesFields(): void
    {
        $fixture = $this->seedBlacklistWorkspace();
        $ownerId = $fixture['owner']->id;
        $activeMemberId = $fixture['active_member']->id;

        $first = $this->blacklist->add($ownerId, '(11) 98888-7777', '  Ana   Silva  ', '  Spam recorrente  ');
        self::assertSame('+55 11 98888-7777', $first['phone']);
        self::assertSame('5511988887777', $first['phone_normalized']);
        self::assertSame('Ana Silva', $first['name']);
        self::assertSame('Spam recorrente', $first['reason']);

        // Re-adding equivalent 12-digit phone via active team member updates same account entry and preserves 13-digit canonical.
        $updated = $this->blacklist->add($activeMemberId, '551188887777', 'Ana Atualizada', '   ');
        self::assertSame($first['id'], $updated['id']);
        self::assertSame('5511988887777', $updated['phone_normalized']);
        self::assertSame('+55 11 98888-7777', $updated['phone']);
        self::assertSame('Ana Atualizada', $updated['name']);
        self::assertNull($updated['reason']);

        // Adding 12-digit first and then 13-digit upgrades phone_normalized to 13-digit canonical on same row.
        $legacy = $this->blacklist->add($ownerId, '552187776666', null, null);
        self::assertSame('552187776666', $legacy['phone_normalized']);
        self::assertNull($legacy['name']);
        self::assertNull($legacy['reason']);

        $upgraded = $this->blacklist->add($ownerId, '5521987776666', 'Carlos', 'Upgrade 9º dígito');
        self::assertSame($legacy['id'], $upgraded['id']);
        self::assertSame('5521987776666', $upgraded['phone_normalized']);
        self::assertSame('+55 21 98777-6666', $upgraded['phone']);

        $this->assertThrowsLogic(fn () => $this->blacklist->add($ownerId, '12345', 'Curto', null));
        $this->assertThrowsLogic(fn () => $this->blacklist->add($ownerId, '5511977776666', str_repeat('A', 121), null));
        $this->assertThrowsLogic(fn () => $this->blacklist->add($ownerId, '5511977776666', 'Nome OK', str_repeat('B', 241)));
        $this->assertThrowsLogic(fn () => $this->blacklist->add($ownerId, '5511977776666', "Controle\x07", null));
        $this->assertThrowsLogic(fn () => $this->blacklist->add($ownerId, '5511977776666', 'Nome OK', "Motivo\x00interno"));
    }

    public function testAccountWideSharingAndCrossTenantAndDisabledMemberIsolation(): void
    {
        $fixture = $this->seedBlacklistWorkspace();
        $ownerId = $fixture['owner']->id;
        $activeMemberId = $fixture['active_member']->id;
        $disabledMemberId = $fixture['disabled_member']->id;
        $outsiderId = $fixture['outsider']->id;

        $entry = $this->blacklist->add($ownerId, '5511999991111', 'Bloqueado Conta A', 'Regra global');
        $otherEntry = $this->blacklist->add($outsiderId, '5511999992222', 'Bloqueado Conta B', 'Outra conta');

        // Active member shares the account owner's global blocklist.
        $foundByMember = $this->blacklist->findForUser($activeMemberId, $entry['id']);
        self::assertIsArray($foundByMember);
        self::assertSame('Bloqueado Conta A', $foundByMember['name']);

        $foundEquivalent = $this->blacklist->findPhoneForUser($activeMemberId, '551199991111');
        self::assertIsArray($foundEquivalent);
        self::assertSame($entry['id'], (int) $foundEquivalent['id']);

        try {
            $this->blacklist->findPhoneForUser($ownerId, 'abc');
            self::fail('Expected InvalidArgumentException for invalid phone lookup.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('Telefone inválido.', $exception->getMessage());
        }

        // Disabled member and outsider cannot read, edit, or delete Owner A's entries.
        self::assertFalse($this->blacklist->findForUser($disabledMemberId, $entry['id']));
        self::assertFalse($this->blacklist->findForUser($outsiderId, $entry['id']));
        self::assertFalse($this->blacklist->findPhoneForUser($disabledMemberId, '5511999991111'));
        self::assertFalse($this->blacklist->findPhoneForUser($outsiderId, '5511999991111'));
        self::assertSame(0, $this->blacklist->paginate($disabledMemberId, '', 1, 20)['total']);
        self::assertSame(1, $this->blacklist->paginate($outsiderId, '', 1, 20)['total']);
        self::assertSame($otherEntry['id'], (int) $this->blacklist->paginate($outsiderId, '', 1, 20)['items'][0]['id']);

        self::assertFalse($this->blacklist->remove($disabledMemberId, $entry['id']));
        self::assertFalse($this->blacklist->remove($outsiderId, $entry['id']));
        self::assertFalse($this->blacklist->removeIfCurrent($outsiderId, $entry['id'], $entry['phone'], 'Bloqueado Conta A', 'Regra global'));
        self::assertFalse($this->blacklist->updateDetailsIfCurrent(
            $outsiderId,
            $entry['id'],
            $entry['phone'],
            'Bloqueado Conta A',
            'Regra global',
            'Invasão',
            'Negado',
        ));
    }

    public function testPaginateSearchBoundsAndConditionalConcurrencyOperations(): void
    {
        $fixture = $this->seedBlacklistWorkspace();
        $ownerId = $fixture['owner']->id;
        $activeMemberId = $fixture['active_member']->id;

        $ana = $this->blacklist->add($ownerId, '5511999991111', 'Ana', 'Fraude comprovada');
        $bia = $this->blacklist->add($ownerId, '5521988882222', 'Bia', 'Outro motivo');

        $all = $this->blacklist->paginate($ownerId, '', 0, 500);
        self::assertSame(2, $all['total']);
        self::assertSame(1, $all['page']);
        self::assertSame(100, $all['per_page']);

        // Text-only search matches name/reason without matching every phone via empty digit pattern.
        $textSearch = $this->blacklist->paginate($ownerId, 'Fraude', 1, 20);
        self::assertSame(1, $textSearch['total']);
        self::assertSame($ana['id'], (int) $textSearch['items'][0]['id']);

        // Digit search matches phone_normalized even with formatting characters.
        $digitSearch = $this->blacklist->paginate($ownerId, '(21) 98888', 1, 20);
        self::assertSame(1, $digitSearch['total']);
        self::assertSame($bia['id'], (int) $digitSearch['items'][0]['id']);

        // Conditional update enforces expected snapshot and validates new metadata.
        self::assertFalse($this->blacklist->updateDetailsIfCurrent(
            $ownerId,
            $bia['id'],
            $bia['phone'],
            'Nome Antigo',
            'Outro motivo',
            'Bia Nova',
            'Motivo novo',
        ));

        $this->assertThrowsLogic(fn () => $this->blacklist->updateDetailsIfCurrent(
            $ownerId,
            $bia['id'],
            $bia['phone'],
            'Bia',
            'Outro motivo',
            str_repeat('X', 121),
            'Motivo novo',
        ));

        self::assertTrue($this->blacklist->updateDetailsIfCurrent(
            $activeMemberId,
            $bia['id'],
            $bia['phone'],
            'Bia',
            'Outro motivo',
            'Bia Editada',
            '',
        ));

        $biaReloaded = $this->blacklist->findForUser($ownerId, $bia['id']);
        self::assertIsArray($biaReloaded);
        self::assertSame('Bia Editada', $biaReloaded['name']);
        self::assertNull($biaReloaded['reason']);
        self::assertSame($bia['phone'], $biaReloaded['phone']);

        // Repeating the same stale snapshot fails concurrency check.
        self::assertFalse($this->blacklist->updateDetailsIfCurrent(
            $ownerId,
            $bia['id'],
            $bia['phone'],
            'Bia',
            'Outro motivo',
            'Outra tentativa',
            'Motivo',
        ));

        // Stale snapshot prevents conditional deletion; fresh snapshot succeeds.
        self::assertFalse($this->blacklist->removeIfCurrent($ownerId, $bia['id'], $bia['phone'], 'Bia', 'Outro motivo'));
        self::assertTrue($this->blacklist->removeIfCurrent($ownerId, $bia['id'], $bia['phone'], 'Bia Editada', ''));
        self::assertFalse($this->blacklist->findForUser($ownerId, $bia['id']));

        // Nested DB::transaction rollback preserves entry when surrounding audit write fails.
        try {
            DB::transaction(function () use ($ownerId, $ana): void {
                self::assertTrue($this->blacklist->remove($ownerId, $ana['id']));
                throw new RuntimeException('Audit write failed');
            });
        } catch (RuntimeException $exception) {
            self::assertSame('Audit write failed', $exception->getMessage());
        }

        self::assertIsArray($this->blacklist->findForUser($ownerId, $ana['id']));
        self::assertTrue($this->blacklist->remove($activeMemberId, $ana['id']));
        self::assertFalse($this->blacklist->remove($ownerId, $ana['id']));
    }

    public function testDecisionForConnectionAndConnectedConnectionIdsEnforceTenantBoundaries(): void
    {
        $fixture = $this->seedBlacklistWorkspace();
        $ownerId = $fixture['owner']->id;

        $this->blacklist->add($ownerId, '5511988887777', 'Pessoa Bloqueada', 'Proteção entre clientes');

        $connectedIds = $this->blacklist->connectedConnectionIds($ownerId);
        self::assertCount(2, $connectedIds);
        self::assertContains($fixture['conn_alpha_connected'], $connectedIds);
        self::assertContains($fixture['conn_beta_short'], $connectedIds);
        self::assertNotContains($fixture['conn_alpha_disconnected'], $connectedIds);
        self::assertNotContains($fixture['conn_outsider_connected'], $connectedIds);

        // Invalid JID, unknown connection, unblocked phone, or another tenant's connection all evaluate to blocked=false.
        self::assertSame(['blocked' => false], $this->blacklist->decisionForConnection($fixture['conn_alpha_connected'], 'abc@s.whatsapp.net'));
        self::assertSame(['blocked' => false], $this->blacklist->decisionForConnection('unknown-connection-id', '5511988887777@s.whatsapp.net'));
        self::assertSame(['blocked' => false], $this->blacklist->decisionForConnection($fixture['conn_alpha_connected'], '5511911112222@s.whatsapp.net'));
        self::assertSame(['blocked' => false], $this->blacklist->decisionForConnection($fixture['conn_outsider_connected'], '5511988887777@s.whatsapp.net'));

        // Equivalent 12-digit participant JID on an account connection triggers enforcement across all connected numbers of that account only.
        $decision = $this->blacklist->decisionForConnection($fixture['conn_alpha_connected'], '551188887777:12@s.whatsapp.net');
        self::assertTrue($decision['blocked']);
        self::assertSame($ownerId, $decision['user_id'] ?? null);
        self::assertSame('551188887777', $decision['phone_normalized'] ?? null);
        self::assertSame($connectedIds, $decision['connection_ids'] ?? null);
    }

    public function testBlacklistTranslationCatalogueAndJavaScriptSelectiveKeys(): void
    {
        App::setLocale('pt_BR');
        self::assertSame('Lista de Bloqueio', __('blacklist.title'));
        self::assertSame('Página 2 de 5', __('blacklist.pagination.page_of', ['page' => 2, 'total' => 5]));
        self::assertSame('1 pessoa protegida', trans_choice('blacklist.protection.count', 1));
        self::assertSame('2 pessoas protegidas', trans_choice('blacklist.protection.count', 2));

        App::setLocale('en_US');
        self::assertSame('1 protected person', trans_choice('blacklist.protection.count', 1));
        self::assertSame('2 protected people', trans_choice('blacklist.protection.count', 2));

        App::setLocale('es_ES');
        self::assertSame('1 persona protegida', trans_choice('blacklist.protection.count', 1));
        self::assertSame('2 personas protegidas', trans_choice('blacklist.protection.count', 2));

        $script = (string) file_get_contents(public_path('assets/js/blacklist.js'));
        preg_match_all("/'((?:blacklist|common)\.[a-z0-9_.]+)'/", $script, $matches);
        $jsKeys = array_values(array_unique($matches[1]));
        self::assertSame(['blacklist.remove.fallback_person'], $jsKeys);

        App::setLocale('pt_BR');
        $payload = $this->app->make(ClientTranslations::class)->messages($jsKeys);
        self::assertSame(['blacklist.remove.fallback_person' => 'Esta pessoa'], $payload);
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
     *     active_member: User,
     *     disabled_member: User,
     *     outsider: User,
     *     conn_alpha_connected: string,
     *     conn_alpha_disconnected: string,
     *     conn_beta_short: string,
     *     conn_outsider_connected: string
     * }
     */
    private function seedBlacklistWorkspace(): array
    {
        $owner = User::factory()->create(['email' => 'owner-blacklist@example.test']);
        $activeMember = User::factory()->create(['email' => 'member-blacklist@example.test']);
        $disabledMember = User::factory()->create(['email' => 'disabled-blacklist@example.test']);
        $outsider = User::factory()->create(['email' => 'outsider-blacklist@example.test']);

        $orgA = (int) DB::table('organizations')->insertGetId([
            'owner_user_id' => $owner->id,
            'name' => 'Grupizo Org A',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $orgB = (int) DB::table('organizations')->insertGetId([
            'owner_user_id' => $outsider->id,
            'name' => 'Grupizo Org B',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        DB::table('organization_members')->insert([
            [
                'organization_id' => $orgA,
                'user_id' => $owner->id,
                'invited_name' => 'Owner A',
                'email' => $owner->email,
                'role' => 'owner',
                'all_clients' => true,
                'status' => 'active',
                'created_at' => now(),
                'updated_at' => now(),
            ],
            [
                'organization_id' => $orgA,
                'user_id' => $activeMember->id,
                'invited_name' => 'Active Member',
                'email' => $activeMember->email,
                'role' => 'member',
                'all_clients' => true,
                'status' => 'active',
                'created_at' => now(),
                'updated_at' => now(),
            ],
            [
                'organization_id' => $orgA,
                'user_id' => $disabledMember->id,
                'invited_name' => 'Disabled Member',
                'email' => $disabledMember->email,
                'role' => 'member',
                'all_clients' => true,
                'status' => 'disabled',
                'created_at' => now(),
                'updated_at' => now(),
            ],
            [
                'organization_id' => $orgB,
                'user_id' => $outsider->id,
                'invited_name' => 'Owner B',
                'email' => $outsider->email,
                'role' => 'owner',
                'all_clients' => true,
                'status' => 'active',
                'created_at' => now(),
                'updated_at' => now(),
            ],
        ]);

        $clientAlpha = (int) DB::table('clients')->insertGetId([
            'user_id' => $owner->id,
            'name' => 'Cliente Alpha',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $clientBeta = (int) DB::table('clients')->insertGetId([
            'user_id' => $owner->id,
            'name' => 'Cliente Beta',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $clientOutsider = (int) DB::table('clients')->insertGetId([
            'user_id' => $outsider->id,
            'name' => 'Cliente Outsider',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $connAlphaConnected = 'conn_alpha_connected_00000000001';
        $connAlphaDisconnected = 'conn_alpha_disconn_0000000000001';
        $connBetaShort = 'conn-beta-short';
        $connOutsiderConnected = 'conn_outsider_conn_0000000000001';

        DB::table('whatsapp_accounts')->insert([
            [
                'client_id' => $clientAlpha,
                'connection_id' => $connAlphaConnected,
                'display_name' => 'Alpha Conectado',
                'phone_number' => '5511900000001',
                'connection_status' => 'connected',
                'created_at' => now()->subMinute(),
                'updated_at' => now()->subMinute(),
            ],
            [
                'client_id' => $clientAlpha,
                'connection_id' => $connAlphaDisconnected,
                'display_name' => 'Alpha Desconectado',
                'phone_number' => '5511900000002',
                'connection_status' => 'disconnected',
                'created_at' => now(),
                'updated_at' => now(),
            ],
            [
                'client_id' => $clientBeta,
                'connection_id' => $connBetaShort,
                'display_name' => 'Beta Curto CHAR(32)',
                'phone_number' => '5511900000003',
                'connection_status' => 'connected',
                'created_at' => now(),
                'updated_at' => now(),
            ],
            [
                'client_id' => $clientOutsider,
                'connection_id' => $connOutsiderConnected,
                'display_name' => 'Outsider Conectado',
                'phone_number' => '5511900000004',
                'connection_status' => 'connected',
                'created_at' => now(),
                'updated_at' => now(),
            ],
        ]);

        return [
            'owner' => $owner,
            'active_member' => $activeMember,
            'disabled_member' => $disabledMember,
            'outsider' => $outsider,
            'conn_alpha_connected' => $connAlphaConnected,
            'conn_alpha_disconnected' => $connAlphaDisconnected,
            'conn_beta_short' => $connBetaShort,
            'conn_outsider_connected' => $connOutsiderConnected,
        ];
    }
}
