<?php

declare(strict_types=1);

namespace Tests\Feature\Accounts;

use App\Domain\Clients\ClientContext;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Central de contas (antes public/accounts.php): clientes e os números de cada um, com o conector simulado.
 */
final class AccountsScreenTest extends TestCase
{
    use RefreshDatabase;

    private const ALPHA = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';
    private const BETA = 'bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb';

    public function testGuestsAreSentToLogin(): void
    {
        $this->get(route('accounts.index'))->assertRedirect(route('login'));
        $this->post(route('accounts.update'), ['action' => 'create_client'])->assertRedirect(route('login'));
    }

    public function testWithAnActiveClientTheNumbersScreenOpens(): void
    {
        $workspace = $this->workspace();

        $this->actingAs($workspace['owner'])->withSession([ClientContext::SESSION_KEY => $workspace['alpha']])
            ->get(route('accounts.index'))
            ->assertRedirect(route('numbers.index'));
    }

    public function testASingleClientIsSelectedAutomatically(): void
    {
        $workspace = $this->workspace();
        DB::table('clients')->where('id', $workspace['beta'])->delete();

        $this->actingAs($workspace['owner'])->get(route('accounts.index'))->assertRedirect(route('numbers.index'));
    }

    public function testListShowsEachClientWithItsNumbers(): void
    {
        $workspace = $this->workspace();
        $this->fakeConnector();
        $stranger = User::factory()->create(['email' => 'outro-contas@example.test']);
        DB::table('clients')->insert(['user_id' => $stranger->id, 'name' => 'Cliente Alheio', 'created_at' => now(), 'updated_at' => now()]);

        $this->actingAs($workspace['owner'])->get(route('accounts.index'))
            ->assertOk()
            ->assertSee('class="accounts-main"', false)
            ->assertSee('class="client-grid"', false)
            ->assertSee(trans_choice('accounts.center.client_count', 2))
            ->assertSee('Cliente Alpha')
            ->assertSee('Cliente Beta')
            ->assertSee('Número Alpha')
            ->assertSee('Número Beta')
            ->assertSee('href="' . route('numbers.index', ['client' => $workspace['alpha']]) . '"', false)
            ->assertSee('data-connection-status-endpoint="' . route('numbers.connection-status') . '"', false)
            ->assertSee('data-delete-client-open', false)
            ->assertDontSee('Cliente Alheio')
            ->assertDontSee('data-status-url', false);
    }

    public function testOnlyDisconnectedNumbersOfferToConnect(): void
    {
        $workspace = $this->workspace();
        $this->fakeConnector(['status' => null]);
        DB::table('whatsapp_accounts')->where('connection_id', self::BETA)->update(['connection_status' => 'disconnected']);

        $response = $this->actingAs($workspace['owner'])->get(route('accounts.index'))->assertOk();
        self::assertSame(1, substr_count((string) $response->getContent(), 'class="connect-whatsapp-button"'));
        $response->assertSee('value="' . self::BETA . '"', false);
    }

    public function testEmptyStateWhenThereAreNoClients(): void
    {
        $workspace = $this->workspace();
        DB::table('clients')->delete();

        $this->actingAs($workspace['owner'])->get(route('accounts.index'))
            ->assertOk()
            ->assertSee('class="clients-empty"', false)
            ->assertSee(__('accounts.center.first_client'))
            ->assertDontSee('class="client-grid"', false);
    }

    public function testCreatingAClientSelectsItAndOpensItsNumbers(): void
    {
        $workspace = $this->workspace();

        $response = $this->actingAs($workspace['owner'])
            ->post(route('accounts.update'), ['action' => 'create_client', 'client_name' => '  Agência Horizonte  '])
            ->assertRedirect(route('numbers.index'))
            ->assertSessionHas('success', __('accounts.center.created'));

        $clientId = (int) DB::table('clients')->where('name', 'Agência Horizonte')->value('id');
        self::assertGreaterThan(0, $clientId);
        $response->assertSessionHas(ClientContext::SESSION_KEY, $clientId);
    }

    public function testCreatingAClientValidatesTheName(): void
    {
        $workspace = $this->workspace();

        $this->actingAs($workspace['owner'])
            ->post(route('accounts.update'), ['action' => 'create_client', 'client_name' => 'A'])
            ->assertRedirect(route('accounts.index'))
            ->assertSessionHasErrors(['action' => __('accounts.center.client_name')]);
        self::assertSame(2, DB::table('clients')->count());
    }

    public function testOnlyTheOwnerCanCreateClients(): void
    {
        $workspace = $this->workspace();
        $member = User::factory()->create(['email' => 'membro-contas@example.test']);
        DB::table('organization_members')->insert([
            'organization_id' => (int) DB::table('organizations')->where('owner_user_id', $workspace['owner']->id)->value('id'),
            'user_id' => $member->id, 'invited_name' => 'Membro', 'email' => $member->email,
            'role' => 'member', 'all_clients' => true, 'status' => 'active', 'created_at' => now(), 'updated_at' => now(),
        ]);

        $this->actingAs($member)
            ->post(route('accounts.update'), ['action' => 'create_client', 'client_name' => 'Cliente Novo'])
            ->assertSessionHasErrors(['action' => __('accounts.center.owner_only')]);
        self::assertFalse(DB::table('clients')->where('name', 'Cliente Novo')->exists());
    }

    public function testDeletingAClientClosesItsSessionsFirst(): void
    {
        $workspace = $this->workspace();
        $this->fakeConnector();

        $this->actingAs($workspace['owner'])
            ->post(route('accounts.update'), ['action' => 'delete_client', 'client_id' => (string) $workspace['beta']])
            ->assertRedirect(route('accounts.index'))
            ->assertSessionHas('success', __('accounts.center.deleted'));

        self::assertFalse(DB::table('clients')->where('id', $workspace['beta'])->exists());
        self::assertFalse(DB::table('whatsapp_accounts')->where('connection_id', self::BETA)->exists());
        Http::assertSent(static fn (HttpRequest $request): bool => $request->method() === 'DELETE' && str_contains($request->url(), self::BETA));
        Http::assertNotSent(static fn (HttpRequest $request): bool => $request->method() === 'DELETE' && str_contains($request->url(), self::ALPHA));
    }

    public function testDeletingAClientKeepsEverythingWhenASessionCannotBeClosed(): void
    {
        $workspace = $this->workspace();
        $this->fakeConnector(['delete' => null]);

        $this->actingAs($workspace['owner'])
            ->post(route('accounts.update'), ['action' => 'delete_client', 'client_id' => (string) $workspace['beta']])
            ->assertSessionHasErrors(['action' => __('accounts.center.delete_sessions')]);
        self::assertTrue(DB::table('clients')->where('id', $workspace['beta'])->exists());
    }

    public function testDeletingAMissingClient(): void
    {
        $workspace = $this->workspace();
        $stranger = User::factory()->create(['email' => 'outro-exclusao@example.test']);
        $foreign = (int) DB::table('clients')->insertGetId(['user_id' => $stranger->id, 'name' => 'Cliente Alheio', 'created_at' => now(), 'updated_at' => now()]);

        foreach (['abc', (string) $foreign] as $clientId) {
            $this->actingAs($workspace['owner'])
                ->post(route('accounts.update'), ['action' => 'delete_client', 'client_id' => $clientId])
                ->assertSessionHasErrors(['action' => __('accounts.errors.client_missing')]);
        }
        self::assertTrue(DB::table('clients')->where('id', $foreign)->exists());
    }

    public function testRegisteringANumberForAClient(): void
    {
        $workspace = $this->workspace();
        $this->fakeConnector();

        $this->actingAs($workspace['owner'])
            ->post(route('accounts.update'), [
                'action' => 'register_number', 'client_id' => (string) $workspace['beta'],
                'display_name' => 'Vendas', 'phone_number' => '+55 (11) 97777-0002',
            ])
            ->assertRedirect(route('accounts.index'))
            ->assertSessionHas('success', __('accounts.success.registered'));
        self::assertTrue(DB::table('whatsapp_accounts')->where(['client_id' => $workspace['beta'], 'phone_number' => '5511977770002'])->exists());
    }

    public function testRegisteringANumberChecksTheClientBeforeTheFields(): void
    {
        $workspace = $this->workspace();
        $this->fakeConnector();

        $this->actingAs($workspace['owner'])
            ->post(route('accounts.update'), ['action' => 'register_number', 'client_id' => '999999', 'display_name' => 'A'])
            ->assertSessionHasErrors(['action' => __('accounts.errors.client_missing')]);
        $this->actingAs($workspace['owner'])
            ->post(route('accounts.update'), ['action' => 'register_number', 'client_id' => (string) $workspace['beta'], 'display_name' => 'A', 'phone_number' => '1'])
            ->assertSessionHasErrors(['action' => __('accounts.validation.name')]);
        $this->actingAs($workspace['owner'])
            ->post(route('accounts.update'), ['action' => 'register_number', 'client_id' => (string) $workspace['beta'], 'display_name' => 'Vendas', 'phone_number' => '1'])
            ->assertSessionHasErrors(['action' => __('accounts.validation.phone')]);
        $this->actingAs($workspace['owner'])
            ->post(route('accounts.update'), ['action' => 'register_number', 'client_id' => (string) $workspace['beta'], 'display_name' => 'Vendas', 'phone_number' => '+55 11 92222-2222'])
            ->assertSessionHasErrors(['action' => __('accounts.errors.duplicate_phone')]);
    }

    public function testConnectingANumberShowsTheQrPanel(): void
    {
        $workspace = $this->workspace();
        $this->fakeConnector(['start' => ['status' => 'awaiting_qr'], 'status' => 'awaiting_qr']);
        DB::table('whatsapp_accounts')->where('connection_id', self::BETA)->update(['connection_status' => 'registered', 'connected_at' => null]);

        $this->actingAs($workspace['owner'])
            ->post(route('accounts.update'), ['action' => 'connect_whatsapp', 'connection_id' => self::BETA])
            ->assertRedirect(route('accounts.index', ['connection' => self::BETA]))
            ->assertSessionHas('success', __('accounts.success.scan_qr'));
        Http::assertSent(static fn (HttpRequest $request): bool => $request->method() === 'POST' && str_ends_with((string) parse_url($request->url(), PHP_URL_PATH), '/connections'));

        $this->actingAs($workspace['owner'])->get(route('accounts.index', ['connection' => self::BETA]))
            ->assertOk()
            ->assertSee('data-status-url="' . e(route('numbers.connection-status', ['connection' => self::BETA])) . '"', false)
            ->assertSee('<strong>Cliente Beta</strong>', false);

        $qrResponse = $this->actingAs($workspace['owner'])
            ->withSession(['success' => __('accounts.success.scan_qr')])
            ->get(route('accounts.index', ['connection' => self::BETA]))
            ->assertOk()
            ->assertSee('class="alert alert-info"', false);
        self::assertStringNotContainsString('data-notification', (string) $qrResponse->getContent());
    }

    public function testConnectRefusesConnectedMissingOrUnstartableNumbers(): void
    {
        $workspace = $this->workspace();
        $this->fakeConnector(['start' => null, 'status' => 'registered']);

        $this->actingAs($workspace['owner'])
            ->post(route('accounts.update'), ['action' => 'connect_whatsapp', 'connection_id' => self::ALPHA])
            ->assertSessionHasErrors(['action' => __('accounts.errors.already_connected')]);
        $this->actingAs($workspace['owner'])
            ->post(route('accounts.update'), ['action' => 'connect_whatsapp', 'connection_id' => str_repeat('c', 32)])
            ->assertSessionHasErrors(['action' => __('accounts.errors.number_missing')]);

        DB::table('whatsapp_accounts')->where('connection_id', self::BETA)->update(['connection_status' => 'registered']);
        $this->actingAs($workspace['owner'])
            ->post(route('accounts.update'), ['action' => 'connect_whatsapp', 'connection_id' => self::BETA])
            ->assertSessionHasErrors(['action' => __('accounts.errors.start_failed')]);
    }

    public function testUnknownActionIsRejected(): void
    {
        $workspace = $this->workspace();

        $this->actingAs($workspace['owner'])
            ->post(route('accounts.update'), ['action' => 'qualquer'])
            ->assertSessionHasErrors(['action' => __('accounts.errors.action')]);
    }

    /**
     * Dono com dois clientes (nenhum ativo), cada um com um número conectado.
     *
     * @return array{owner: User, alpha: int, beta: int}
     */
    private function workspace(): array
    {
        $owner = User::factory()->create(['email' => 'dono-contas@example.test']);
        $organizationId = (int) DB::table('organizations')->insertGetId(['owner_user_id' => $owner->id, 'name' => 'Empresa Contas', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('organization_members')->insert([
            'organization_id' => $organizationId, 'user_id' => $owner->id, 'invited_name' => 'Dono', 'email' => $owner->email,
            'role' => 'owner', 'all_clients' => true, 'status' => 'active', 'created_at' => now(), 'updated_at' => now(),
        ]);
        $alpha = (int) DB::table('clients')->insertGetId(['user_id' => $owner->id, 'name' => 'Cliente Alpha', 'created_at' => now(), 'updated_at' => now()]);
        $beta = (int) DB::table('clients')->insertGetId(['user_id' => $owner->id, 'name' => 'Cliente Beta', 'created_at' => now(), 'updated_at' => now()]);
        foreach ([[$alpha, self::ALPHA, 'Número Alpha', '5511911111111'], [$beta, self::BETA, 'Número Beta', '5511922222222']] as [$clientId, $connectionId, $name, $phone]) {
            DB::table('whatsapp_accounts')->insert([
                'client_id' => $clientId, 'connection_id' => $connectionId, 'display_name' => $name, 'phone_number' => $phone,
                'connection_status' => 'connected', 'connected_at' => now(), 'created_at' => now(), 'updated_at' => now(),
            ]);
        }

        return ['owner' => $owner, 'alpha' => $alpha, 'beta' => $beta];
    }

    /**
     * Conector simulado. Chaves: status (de cada número; null = sem resposta), start e delete.
     *
     * @param array<string, mixed> $responses
     */
    private function fakeConnector(array $responses = []): void
    {
        config(['grupizo.whatsapp.connector_url' => 'http://conector.test', 'grupizo.whatsapp.api_token' => str_repeat('t', 40)]);
        $status = array_key_exists('status', $responses) ? $responses['status'] : 'connected';
        $json = static fn (mixed $body) => $body === null ? Http::response(['error' => 'indisponível'], 503) : Http::response($body, 200);

        Http::fake(static function (HttpRequest $request) use ($responses, $status, $json) {
            $path = (string) parse_url($request->url(), PHP_URL_PATH);

            return match (true) {
                $path === '/connections/statuses' => $json(null),
                $path === '/connections' && $request->method() === 'POST' => $json($responses['start'] ?? null),
                $request->method() === 'DELETE' => $json(array_key_exists('delete', $responses) ? $responses['delete'] : ['deleted' => true]),
                preg_match('#^/connections/[a-f0-9]{32}$#', $path) === 1 => $status === null ? $json(null) : $json(['status' => $status]),
                default => $json(null),
            };
        });
    }
}
