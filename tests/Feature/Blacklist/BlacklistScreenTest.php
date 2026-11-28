<?php

declare(strict_types=1);

namespace Tests\Feature\Blacklist;

use App\Domain\Blacklist\BlacklistEnforcementQueue;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Tela de Lista de Bloqueio (antes public/blacklist.php): acesso, ações e o aviso certo para cada situação do conector.
 */
final class BlacklistScreenTest extends TestCase
{
    use RefreshDatabase;

    public function testOwnerCanOpenIt(): void
    {
        $workspace = $this->workspace();

        $this->actingAs($workspace['owner'])->get(route('blacklist.index'))->assertOk()->assertSee('class="blacklist-main"', false);
    }

    public function testMemberWithAccessToAllClientsCanOpenIt(): void
    {
        $workspace = $this->workspace();

        $this->actingAs($workspace['allClientsMember'])->get(route('blacklist.index'))->assertOk();
    }

    public function testMemberLimitedToSomeClientsIsForbidden(): void
    {
        $workspace = $this->workspace();

        $this->actingAs($workspace['scopedMember'])->get(route('blacklist.index'))->assertForbidden();
        $this->post(route('blacklist.update'), ['action' => 'add', 'phone' => '11999990009'])->assertForbidden();
        self::assertSame(0, DB::table('user_blacklist')->count());
    }

    public function testAddingWithoutConnectedNumbers(): void
    {
        $workspace = $this->workspace();

        $this->actingAs($workspace['owner'])
            ->post(route('blacklist.update'), ['action' => 'add', 'phone' => '(11) 99999-0001', 'name' => 'Pessoa', 'reason' => 'Spam'])
            ->assertRedirect(route('blacklist.index'))
            ->assertSessionHas('success', __('blacklist.success.added_no_connection'));

        $this->get(route('blacklist.index'))->assertOk()->assertSee('Pessoa')->assertSee('Spam');
    }

    public function testAddingWhenTheConnectorDoesNotConfirm(): void
    {
        $workspace = $this->workspace();
        $this->connectNumber($workspace['alpha']);
        config(['grupizo.whatsapp.connector_url' => 'http://conector.test', 'grupizo.whatsapp.api_token' => str_repeat('t', 40)]);
        Http::fake(['*' => Http::response(['error' => 'indisponível'], 503)]);

        $this->actingAs($workspace['owner'])
            ->post(route('blacklist.update'), ['action' => 'add', 'phone' => '11999990001'])
            ->assertSessionHas('success', __('blacklist.success.added_rule_active'));
        self::assertSame(1, DB::table('user_blacklist')->count(), 'A regra fica gravada mesmo sem confirmação do conector.');
    }

    public function testTheConnectorReceivesTheEnforcementRequest(): void
    {
        $workspace = $this->workspace();
        $connectionId = $this->connectNumber($workspace['alpha']);
        config(['grupizo.whatsapp.connector_url' => 'http://conector.test', 'grupizo.whatsapp.api_token' => str_repeat('t', 40)]);
        Http::fake([
            'conector.test/blacklist/enforcements' => Http::response(['id' => 'operacao-1', 'status' => 'queued'], 202),
            '*' => Http::response(['error' => 'indisponível'], 503),
        ]);

        $this->actingAs($workspace['owner'])
            ->post(route('blacklist.update'), ['action' => 'add', 'phone' => '11999990001'])
            ->assertSessionHas('success', __('blacklist.success.added_queued'));

        Http::assertSent(static fn (HttpRequest $request): bool => str_ends_with($request->url(), '/blacklist/enforcements')
            && $request['connectionIds'] === [$connectionId]
            && $request['participantJid'] === '5511999990001@s.whatsapp.net');
    }

    public function testAddingQueuesEnforcementOnEveryConnectedNumber(): void
    {
        $workspace = $this->workspace();
        $connectionId = $this->connectNumber($workspace['alpha']);
        $queue = new class () implements BlacklistEnforcementQueue {
            /** @var list<array{list<string>, string}> */
            public array $calls = [];

            /** @return array{id: string} */
            public function queue(array $connectionIds, string $participantJid): array
            {
                $this->calls[] = [$connectionIds, $participantJid];

                return ['id' => 'fila-1'];
            }
        };
        $this->app->instance(BlacklistEnforcementQueue::class, $queue);

        $this->actingAs($workspace['owner'])
            ->post(route('blacklist.update'), ['action' => 'add', 'phone' => '11999990001'])
            ->assertSessionHas('success', __('blacklist.success.added_queued'));

        self::assertSame([[[$connectionId], '5511999990001@s.whatsapp.net']], $queue->calls);
    }

    public function testInvalidPhoneShowsTheDomainMessage(): void
    {
        $workspace = $this->workspace();

        $this->actingAs($workspace['owner'])
            ->from(route('blacklist.index'))
            ->post(route('blacklist.update'), ['action' => 'add', 'phone' => '123'])
            ->assertRedirect(route('blacklist.index'))
            ->assertSessionHasErrors('action');
        self::assertSame(0, DB::table('user_blacklist')->count());
    }

    #[DataProvider('invalidPhoneMessageByLocale')]
    public function testDomainMessagesFollowTheUsersLanguage(string $locale, string $expected): void
    {
        $workspace = $this->workspace();
        $workspace['owner']->forceFill(['locale' => $locale])->save();

        $this->actingAs($workspace['owner'])
            ->from(route('blacklist.index'))
            ->post(route('blacklist.update'), ['action' => 'add', 'phone' => '123'])
            ->assertSessionHasErrors(['action' => $expected]);
        self::assertSame(0, DB::table('user_blacklist')->count());
    }

    /** @return array<string, array{0: string, 1: string}> */
    public static function invalidPhoneMessageByLocale(): array
    {
        return [
            'pt-BR' => ['pt-BR', 'Informe um telefone válido com DDD e código do país.'],
            'en-US' => ['en-US', 'Enter a valid phone number with area code and country code.'],
            'es-ES' => ['es-ES', 'Introduce un número de teléfono válido con prefijo y código de país.'],
        ];
    }

    public function testRemovingAnEntryAndUnknownEntries(): void
    {
        $workspace = $this->workspace();
        $this->actingAs($workspace['owner'])->post(route('blacklist.update'), ['action' => 'add', 'phone' => '11999990001']);
        $entryId = (int) DB::table('user_blacklist')->value('id');

        $this->post(route('blacklist.update'), ['action' => 'remove', 'entry_id' => $entryId])
            ->assertSessionHas('success', __('blacklist.success.removed'));
        self::assertSame(0, DB::table('user_blacklist')->count());

        $this->from(route('blacklist.index'))
            ->post(route('blacklist.update'), ['action' => 'remove', 'entry_id' => $entryId])
            ->assertSessionHasErrors(['action' => __('blacklist.errors.not_found')]);
        $this->from(route('blacklist.index'))
            ->post(route('blacklist.update'), ['action' => 'erase'])
            ->assertSessionHasErrors(['action' => __('blacklist.errors.unknown_action')]);
    }

    public function testSearchFiltersTheList(): void
    {
        $workspace = $this->workspace();
        $this->actingAs($workspace['owner']);
        $this->post(route('blacklist.update'), ['action' => 'add', 'phone' => '11999990001', 'name' => 'Ana Bloqueada']);
        $this->post(route('blacklist.update'), ['action' => 'add', 'phone' => '11999990002', 'name' => 'Bruno Bloqueado']);

        $this->get(route('blacklist.index', ['q' => 'Bruno']))
            ->assertOk()
            ->assertSee('Bruno Bloqueado')
            ->assertDontSee('Ana Bloqueada');
    }

    public function testRemovingAnotherOwnersEntryIsRefused(): void
    {
        $workspace = $this->workspace();
        $other = User::factory()->create(['email' => 'outro.dono.blacklist@example.test']);
        DB::table('user_blacklist')->insert([
            'user_id' => $other->id,
            'name' => 'Externo Sintetico',
            'phone' => '11999990009',
            'phone_normalized' => '11999990009',
            'reason' => 'teste',
        ]);
        $entryId = (int) DB::table('user_blacklist')->where('user_id', $other->id)->value('id');

        $this->actingAs($workspace['owner'])
            ->from(route('blacklist.index'))
            ->post(route('blacklist.update'), ['action' => 'remove', 'entry_id' => $entryId])
            ->assertSessionHasErrors(['action' => __('blacklist.errors.not_found')]);

        self::assertTrue(DB::table('user_blacklist')->where('id', $entryId)->exists());
    }

    /**
     * @return array{owner: User, allClientsMember: User, scopedMember: User, alpha: int}
     */
    private function workspace(): array
    {
        $owner = User::factory()->create(['email' => 'dono-bloqueio@example.test']);
        $allClientsMember = User::factory()->create(['email' => 'todos-bloqueio@example.test']);
        $scopedMember = User::factory()->create(['email' => 'restrito-bloqueio@example.test']);
        $organizationId = (int) DB::table('organizations')->insertGetId([
            'owner_user_id' => $owner->id, 'name' => 'Empresa Bloqueio', 'created_at' => now(), 'updated_at' => now(),
        ]);
        $alpha = (int) DB::table('clients')->insertGetId(['user_id' => $owner->id, 'name' => 'Cliente Alpha', 'created_at' => now(), 'updated_at' => now()]);
        $members = [
            [$owner, 'owner', true],
            [$allClientsMember, 'member', true],
            [$scopedMember, 'member', false],
        ];
        foreach ($members as [$user, $role, $allClients]) {
            $rowId = (int) DB::table('organization_members')->insertGetId([
                'organization_id' => $organizationId, 'user_id' => $user->id, 'invited_name' => $user->email, 'email' => $user->email,
                'role' => $role, 'all_clients' => $allClients, 'status' => 'active', 'created_at' => now(), 'updated_at' => now(),
            ]);
            if (!$allClients) {
                DB::table('member_client_access')->insert(['organization_member_id' => $rowId, 'client_id' => $alpha, 'created_at' => now()]);
            }
        }

        return ['owner' => $owner, 'allClientsMember' => $allClientsMember, 'scopedMember' => $scopedMember, 'alpha' => $alpha];
    }

    private function connectNumber(int $clientId): string
    {
        $connectionId = str_repeat('c', 32);
        DB::table('whatsapp_accounts')->insert([
            'client_id' => $clientId, 'connection_id' => $connectionId, 'display_name' => 'Número', 'phone_number' => '5511988880000',
            'connection_status' => 'connected', 'created_at' => now(), 'updated_at' => now(),
        ]);

        return $connectionId;
    }
}
