<?php

declare(strict_types=1);

namespace Tests\Feature\Numbers;

use App\Domain\Clients\ClientContext;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Tela de Números (antes public/numbers.php), status de conexão e foto de perfil, com o conector simulado.
 */
final class NumbersScreenTest extends TestCase
{
    use RefreshDatabase;

    private const ALPHA = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';
    private const BETA = 'bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb';

    public function testGuestsAreSentToLogin(): void
    {
        $this->get(route('numbers.index'))->assertRedirect(route('login'));
        $this->get(route('numbers.connection-status', ['connection' => self::ALPHA]))->assertRedirect(route('login'));
    }

    public function testWithoutAnActiveClientTheAccountsCenterOpens(): void
    {
        $workspace = $this->workspace();

        $this->actingAs($workspace['owner'])->get(route('numbers.index'))->assertRedirect(route('accounts.index'));
        $this->actingAs($workspace['owner'])->post(route('numbers.update'), ['action' => 'register_number'])
            ->assertRedirect(route('accounts.index'));
    }

    public function testClientParameterSelectsAnAccessibleClient(): void
    {
        $workspace = $this->workspace();
        $this->fakeConnector();

        $this->actingAs($workspace['owner'])->get(route('numbers.index', ['client' => $workspace['beta']]))
            ->assertOk()
            ->assertSee('Número Beta')
            ->assertSessionHas(ClientContext::SESSION_KEY, $workspace['beta']);
    }

    public function testClientParameterIgnoresAnInaccessibleClient(): void
    {
        $workspace = $this->workspace();
        $stranger = User::factory()->create(['email' => 'outro-numeros@example.test']);
        $foreign = (int) DB::table('clients')->insertGetId(['user_id' => $stranger->id, 'name' => 'Cliente Alheio', 'created_at' => now(), 'updated_at' => now()]);

        $this->actingAs($workspace['owner'])->get(route('numbers.index', ['client' => $foreign]))
            ->assertRedirect(route('accounts.index'))
            ->assertSessionMissing(ClientContext::SESSION_KEY);
    }

    public function testListShowsTheActiveClientsNumbersAndTheQrPanel(): void
    {
        $workspace = $this->workspace();
        $this->fakeConnector();

        $this->asOwnerOf($workspace, 'alpha')->get(route('numbers.index', ['connection' => self::ALPHA]))
            ->assertOk()
            ->assertSee('class="numbers-main"', false)
            ->assertSee('class="number-grid"', false)
            ->assertSee('data-connection-status', false)
            ->assertSee('data-connection-status-endpoint="' . route('numbers.connection-status') . '"', false)
            ->assertSee('Número Alpha')
            ->assertDontSee('Número Beta');
    }

    public function testQrPanelIgnoresAnotherClientsNumber(): void
    {
        $workspace = $this->workspace();
        $this->fakeConnector();

        $this->asOwnerOf($workspace, 'alpha')->get(route('numbers.index', ['connection' => self::BETA]))
            ->assertOk()
            ->assertDontSee('data-status-url', false);
    }

    public function testRegisteringANumber(): void
    {
        $workspace = $this->workspace();
        $this->fakeConnector();

        $this->asOwnerOf($workspace, 'alpha')
            ->post(route('numbers.update'), ['action' => 'register_number', 'display_name' => 'Vendas', 'phone_number' => '+55 (11) 97777-0001'])
            ->assertRedirect(route('numbers.index'))
            ->assertSessionHas('success', __('accounts.success.registered'));
        self::assertTrue(DB::table('whatsapp_accounts')->where(['client_id' => $workspace['alpha'], 'phone_number' => '5511977770001'])->exists());
    }

    public function testRegisterValidationsAndDuplicates(): void
    {
        $workspace = $this->workspace();
        $this->fakeConnector();
        $this->asOwnerOf($workspace, 'alpha')->from(route('numbers.index'));

        $this->post(route('numbers.update'), ['action' => 'register_number', 'display_name' => 'V', 'phone_number' => '5511977770001'])
            ->assertSessionHasErrors(['action' => __('accounts.validation.name')]);
        $this->post(route('numbers.update'), ['action' => 'register_number', 'display_name' => 'Vendas', 'phone_number' => '123'])
            ->assertSessionHasErrors(['action' => __('accounts.validation.phone')]);
        $this->post(route('numbers.update'), ['action' => 'register_number', 'display_name' => 'Outro', 'phone_number' => '5511911111111'])
            ->assertSessionHasErrors(['action' => __('accounts.errors.duplicate_phone')]);
    }

    public function testRenamingAndOwnership(): void
    {
        $workspace = $this->workspace();
        $this->fakeConnector();
        $this->asOwnerOf($workspace, 'alpha')->from(route('numbers.index'));

        $this->post(route('numbers.update'), ['action' => 'rename_number', 'connection_id' => self::ALPHA, 'display_name' => 'Atendimento'])
            ->assertSessionHas('success', __('accounts.success.renamed'));
        self::assertSame('Atendimento', DB::table('whatsapp_accounts')->where('connection_id', self::ALPHA)->value('display_name'));

        $this->post(route('numbers.update'), ['action' => 'rename_number', 'connection_id' => self::BETA, 'display_name' => 'Invasor'])
            ->assertSessionHasErrors(['action' => __('accounts.errors.number_missing')]);
        $this->post(route('numbers.update'), ['action' => 'rename_number', 'connection_id' => self::ALPHA, 'display_name' => 'A'])
            ->assertSessionHasErrors(['action' => __('accounts.validation.identifier')]);
        self::assertSame('Número Beta', DB::table('whatsapp_accounts')->where('connection_id', self::BETA)->value('display_name'));
    }

    public function testChangingThePhoneRestartsTheConnectionAndOpensTheQr(): void
    {
        $workspace = $this->workspace();
        $this->fakeConnector(['start' => ['connectionId' => self::ALPHA, 'status' => 'awaiting_qr']]);

        $this->asOwnerOf($workspace, 'alpha')
            ->post(route('numbers.update'), ['action' => 'edit_number', 'connection_id' => self::ALPHA, 'display_name' => 'Número Alpha', 'phone_number' => '5511933333333'])
            ->assertRedirect(route('numbers.index', ['connection' => self::ALPHA]))
            ->assertSessionHas('success', __('accounts.success.phone_updated'));

        self::assertSame('5511933333333', DB::table('whatsapp_accounts')->where('connection_id', self::ALPHA)->value('phone_number'));
        Http::assertSent(static fn (HttpRequest $request): bool => $request->method() === 'DELETE' && str_ends_with($request->url(), '/connections/' . self::ALPHA));
    }

    public function testConnectingAsksTheConnectorToReassignTheWorker(): void
    {
        $workspace = $this->workspace();
        DB::table('whatsapp_accounts')->where('connection_id', self::ALPHA)->update(['connection_status' => 'disconnected']);
        $this->fakeConnector(['start' => ['connectionId' => self::ALPHA, 'status' => 'awaiting_qr'], 'status' => 'disconnected']);

        $this->asOwnerOf($workspace, 'alpha')
            ->post(route('numbers.update'), ['action' => 'connect_whatsapp', 'connection_id' => self::ALPHA])
            ->assertRedirect(route('numbers.index', ['connection' => self::ALPHA]))
            ->assertSessionHas('success', __('accounts.success.scan_qr'));
        Http::assertSent(static fn (HttpRequest $request): bool => str_ends_with($request->url(), '/connections')
            && $request['connectionId'] === self::ALPHA && $request['reassignWorker'] === true);
    }

    public function testConnectingAnAlreadyConnectedNumberIsRefused(): void
    {
        $workspace = $this->workspace();
        $this->fakeConnector();

        $this->asOwnerOf($workspace, 'alpha')
            ->from(route('numbers.index'))
            ->post(route('numbers.update'), ['action' => 'connect_whatsapp', 'connection_id' => self::ALPHA])
            ->assertSessionHasErrors(['action' => __('accounts.errors.already_connected')]);
    }

    public function testConfigureRequiresAChangeAndProfileNeedsAConnection(): void
    {
        $workspace = $this->workspace();
        $this->fakeConnector(['status' => 'awaiting_qr']);
        $this->asOwnerOf($workspace, 'alpha')->from(route('numbers.index'));
        $same = ['action' => 'configure_whatsapp', 'connection_id' => self::ALPHA, 'display_name' => 'Número Alpha', 'phone_number' => '5511911111111'];

        $this->post(route('numbers.update'), $same)->assertSessionHasErrors(['action' => __('accounts.validation.change_required')]);
        $this->post(route('numbers.update'), [...$same, 'phone_number' => '5511944444444', 'whatsapp_name' => 'Loja'])
            ->assertSessionHasErrors(['action' => __('accounts.validation.phone_before_profile')]);
        $this->post(route('numbers.update'), [...$same, 'whatsapp_name' => 'Loja'])
            ->assertSessionHasErrors(['action' => __('accounts.errors.profile_not_ready')]);
    }

    public function testConfiguringTheWhatsAppProfileName(): void
    {
        $workspace = $this->workspace();
        $this->fakeConnector(['profile' => ['profileName' => 'Loja']]);

        $this->asOwnerOf($workspace, 'alpha')
            ->post(route('numbers.update'), ['action' => 'configure_whatsapp', 'connection_id' => self::ALPHA, 'display_name' => 'Número Alpha', 'phone_number' => '5511911111111', 'whatsapp_name' => 'Loja'])
            ->assertSessionHas('success', __('accounts.success.profile_updated'));
        Http::assertSent(static fn (HttpRequest $request): bool => str_ends_with($request->url(), '/profile') && $request['name'] === 'Loja');
    }

    public function testBulkConfigurationRules(): void
    {
        $workspace = $this->workspace();
        $this->fakeConnector(['profile' => ['profileName' => 'Loja']]);
        $this->asOwnerOf($workspace, 'alpha')->from(route('numbers.index'));

        $this->post(route('numbers.update'), ['action' => 'bulk_configure_whatsapp', 'connection_ids' => [self::ALPHA], 'whatsapp_name' => 'Loja'])
            ->assertSessionHasErrors(['action' => __('accounts.validation.bulk_confirm')]);
        $this->post(route('numbers.update'), ['action' => 'bulk_configure_whatsapp', 'bulk_confirmed' => '1', 'connection_ids' => ['x'], 'whatsapp_name' => 'Loja'])
            ->assertSessionHasErrors(['action' => __('accounts.validation.bulk_selection')]);
        $this->post(route('numbers.update'), ['action' => 'bulk_configure_whatsapp', 'bulk_confirmed' => '1', 'connection_ids' => [self::ALPHA, self::BETA], 'whatsapp_name' => 'Loja'])
            ->assertSessionHasErrors(['action' => __('accounts.errors.bulk_ownership')]);
        $this->post(route('numbers.update'), ['action' => 'bulk_configure_whatsapp', 'bulk_confirmed' => '1', 'connection_ids' => [self::ALPHA], 'whatsapp_name' => 'Loja'])
            ->assertSessionHas('success', trans_choice('accounts.bulk.updated', 1));
    }

    public function testDisconnectingAndDeleting(): void
    {
        $workspace = $this->workspace();
        $this->fakeConnector(['delete' => ['deleted' => true]]);
        $this->asOwnerOf($workspace, 'alpha');

        $this->post(route('numbers.update'), ['action' => 'disconnect_whatsapp', 'connection_id' => self::ALPHA])
            ->assertSessionHas('success', __('accounts.success.disconnected'));
        self::assertSame('disconnected', DB::table('whatsapp_accounts')->where('connection_id', self::ALPHA)->value('connection_status'));

        $this->post(route('numbers.update'), ['action' => 'delete_number', 'connection_id' => self::ALPHA])
            ->assertSessionHas('success', __('accounts.success.deleted'));
        self::assertFalse(DB::table('whatsapp_accounts')->where('connection_id', self::ALPHA)->exists());
    }

    public function testDisconnectWhenTheConnectorFails(): void
    {
        $workspace = $this->workspace();
        $this->fakeConnector(['delete' => null]);

        $this->asOwnerOf($workspace, 'alpha')
            ->from(route('numbers.index'))
            ->post(route('numbers.update'), ['action' => 'disconnect_whatsapp', 'connection_id' => self::ALPHA])
            ->assertSessionHasErrors(['action' => __('accounts.errors.disconnect')]);
        self::assertSame('connected', DB::table('whatsapp_accounts')->where('connection_id', self::ALPHA)->value('connection_status'));
    }

    public function testConnectionStatusForOwnNumberOnly(): void
    {
        $workspace = $this->workspace();
        $this->fakeConnector(['status' => 'awaiting_qr', 'qr' => 'data:image/png;base64,AAAA', 'profileName' => 'Loja Alpha']);

        $own = $this->asOwnerOf($workspace, 'alpha')->getJson(route('numbers.connection-status', ['connection' => self::ALPHA]));
        $own->assertOk()
            ->assertJsonPath('connectionId', self::ALPHA)
            ->assertJsonPath('status', 'awaiting_qr')
            ->assertJsonPath('qrDataUrl', 'data:image/png;base64,AAAA')
            ->assertJsonPath('profileName', 'Loja Alpha');
        self::assertStringContainsString('no-store', (string) $own->headers->get('Cache-Control'));

        $this->getJson(route('numbers.connection-status', ['connection' => 'invalido']))->assertNotFound();
        $this->getJson(route('numbers.connection-status', ['connection' => self::BETA . 'x']))->assertNotFound();
    }

    public function testConnectionStatusWhenTheConnectorIsDown(): void
    {
        $workspace = $this->workspace();
        $this->fakeConnector(['status' => null, 'start' => null]);

        $this->asOwnerOf($workspace, 'alpha')
            ->getJson(route('numbers.connection-status', ['connection' => self::ALPHA]))
            ->assertStatus(503)
            ->assertExactJson(['status' => 'unavailable']);
    }

    public function testProfileImageWithoutCacheIsNotFound(): void
    {
        $workspace = $this->workspace();

        $this->asOwnerOf($workspace, 'alpha')->get(route('whatsapp.profile-image', ['connection' => self::ALPHA]))->assertNotFound();
        $this->get(route('whatsapp.profile-image', ['connection' => 'invalido']))->assertNotFound();
    }

    /**
     * @return array{owner: User, alpha: int, beta: int}
     */
    private function workspace(): array
    {
        $owner = User::factory()->create(['email' => 'dono-numeros@example.test']);
        $organizationId = (int) DB::table('organizations')->insertGetId(['owner_user_id' => $owner->id, 'name' => 'Empresa Números', 'created_at' => now(), 'updated_at' => now()]);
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
     * @param array{owner: User, alpha: int, beta: int} $workspace
     * @param 'alpha'|'beta' $client
     */
    private function asOwnerOf(array $workspace, string $client): self
    {
        return $this->actingAs($workspace['owner'])->withSession([ClientContext::SESSION_KEY => $workspace[$client]]);
    }

    /**
     * Conector simulado. Chaves: status (de cada número; null = sem resposta), qr, profileName, start, delete e profile.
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
                str_ends_with($path, '/profile') => $json($responses['profile'] ?? null),
                str_ends_with($path, '/refresh') => $json($responses['refresh'] ?? null),
                $request->method() === 'DELETE' => $json(array_key_exists('delete', $responses) ? $responses['delete'] : ['deleted' => true]),
                preg_match('#^/connections/[a-f0-9]{32}$#', $path) === 1 => $status === null ? $json(null) : $json([
                    'status' => $status,
                    'qrDataUrl' => $responses['qr'] ?? null,
                    'profileName' => $responses['profileName'] ?? null,
                ]),
                default => $json(null),
            };
        });
    }
}
