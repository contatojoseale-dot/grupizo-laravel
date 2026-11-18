<?php

declare(strict_types=1);

namespace Tests\Feature\Groups;

use App\Domain\Clients\ClientContext;
use App\Domain\Groups\GroupRepository;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Tela de Grupos (antes public/groups.php) e convite (antes public/open-whatsapp-invite.php), com o conector simulado.
 */
final class GroupsScreenTest extends TestCase
{
    use RefreshDatabase;

    private const CONNECTOR = 'http://conector.test';

    public function testGuestsAreSentToLogin(): void
    {
        $this->get(route('groups.index'))->assertRedirect(route('login'));
        $this->get(route('groups.invite', ['item' => 1, 'format' => 'json']))->assertRedirect(route('login'));
    }

    public function testListShowsOnlyTheActiveClientsCatalogWithTheOriginalMarkup(): void
    {
        $workspace = $this->workspace();
        $this->catalog($workspace['alphaAccount'], [['groupId' => '120363000000000001@g.us', 'name' => 'Grupo Alpha', 'inviteUrl' => 'https://chat.whatsapp.com/AlphaInvite01']]);
        $this->catalog($workspace['betaAccount'], [['groupId' => '120363000000000002@g.us', 'name' => 'Grupo Beta']]);
        $this->fakeConnector();

        $this->asOwnerOf($workspace, 'alpha')->get(route('groups.index'))
            ->assertOk()
            ->assertSee('class="groups-main"', false)
            ->assertSee('class="groups-grid"', false)
            ->assertSee('id="group-message-dialog"', false)
            ->assertSee('class="group-message-phone"', false)
            ->assertSee('data-group-preview-chat', false)
            ->assertSee('https://chat.whatsapp.com/AlphaInvite01')
            ->assertSee('Grupo Alpha')
            ->assertDontSee('Grupo Beta');
    }

    public function testSynchronizingStoresTheConnectorsGroupsAndCommunities(): void
    {
        $workspace = $this->workspace();
        $this->fakeConnector([
            'entities' => [
                'groups' => [['groupId' => '120363000000000011@g.us', 'name' => 'Grupo Novo', 'memberCount' => 12]],
                'communities' => [['communityId' => '120363000000000012@g.us', 'name' => 'Comunidade Nova', 'memberCount' => 40]],
            ],
        ]);

        $this->asOwnerOf($workspace, 'alpha')
            ->post(route('groups.update'), ['action' => 'synchronize'])
            ->assertRedirect(route('groups.index'))
            ->assertSessionHas('success', __('groups.success.sync'));

        self::assertSame(
            ['community' => 'Comunidade Nova', 'group' => 'Grupo Novo'],
            DB::table('whatsapp_group_catalog')->where('whatsapp_account_id', $workspace['alphaAccount'])->orderBy('entity_type')->pluck('group_name', 'entity_type')->all(),
        );
    }

    public function testSynchronizingWithoutConnectedNumbersIsRefused(): void
    {
        $workspace = $this->workspace();
        DB::table('whatsapp_accounts')->where('id', $workspace['alphaAccount'])->update(['connection_status' => 'disconnected']);
        // Sem resposta em lote, o conector consulta cada número; aqui ele confirma que está desconectado.
        $this->fakeConnector(['status' => 'disconnected']);

        $this->asOwnerOf($workspace, 'alpha')
            ->from(route('groups.index'))
            ->post(route('groups.update'), ['action' => 'synchronize'])
            ->assertSessionHasErrors(['action' => __('groups.errors.sync_connection')]);
    }

    public function testEditingAGroupUpdatesTheSnapshot(): void
    {
        $workspace = $this->workspace();
        $groupId = $this->catalog($workspace['alphaAccount'], [['groupId' => '120363000000000001@g.us', 'name' => 'Antigo']]);
        $this->fakeConnector(['update' => ['groupId' => '120363000000000001@g.us']]);

        $this->asOwnerOf($workspace, 'alpha')
            ->post(route('groups.update'), ['action' => 'edit', 'group_id' => $groupId, 'group_name' => '  Grupo   Renovado ', 'group_description' => 'Nova descrição'])
            ->assertSessionHas('success', __('groups.success.update_group'));

        self::assertSame('Grupo Renovado', DB::table('whatsapp_group_catalog')->where('id', $groupId)->value('group_name'));
        Http::assertSent(static fn (HttpRequest $request): bool => str_ends_with($request->url(), '/groups/120363000000000001%40g.us')
            && $request['groupName'] === 'Grupo Renovado');
    }

    public function testEditingIsBlockedWhileAnMcpEditIsInProgress(): void
    {
        $workspace = $this->workspace();
        $groupId = $this->catalog($workspace['alphaAccount'], [['groupId' => '120363000000000001@g.us', 'name' => 'Grupo']]);
        $this->fakeConnector(['update' => ['groupId' => '120363000000000001@g.us']]);
        // Uma edição de nome pelo MCP em andamento neste grupo (mesma montagem de GroupOperationGuardTest).
        $authorizationId = (int) DB::table('mcp_authorizations')->insertGetId([
            'user_id' => $workspace['owner']->id, 'user_session_version' => 1, 'oauth_client_id' => 'https://mcp.example.test',
            'client_name' => 'MCP Teste', 'scopes_json' => '[]', 'created_at' => now(),
        ]);
        DB::table('mcp_group_metadata_edits')->insert([
            'authorization_id' => $authorizationId, 'user_id' => $workspace['owner']->id, 'client_id' => $workspace['alpha'],
            'catalog_id' => $groupId, 'connection_id' => str_repeat('a', 32), 'entity_jid' => '120363000000000001@g.us',
            'entity_type' => 'group', 'idempotency_key' => 'edicao-mcp-0001', 'params_sha256' => str_repeat('a', 64),
            'expected_name' => 'Grupo', 'expected_description' => '', 'new_name' => 'Nome do MCP', 'new_description' => '',
            'status' => 'dispatching', 'created_at' => now(), 'updated_at' => now(),
        ]);

        $this->asOwnerOf($workspace, 'alpha')
            ->from(route('groups.index'))
            ->post(route('groups.update'), ['action' => 'edit', 'group_id' => $groupId, 'group_name' => 'Outro nome'])
            ->assertSessionHasErrors(['action' => __('groups.errors.metadata_edit_pending')]);
        Http::assertNotSent(static fn (HttpRequest $request): bool => $request->method() === 'POST' && str_contains($request->url(), '/groups/'));
    }

    public function testAnotherClientsGroupCannotBeChanged(): void
    {
        $workspace = $this->workspace();
        $betaGroup = $this->catalog($workspace['betaAccount'], [['groupId' => '120363000000000002@g.us', 'name' => 'Grupo Beta']]);
        $this->fakeConnector();

        $this->asOwnerOf($workspace, 'alpha')
            ->from(route('groups.index'))
            ->post(route('groups.update'), ['action' => 'remove', 'group_id' => $betaGroup])
            ->assertSessionHasErrors(['action' => __('groups.errors.missing')]);
        self::assertTrue(DB::table('whatsapp_group_catalog')->where('id', $betaGroup)->exists());
    }

    public function testDisconnectedNumberIsRefused(): void
    {
        $workspace = $this->workspace();
        $groupId = $this->catalog($workspace['alphaAccount'], [['groupId' => '120363000000000001@g.us', 'name' => 'Grupo']]);
        $this->fakeConnector(['status' => 'disconnected']);

        $this->asOwnerOf($workspace, 'alpha')
            ->from(route('groups.index'))
            ->post(route('groups.update'), ['action' => 'remove', 'group_id' => $groupId])
            ->assertSessionHasErrors(['action' => __('groups.errors.disconnected')]);
    }

    public function testSendingAMessage(): void
    {
        $workspace = $this->workspace();
        $groupId = $this->catalog($workspace['alphaAccount'], [['groupId' => '120363000000000001@g.us', 'name' => 'Grupo']]);
        $this->fakeConnector(['send' => ['status' => 'sent', 'messageId' => 'wamid-1']]);

        $this->asOwnerOf($workspace, 'alpha')
            ->post(route('groups.update'), ['action' => 'send', 'group_id' => $groupId, 'message' => 'Olá grupo', 'operation_id' => 'operacao-0001'])
            ->assertSessionHas('success', __('groups.success.send_group'));
        Http::assertSent(static fn (HttpRequest $request): bool => str_ends_with($request->url(), '/messages')
            && $request['message'] === 'Olá grupo');
    }

    public function testUnconfirmedSendIsReported(): void
    {
        $workspace = $this->workspace();
        $groupId = $this->catalog($workspace['alphaAccount'], [['groupId' => '120363000000000001@g.us', 'name' => 'Grupo']]);
        $this->fakeConnector(['send' => ['status' => 'queued']]);

        $this->asOwnerOf($workspace, 'alpha')
            ->from(route('groups.index'))
            ->post(route('groups.update'), ['action' => 'send', 'group_id' => $groupId, 'message' => 'Olá grupo', 'operation_id' => 'operacao-0001'])
            ->assertSessionHasErrors(['action' => __('groups.errors.send')]);
    }

    public function testInvalidMessageShowsTheOriginalMessage(): void
    {
        $workspace = $this->workspace();
        $groupId = $this->catalog($workspace['alphaAccount'], [['groupId' => '120363000000000001@g.us', 'name' => 'Grupo']]);
        $this->fakeConnector();

        $this->asOwnerOf($workspace, 'alpha')
            ->from(route('groups.index'))
            ->post(route('groups.update'), ['action' => 'send', 'group_id' => $groupId, 'message' => '', 'operation_id' => 'operacao-0001'])
            ->assertSessionHasErrors(['action' => __('groups.validation.message')]);
    }

    public function testLeavingAGroupKeepsItAsRemovedInTheCatalog(): void
    {
        $workspace = $this->workspace();
        $groupId = $this->catalog($workspace['alphaAccount'], [['groupId' => '120363000000000001@g.us', 'name' => 'Grupo']]);
        $this->fakeConnector(['leave' => ['status' => 'left']]);

        $this->asOwnerOf($workspace, 'alpha')
            ->post(route('groups.update'), ['action' => 'remove', 'group_id' => $groupId])
            ->assertSessionHas('success', __('groups.success.leave_group'));

        // Como no original, o item continua no catálogo marcado como removido, com o motivo LEFT_BY_USER.
        $row = DB::table('whatsapp_group_catalog')->where('id', $groupId)->first(['availability_status', 'last_access_error_code']);
        self::assertNotNull($row);
        self::assertSame('removed', $row->availability_status);
        self::assertSame('LEFT_BY_USER', $row->last_access_error_code);
    }

    public function testInviteJsonReturnsAndStoresTheCurrentInvite(): void
    {
        $workspace = $this->workspace();
        $groupId = $this->catalog($workspace['alphaAccount'], [['groupId' => '120363000000000001@g.us', 'name' => 'Grupo']]);
        $this->fakeConnector(['invite' => ['inviteUrl' => 'https://chat.whatsapp.com/NovoConvite01']]);

        $response = $this->asOwnerOf($workspace, 'alpha')->getJson(route('groups.invite', ['item' => $groupId, 'format' => 'json']));

        $response->assertOk()->assertExactJson(['inviteUrl' => 'https://chat.whatsapp.com/NovoConvite01']);
        self::assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
        self::assertSame('https://chat.whatsapp.com/NovoConvite01', DB::table('whatsapp_group_catalog')->where('id', $groupId)->value('invite_url'));
    }

    public function testInviteOfAnotherClientIsRefused(): void
    {
        $workspace = $this->workspace();
        $betaGroup = $this->catalog($workspace['betaAccount'], [['groupId' => '120363000000000002@g.us', 'name' => 'Grupo Beta']]);
        $this->fakeConnector(['invite' => ['inviteUrl' => 'https://chat.whatsapp.com/NovoConvite01']]);

        $this->asOwnerOf($workspace, 'alpha')
            ->getJson(route('groups.invite', ['item' => $betaGroup, 'format' => 'json']))
            ->assertStatus(422)
            ->assertJsonPath('error', __('groups.invite_api.ownership'));
    }

    /**
     * @return array{owner: User, alpha: int, beta: int, alphaAccount: int, betaAccount: int}
     */
    private function workspace(): array
    {
        $owner = User::factory()->create(['email' => 'dono-grupos@example.test']);
        $organizationId = (int) DB::table('organizations')->insertGetId([
            'owner_user_id' => $owner->id, 'name' => 'Empresa Grupos', 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('organization_members')->insert([
            'organization_id' => $organizationId, 'user_id' => $owner->id, 'invited_name' => 'Dono', 'email' => $owner->email,
            'role' => 'owner', 'all_clients' => true, 'status' => 'active', 'created_at' => now(), 'updated_at' => now(),
        ]);
        $alpha = (int) DB::table('clients')->insertGetId(['user_id' => $owner->id, 'name' => 'Cliente Alpha', 'created_at' => now(), 'updated_at' => now()]);
        $beta = (int) DB::table('clients')->insertGetId(['user_id' => $owner->id, 'name' => 'Cliente Beta', 'created_at' => now(), 'updated_at' => now()]);

        return [
            'owner' => $owner,
            'alpha' => $alpha,
            'beta' => $beta,
            'alphaAccount' => $this->account($alpha, 'a'),
            'betaAccount' => $this->account($beta, 'b'),
        ];
    }

    private function account(int $clientId, string $seed): int
    {
        return (int) DB::table('whatsapp_accounts')->insertGetId([
            'client_id' => $clientId, 'connection_id' => str_repeat($seed, 32), 'display_name' => 'Número ' . strtoupper($seed),
            'phone_number' => '55119' . ($seed === 'a' ? '11111111' : '22222222'), 'connection_status' => 'connected',
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    /**
     * Grava itens no catálogo pelo próprio GroupRepository e devolve o id do primeiro.
     *
     * @param list<array<string, mixed>> $entities
     */
    private function catalog(int $accountId, array $entities): int
    {
        $clientId = (int) DB::table('whatsapp_accounts')->where('id', $accountId)->value('client_id');
        $userId = (int) DB::table('clients')->where('id', $clientId)->value('user_id');
        $this->app->make(GroupRepository::class)->synchronizeAccount(
            $accountId,
            $userId,
            array_map(static fn (array $entity): array => $entity + ['entityType' => 'group', 'memberCount' => 3], $entities),
        );

        return (int) DB::table('whatsapp_group_catalog')->where('whatsapp_account_id', $accountId)->orderBy('id')->value('id');
    }

    /**
     * @param array{owner: User, alpha: int, beta: int, alphaAccount: int, betaAccount: int} $workspace
     * @param 'alpha'|'beta' $client
     */
    private function asOwnerOf(array $workspace, string $client): self
    {
        return $this->actingAs($workspace['owner'])->withSession([ClientContext::SESSION_KEY => $workspace[$client]]);
    }

    /**
     * Conector simulado. Chaves: status (de cada número), entities, update, send, leave e invite.
     *
     * @param array<string, mixed> $responses
     */
    private function fakeConnector(array $responses = []): void
    {
        config(['grupizo.whatsapp.connector_url' => self::CONNECTOR, 'grupizo.whatsapp.api_token' => str_repeat('t', 40)]);
        $status = (string) ($responses['status'] ?? 'connected');
        $json = static fn (mixed $body, int $code = 200) => $body === null ? Http::response(['error' => 'indisponível'], 503) : Http::response($body, $code);

        Http::fake(static function (HttpRequest $request) use ($responses, $status, $json) {
            $path = (string) parse_url($request->url(), PHP_URL_PATH);

            return match (true) {
                str_ends_with($path, '/connections/statuses') => $json(null),
                str_ends_with($path, '/entities') => $json($responses['entities'] ?? null),
                str_ends_with($path, '/messages') => $json($responses['send'] ?? null),
                str_ends_with($path, '/leave') => $json($responses['leave'] ?? null),
                str_ends_with($path, '/invite') => $json($responses['invite'] ?? null),
                $request->method() === 'POST' && (str_contains($path, '/groups/') || str_contains($path, '/communities/')) => $json($responses['update'] ?? null),
                preg_match('#^/connections/[a-z0-9]{32}$#', $path) === 1 => $json(['status' => $status]),
                default => $json(null),
            };
        });
    }
}
