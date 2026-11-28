<?php

declare(strict_types=1);

namespace Tests\Feature\Contacts;

use App\Domain\Clients\ClientContext;
use App\Domain\Contacts\ContactRepository;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Tela de Contatos (antes public/contacts.php): listagem, filtros, ações e isolamento entre clientes.
 */
final class ContactsScreenTest extends TestCase
{
    use RefreshDatabase;

    public function testGuestsAreSentToLogin(): void
    {
        $this->get(route('contacts.index'))->assertRedirect(route('login'));
        $this->get(route('contacts.details', ['contact' => 1]))->assertRedirect(route('login'));
    }

    public function testWithoutAnActiveClientTheDashboardIsShown(): void
    {
        $workspace = $this->workspace();

        // O dono tem dois clientes e nenhum selecionado: o original volta para o dashboard.
        $this->actingAs($workspace['owner'])->get(route('contacts.index'))->assertRedirect(route('dashboard'));
    }

    public function testListShowsOnlyTheActiveClientsContactsWithTheOriginalMarkup(): void
    {
        $workspace = $this->workspace();
        $this->importContacts($workspace, 'alpha', [['name' => 'Ana Alpha', 'phone' => '11999990001']]);
        $this->importContacts($workspace, 'beta', [['name' => 'Bruno Beta', 'phone' => '11999990002']]);

        $response = $this->actingAs($workspace['owner'])
            ->withSession([ClientContext::SESSION_KEY => $workspace['alpha']])
            ->get(route('contacts.index'));

        $response->assertOk()
            ->assertSee('class="contacts-main"', false)
            ->assertSee('class="contacts-table"', false)
            ->assertSee('data-contacts-bulk-form', false)
            ->assertSee('id="contact-import-dialog"', false)
            ->assertSee('data-contact-details-url="' . route('contacts.details') . '"', false)
            ->assertSee('Ana Alpha')
            ->assertSee('Cliente Alpha')
            ->assertDontSee('Bruno Beta');
    }

    public function testScopedMemberSeesTheirOnlyClientAutomatically(): void
    {
        $workspace = $this->workspace();
        $this->importContacts($workspace, 'alpha', [['name' => 'Ana Alpha', 'phone' => '11999990001']]);

        // Com um único cliente acessível, o cliente ativo é escolhido sozinho (ClientContext::current).
        $this->actingAs($workspace['member'])->get(route('contacts.index'))->assertOk()->assertSee('Ana Alpha');
    }

    public function testSearchingByNameDoesNotReturnEveryContact(): void
    {
        $workspace = $this->workspace();
        $this->importContacts($workspace, 'alpha', [
            ['name' => 'Ana Alpha', 'phone' => '11999990001'],
            ['name' => 'Carla Alpha', 'phone' => '11999990003'],
        ]);

        $this->asOwnerOf($workspace, 'alpha')
            ->get(route('contacts.index', ['q' => 'Carla']))
            ->assertOk()
            ->assertSee('Carla Alpha')
            ->assertDontSee('Ana Alpha');
    }

    public function testRenamingAContact(): void
    {
        $workspace = $this->workspace();
        $this->importContacts($workspace, 'alpha', [['name' => 'Ana', 'phone' => '11999990001']]);
        $contactId = $this->contactId($workspace, 'alpha');

        $this->asOwnerOf($workspace, 'alpha')
            ->post(route('contacts.update'), ['action' => 'update_contact_name', 'contact_id' => $contactId, 'contact_name' => 'Ana Souza'])
            ->assertRedirect(route('contacts.index'))
            ->assertSessionHas('success', __('contacts.success.name_updated'));

        self::assertSame('Ana Souza', DB::table('contacts')->where('id', $contactId)->value('name'));
    }

    public function testAnotherClientsContactCannotBeRenamed(): void
    {
        $workspace = $this->workspace();
        $this->importContacts($workspace, 'beta', [['name' => 'Bruno', 'phone' => '11999990002']]);
        $betaContact = $this->contactId($workspace, 'beta');

        $this->asOwnerOf($workspace, 'alpha')
            ->from(route('contacts.index'))
            ->post(route('contacts.update'), ['action' => 'update_contact_name', 'contact_id' => $betaContact, 'contact_name' => 'Invasor'])
            ->assertRedirect(route('contacts.index'))
            ->assertSessionHasErrors(['action' => __('contacts.errors.not_found')]);

        self::assertSame('Bruno', DB::table('contacts')->where('id', $betaContact)->value('name'));
    }

    public function testImportingACsvWithANewTag(): void
    {
        $workspace = $this->workspace();
        $csv = UploadedFile::fake()->createWithContent('contatos.csv', "nome,telefone\nAna,11999990001\nBruno,11999990002\n");

        $this->asOwnerOf($workspace, 'alpha')
            ->post(route('contacts.update'), ['action' => 'import_contacts', 'contacts_csv' => $csv, 'new_tag_name' => 'Live'])
            ->assertRedirect(route('contacts.index'))
            ->assertSessionHas('success');

        self::assertSame(2, DB::table('contacts')->where('client_id', $workspace['alpha'])->count());
        $tagId = DB::table('contact_tags')->where('client_id', $workspace['alpha'])->where('name', 'Live')->value('id');
        self::assertNotNull($tagId);
        self::assertSame(2, DB::table('contact_tag_assignments')->where('tag_id', $tagId)->count());
    }

    public function testImportWithoutAFileShowsTheOriginalMessage(): void
    {
        $workspace = $this->workspace();

        $this->asOwnerOf($workspace, 'alpha')
            ->from(route('contacts.index'))
            ->post(route('contacts.update'), ['action' => 'import_contacts'])
            ->assertSessionHasErrors(['action' => __('contacts.errors.csv_required')]);
    }

    public function testAddingAndRemovingATagInBulk(): void
    {
        $workspace = $this->workspace();
        $this->importContacts($workspace, 'alpha', [['name' => 'Ana', 'phone' => '11999990001']]);
        $contactId = $this->contactId($workspace, 'alpha');

        $this->asOwnerOf($workspace, 'alpha')
            ->post(route('contacts.update'), ['action' => 'bulk_add_tag', 'contact_ids' => [$contactId], 'new_tag_name' => 'VIP'])
            ->assertSessionHas('success', __('contacts.success.tag_added'));
        $tagId = (int) DB::table('contact_tags')->where('name', 'VIP')->value('id');
        self::assertTrue(DB::table('contact_tag_assignments')->where(['contact_id' => $contactId, 'tag_id' => $tagId])->exists());

        $this->post(route('contacts.update'), ['action' => 'bulk_remove_tag', 'contact_ids' => [$contactId], 'tag_id' => $tagId])
            ->assertSessionHas('success', __('contacts.success.tag_removed'));
        self::assertFalse(DB::table('contact_tag_assignments')->where(['contact_id' => $contactId, 'tag_id' => $tagId])->exists());
    }

    public function testBulkTagWithoutATagIsRefused(): void
    {
        $workspace = $this->workspace();
        $this->importContacts($workspace, 'alpha', [['name' => 'Ana', 'phone' => '11999990001']]);

        $this->asOwnerOf($workspace, 'alpha')
            ->from(route('contacts.index'))
            ->post(route('contacts.update'), ['action' => 'bulk_add_tag', 'contact_ids' => [$this->contactId($workspace, 'alpha')], 'tag_id' => '', 'new_tag_name' => '   '])
            ->assertSessionHasErrors(['action' => __('contacts.errors.select_tag')]);

        $this->asOwnerOf($workspace, 'alpha')
            ->from(route('contacts.index'))
            ->post(route('contacts.update'), ['action' => 'bulk_remove_tag', 'contact_ids' => [$this->contactId($workspace, 'alpha')], 'tag_id' => '', 'new_tag_name' => 'Nova'])
            ->assertSessionHasErrors(['action' => __('contacts.errors.select_tag')]);
    }

    public function testBulkAddTagAllowsEmptyExistingTagWhenCreatingNewTag(): void
    {
        $workspace = $this->workspace();
        $this->importContacts($workspace, 'alpha', [['name' => 'Ana', 'phone' => '11999990001']]);
        $contactId = $this->contactId($workspace, 'alpha');

        $this->asOwnerOf($workspace, 'alpha')
            ->post(route('contacts.update'), [
                'action' => 'bulk_add_tag',
                'contact_ids' => [$contactId],
                'tag_id' => '',
                'new_tag_name' => 'Clientes Novos',
            ])
            ->assertRedirect(route('contacts.index'))
            ->assertSessionHas('success', __('contacts.success.tag_added'));

        $tagId = (int) DB::table('contact_tags')
            ->where('client_id', $workspace['alpha'])
            ->where('name', 'Clientes Novos')
            ->value('id');
        self::assertGreaterThan(0, $tagId);
        self::assertTrue(DB::table('contact_tag_assignments')->where(['contact_id' => $contactId, 'tag_id' => $tagId])->exists());
    }

    #[DataProvider('tagModalLabelsByLocale')]
    public function testTagDialogAllowsNewTagCreationAndExposesRemoveActionLabel(
        string $locale,
        string $expectedApplyLabel,
        string $expectedRemoveLabel,
        string $expectedRemovingBusyLabel,
    ): void {
        $workspace = $this->workspace();
        $workspace['owner']->forceFill(['locale' => $locale])->save();

        $response = $this->asOwnerOf($workspace, 'alpha')->get(route('contacts.index'))->assertOk();
        $html = $response->getContent();
        self::assertIsString($html);

        self::assertStringContainsString('<select name="tag_id" data-contact-tag-select>', $html);
        self::assertStringNotContainsString('<select name="tag_id" required', $html);
        self::assertStringContainsString('data-contact-tag-new', $html);
        self::assertStringContainsString('data-contact-tag-submit', $html);
        self::assertStringContainsString('data-remove-busy-label="' . $expectedRemovingBusyLabel . '"', $html);
        self::assertStringContainsString($expectedApplyLabel, $html);
        self::assertStringContainsString($expectedRemoveLabel, $html);
        self::assertStringContainsString('"contacts.bulk.apply_tag":', $html);
        self::assertStringContainsString('"contacts.bulk.remove_tag":', $html);
        self::assertStringContainsString('"contacts.errors.select_tag":', $html);
    }

    /** @return array<string, array{0: string, 1: string, 2: string, 3: string}> */
    public static function tagModalLabelsByLocale(): array
    {
        return [
            'pt-BR' => ['pt-BR', 'Aplicar tag', 'Remover tag', 'Removendo…'],
            'en-US' => ['en-US', 'Apply tag', 'Remove tag', 'Removing…'],
            'es-ES' => ['es-ES', 'Aplicar etiqueta', 'Quitar etiqueta', 'Quitando…'],
        ];
    }

    public function testBulkDeleteNeverReachesAnotherClient(): void
    {
        $workspace = $this->workspace();
        $this->importContacts($workspace, 'alpha', [['name' => 'Ana', 'phone' => '11999990001']]);
        $this->importContacts($workspace, 'beta', [['name' => 'Bruno', 'phone' => '11999990002']]);
        $alphaContact = $this->contactId($workspace, 'alpha');
        $betaContact = $this->contactId($workspace, 'beta');

        $this->asOwnerOf($workspace, 'alpha')
            ->post(route('contacts.update'), ['action' => 'bulk_delete', 'contact_ids' => [$alphaContact, $betaContact]])
            ->assertSessionHas('success', trans_choice('contacts.success.deleted', 1));

        self::assertFalse(DB::table('contacts')->where('id', $alphaContact)->exists());
        self::assertTrue(DB::table('contacts')->where('id', $betaContact)->exists());
    }

    public function testBulkDeleteWithoutSelectionIsRefused(): void
    {
        $workspace = $this->workspace();

        $this->asOwnerOf($workspace, 'alpha')
            ->from(route('contacts.index'))
            ->post(route('contacts.update'), ['action' => 'bulk_delete'])
            ->assertSessionHasErrors(['action' => __('contacts.errors.select_contact')]);
    }

    #[DataProvider('invalidNameMessageByLocale')]
    public function testDomainMessagesFollowTheOwnersLanguage(string $locale, string $expected): void
    {
        $workspace = $this->workspace();
        $this->importContacts($workspace, 'alpha', [['name' => 'Ana', 'phone' => '11999990001']]);
        $contactId = $this->contactId($workspace, 'alpha');
        $workspace['owner']->forceFill(['locale' => $locale])->save();

        $this->asOwnerOf($workspace, 'alpha')
            ->from(route('contacts.index'))
            ->post(route('contacts.update'), ['action' => 'update_contact_name', 'contact_id' => $contactId, 'contact_name' => str_repeat('A', 121)])
            ->assertSessionHasErrors(['action' => $expected]);
        self::assertSame('Ana', DB::table('contacts')->where('id', $contactId)->value('name'));
    }

    /** @return array<string, array{0: string, 1: string}> */
    public static function invalidNameMessageByLocale(): array
    {
        return [
            'pt-BR' => ['pt-BR', 'Informe um nome válido de até 120 caracteres.'],
            'en-US' => ['en-US', 'Enter a valid name of up to 120 characters.'],
            'es-ES' => ['es-ES', 'Introduce un nombre válido de hasta 120 caracteres.'],
        ];
    }

    public function testBroadcastIsQueuedOnTheConnectorThroughAConnectedNumber(): void
    {
        $workspace = $this->workspace();
        $this->importContacts($workspace, 'alpha', [['name' => 'Ana', 'phone' => '11999990001']]);
        $accountId = $this->connectNumber($workspace['alpha'], 'Atendimento');
        $this->fakeConnector(['id' => 'lote-1', 'status' => 'queued']);

        $this->asOwnerOf($workspace, 'alpha')->get(route('contacts.index'))->assertOk()->assertSee('Atendimento');

        $this->post(route('contacts.update'), [
            'action' => 'contact_broadcast',
            'contact_ids' => [$this->contactId($workspace, 'alpha')],
            'whatsapp_account_id' => $accountId,
            'message' => 'Olá',
        ])->assertSessionHas('success', trans_choice('contacts.success.broadcast_queued', 1, ['count' => '1']));

        Http::assertSent(static fn (HttpRequest $request): bool => str_ends_with($request->url(), '/direct-broadcasts/queue')
            && $request['recipients'] === ['5511999990001']
            && $request['message'] === 'Olá'
            && is_string($request['operationId']) && strlen($request['operationId']) === 32);
    }

    public function testBroadcastWhenTheConnectorDoesNotConfirm(): void
    {
        $workspace = $this->workspace();
        $this->importContacts($workspace, 'alpha', [['name' => 'Ana', 'phone' => '11999990001']]);
        $accountId = $this->connectNumber($workspace['alpha'], 'Atendimento');
        $this->fakeConnector(null);

        $this->asOwnerOf($workspace, 'alpha')
            ->from(route('contacts.index'))
            ->post(route('contacts.update'), [
                'action' => 'contact_broadcast',
                'contact_ids' => [$this->contactId($workspace, 'alpha')],
                'whatsapp_account_id' => $accountId,
                'message' => 'Olá',
            ])
            ->assertSessionHasErrors(['action' => __('contacts.errors.connector_unconfirmed')]);
    }

    public function testBroadcastFromAnotherClientsNumberIsRefused(): void
    {
        $workspace = $this->workspace();
        $this->importContacts($workspace, 'alpha', [['name' => 'Ana', 'phone' => '11999990001']]);
        $betaAccount = $this->connectNumber($workspace['beta'], 'Número Beta');
        $this->fakeConnector(['id' => 'lote-1']);

        $this->asOwnerOf($workspace, 'alpha')
            ->from(route('contacts.index'))
            ->post(route('contacts.update'), [
                'action' => 'contact_broadcast',
                'contact_ids' => [$this->contactId($workspace, 'alpha')],
                'whatsapp_account_id' => $betaAccount,
                'message' => 'Olá',
            ])
            ->assertSessionHasErrors(['action' => __('contacts.errors.account_unavailable')]);
        Http::assertNotSent(static fn (HttpRequest $request): bool => str_ends_with($request->url(), '/direct-broadcasts/queue'));
    }

    public function testBroadcastWithoutMessageShowsTheOriginalMessage(): void
    {
        $workspace = $this->workspace();

        $this->asOwnerOf($workspace, 'alpha')
            ->from(route('contacts.index'))
            ->post(route('contacts.update'), ['action' => 'contact_broadcast', 'contact_ids' => [1], 'whatsapp_account_id' => 1, 'message' => ''])
            ->assertSessionHasErrors(['action' => __('contacts.errors.broadcast_invalid')]);
    }

    public function testUnknownActionIsRefused(): void
    {
        $workspace = $this->workspace();

        $this->asOwnerOf($workspace, 'alpha')
            ->from(route('contacts.index'))
            ->post(route('contacts.update'), ['action' => 'drop_everything'])
            ->assertSessionHasErrors(['action' => __('contacts.errors.unknown_action')]);
    }

    public function testDetailsOfOwnContactAndNotFoundForAnotherClient(): void
    {
        $workspace = $this->workspace();
        $this->importContacts($workspace, 'alpha', [['name' => 'Ana Alpha', 'phone' => '11999990001']]);
        $this->importContacts($workspace, 'beta', [['name' => 'Bruno Beta', 'phone' => '11999990002']]);

        $own = $this->asOwnerOf($workspace, 'alpha')->getJson(route('contacts.details', ['contact' => $this->contactId($workspace, 'alpha')]));
        $own->assertOk()->assertJsonPath('contact.name', 'Ana Alpha');
        self::assertStringContainsString('no-store', (string) $own->headers->get('Cache-Control'));

        $this->getJson(route('contacts.details', ['contact' => $this->contactId($workspace, 'beta')]))
            ->assertNotFound()
            ->assertExactJson(['error' => 'not_found']);
        $this->getJson(route('contacts.details', ['contact' => 'abc']))->assertNotFound();
    }

    public function testBulkTagNeverReachesAnotherClient(): void
    {
        $workspace = $this->workspace();
        $this->importContacts($workspace, 'alpha', [['name' => 'Ana', 'phone' => '11999990001']]);
        $this->importContacts($workspace, 'beta', [['name' => 'Bruno', 'phone' => '11999990002']]);
        $alphaContact = $this->contactId($workspace, 'alpha');
        $betaContact = $this->contactId($workspace, 'beta');

        $this->asOwnerOf($workspace, 'alpha')
            ->post(route('contacts.update'), [
                'action' => 'bulk_add_tag',
                'contact_ids' => [$alphaContact, $betaContact],
                'new_tag_name' => 'VIP',
            ])
            ->assertSessionHas('success', __('contacts.success.tag_added'));

        $tagId = (int) DB::table('contact_tags')->where('client_id', $workspace['alpha'])->where('name', 'VIP')->value('id');
        self::assertTrue(DB::table('contact_tag_assignments')->where(['contact_id' => $alphaContact, 'tag_id' => $tagId])->exists());
        self::assertFalse(DB::table('contact_tag_assignments')->where('contact_id', $betaContact)->exists());
    }

    public function testCsvWithOnlyAHeaderIsRefused(): void
    {
        $workspace = $this->workspace();
        $csv = UploadedFile::fake()->createWithContent('vazio.csv', "nome,telefone
");

        $this->asOwnerOf($workspace, 'alpha')
            ->from(route('contacts.index'))
            ->post(route('contacts.update'), ['action' => 'import_contacts', 'contacts_csv' => $csv])
            ->assertSessionHasErrors(['action' => __('contacts.errors.csv_empty')]);

        self::assertSame(0, DB::table('contacts')->where('client_id', $workspace['alpha'])->count());
    }

    public function testSemicolonSeparatedCsvImportsEveryRow(): void
    {
        $workspace = $this->workspace();
        $csv = UploadedFile::fake()->createWithContent('contatos.csv', "nome;telefone
Ana;11999990001
Bruno;11999990002
");

        $this->asOwnerOf($workspace, 'alpha')
            ->post(route('contacts.update'), ['action' => 'import_contacts', 'contacts_csv' => $csv])
            ->assertRedirect(route('contacts.index'))
            ->assertSessionHas('success');

        self::assertSame(2, DB::table('contacts')->where('client_id', $workspace['alpha'])->count());
    }

    /**
     * @return array{owner: User, member: User, alpha: int, beta: int}
     */
    private function workspace(): array
    {
        $owner = User::factory()->create(['email' => 'dono-contatos@example.test']);
        $member = User::factory()->create(['email' => 'membro-contatos@example.test']);
        $organizationId = (int) DB::table('organizations')->insertGetId([
            'owner_user_id' => $owner->id, 'name' => 'Empresa Contatos', 'created_at' => now(), 'updated_at' => now(),
        ]);
        $alpha = (int) DB::table('clients')->insertGetId(['user_id' => $owner->id, 'name' => 'Cliente Alpha', 'created_at' => now(), 'updated_at' => now()]);
        $beta = (int) DB::table('clients')->insertGetId(['user_id' => $owner->id, 'name' => 'Cliente Beta', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('organization_members')->insert([
            'organization_id' => $organizationId, 'user_id' => $owner->id, 'invited_name' => 'Dono', 'email' => $owner->email,
            'role' => 'owner', 'all_clients' => true, 'status' => 'active', 'created_at' => now(), 'updated_at' => now(),
        ]);
        $memberRow = (int) DB::table('organization_members')->insertGetId([
            'organization_id' => $organizationId, 'user_id' => $member->id, 'invited_name' => 'Membro', 'email' => $member->email,
            'role' => 'member', 'all_clients' => false, 'status' => 'active', 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('member_client_access')->insert(['organization_member_id' => $memberRow, 'client_id' => $alpha, 'created_at' => now()]);

        return ['owner' => $owner, 'member' => $member, 'alpha' => $alpha, 'beta' => $beta];
    }

    /**
     * @param array{owner: User, member: User, alpha: int, beta: int} $workspace
     * @param 'alpha'|'beta' $client
     */
    private function asOwnerOf(array $workspace, string $client): self
    {
        return $this->actingAs($workspace['owner'])->withSession([ClientContext::SESSION_KEY => $workspace[$client]]);
    }

    /**
     * @param array{owner: User, member: User, alpha: int, beta: int} $workspace
     * @param 'alpha'|'beta' $client
     * @param list<array{name: ?string, phone: string}> $rows
     */
    private function importContacts(array $workspace, string $client, array $rows): void
    {
        $this->app->make(ContactRepository::class)->importForClient($workspace[$client], (int) $workspace['owner']->id, $rows, null);
    }

    /**
     * @param array{owner: User, member: User, alpha: int, beta: int} $workspace
     * @param 'alpha'|'beta' $client
     */
    private function contactId(array $workspace, string $client): int
    {
        return (int) DB::table('contacts')->where('client_id', $workspace[$client])->orderBy('id')->value('id');
    }

    private function connectNumber(int $clientId, string $displayName): int
    {
        return (int) DB::table('whatsapp_accounts')->insertGetId([
            'client_id' => $clientId, 'connection_id' => substr(md5($displayName), 0, 32), 'display_name' => $displayName,
            'phone_number' => '55119' . random_int(10000000, 99999999), 'connection_status' => 'connected',
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    /**
     * Conector simulado: a fila de disparo responde com $queueResponse (ou falha quando null) e as demais chamadas
     * falham, o que mantém o status dos números como está no banco.
     *
     * @param array<string, mixed>|null $queueResponse
     */
    private function fakeConnector(?array $queueResponse): void
    {
        config(['grupizo.whatsapp.connector_url' => 'http://conector.test', 'grupizo.whatsapp.api_token' => str_repeat('t', 40)]);
        Http::fake([
            'conector.test/connections/*/direct-broadcasts/queue' => $queueResponse === null
                ? Http::response(['error' => 'indisponível'], 503)
                : Http::response($queueResponse, 202),
            '*' => Http::response(['error' => 'indisponível'], 503),
        ]);
    }
}
