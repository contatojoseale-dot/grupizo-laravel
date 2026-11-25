<?php

declare(strict_types=1);

namespace Tests\Feature\Automations;

use App\Domain\Automations\AutomationCatalog;
use App\Domain\Automations\AutomationRepository;
use App\Domain\Clients\ClientContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\Support\CampaignFixtures;
use Tests\Support\TruncatesDatabase;
use Tests\TestCase;

/**
 * Central de Automações (antes public/automations.php) e editor (antes public/automation.php).
 */
final class AutomationScreensTest extends TestCase
{
    use CampaignFixtures;
    use TruncatesDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Http::fake(['*' => Http::response(['error' => 'indisponível'], 503)]);
    }

    public function testGuestsAreSentToLogin(): void
    {
        $this->get(route('automations.index'))->assertRedirect(route('login'));
        $this->get(route('automations.show', ['automation' => 1]))->assertRedirect(route('login'));
        $this->post(route('automations.update'), ['action' => 'create'])->assertRedirect(route('login'));
    }

    public function testListShowsOnlyTheActiveClientsAutomations(): void
    {
        $workspace = $this->campaignWorkspace();
        $this->automation($workspace['client'], (int) $workspace['owner']->id, 'Boas-vindas VIP');
        $this->automation($workspace['foreignClient'], (int) DB::table('clients')->where('id', $workspace['foreignClient'])->value('user_id'), 'Automação alheia');

        $this->asOwner($workspace)->get(route('automations.index'))
            ->assertOk()
            ->assertSee('class="automations-main"', false)
            ->assertSee('data-automation-create-dialog', false)
            ->assertSee('automations.js', false)
            ->assertSee('Boas-vindas VIP')
            ->assertDontSee('Automação alheia');
    }

    public function testCreatingFromTheBlankTemplateOpensTheEditor(): void
    {
        $workspace = $this->campaignWorkspace();

        $response = $this->asOwner($workspace)->post(route('automations.update'), ['action' => 'create', 'template' => 'blank', 'name' => 'Nova automação']);
        $automation = DB::table('automations')->where('name', 'Nova automação')->first();
        self::assertNotNull($automation);
        $response->assertRedirect(route('automations.show', ['automation' => $automation->id]));
        self::assertSame($workspace['client'], (int) $automation->client_id);
    }

    public function testFoldersCanBeCreatedRenamedAndRemoved(): void
    {
        $workspace = $this->campaignWorkspace();

        $this->asOwner($workspace)->post(route('automations.update'), ['action' => 'create_folder', 'folder_name' => 'Vendas'])
            ->assertSessionHas('success');
        $folderId = (int) DB::table('automation_folders')->where('name', 'Vendas')->value('id');
        $this->asOwner($workspace)->post(route('automations.update'), ['action' => 'rename_folder', 'folder_id' => $folderId, 'folder_name' => 'Vendas 2026', 'return_to' => '/automations?folder=' . $folderId])
            ->assertRedirect('/automations?folder=' . $folderId)
            ->assertSessionHas('success', __('automations.feedback.pasta_renomeada'));
        $this->asOwner($workspace)->post(route('automations.update'), ['action' => 'delete_folder', 'folder_id' => $folderId])
            ->assertRedirect(route('automations.index'));
        self::assertFalse(DB::table('automation_folders')->where('id', $folderId)->exists());
    }

    public function testReturnAddressOutsideTheListIsIgnored(): void
    {
        $workspace = $this->campaignWorkspace();

        $this->asOwner($workspace)->post(route('automations.update'), ['action' => 'explodir', 'automation_id' => 1, 'return_to' => 'https://mal.example/automations'])
            ->assertRedirect('/automations')
            ->assertSessionHas('error');
    }

    public function testAutomationsOfAnotherClientCannotBeChanged(): void
    {
        $workspace = $this->campaignWorkspace();
        $foreignOwner = (int) DB::table('clients')->where('id', $workspace['foreignClient'])->value('user_id');
        $foreign = $this->automation($workspace['foreignClient'], $foreignOwner, 'Alheia');

        $this->asOwner($workspace)->post(route('automations.update'), ['action' => 'delete', 'automation_id' => $foreign])
            ->assertSessionHas('error', __('automations.feedback.a_automacao_nao_foi_encontrada'));
        $this->asOwner($workspace)->get(route('automations.show', ['automation' => $foreign]))
            ->assertRedirect(route('automations.index'))
            ->assertSessionHas('error', __('automations.editor.feedback.not_found_for_client'));
        self::assertTrue(DB::table('automations')->where('id', $foreign)->exists());
    }

    public function testEditorRendersTheCanvasAndItsData(): void
    {
        $workspace = $this->campaignWorkspace();
        $automation = $this->automation($workspace['client'], (int) $workspace['owner']->id, 'Fluxo de teste');

        $response = $this->asOwner($workspace)->get(route('automations.show', ['automation' => $automation]))
            ->assertOk()
            ->assertSee('class="graph-editor-main"', false)
            ->assertSee('id="automation-workflow-data"', false)
            ->assertSee('id="automation-meta-data"', false)
            ->assertSee('automation-editor/main.js', false)
            ->assertSee('Fluxo de teste');
        self::assertStringContainsString('"automationId":' . $automation, (string) $response->getContent());
    }

    public function testDraftCanBeSavedFromTheEditorForm(): void
    {
        $workspace = $this->campaignWorkspace();
        $automationId = $this->automation($workspace['client'], (int) $workspace['owner']->id, 'Antes');
        $workflow = (string) DB::table('automations')->where('id', $automationId)->value('draft_workflow_json');

        $this->asOwner($workspace)->post(route('automations.act', ['automation' => $automationId]), ['action' => 'save', 'name' => 'Depois', 'description' => '', 'workflow_json' => $workflow])
            ->assertRedirect(route('automations.show', ['automation' => $automationId]))
            ->assertSessionHas('success', __('automations.editor.feedback.draft_saved'));
        self::assertSame('Depois', DB::table('automations')->where('id', $automationId)->value('name'));

        $this->asOwner($workspace)->post(route('automations.act', ['automation' => $automationId]), ['action' => 'save', 'name' => 'X', 'workflow_json' => '{quebrado'])
            ->assertSessionHas('error');
    }

    private function automation(int $clientId, int $userId, string $name): int
    {
        $this->legacyOrganizations();
        $template = $this->app->make(AutomationCatalog::class)->templates()['blank'];

        return $this->app->make(AutomationRepository::class)->create($clientId, $userId, $name, '', (array) $template['workflow']);
    }

    /** @param array<string, mixed> $workspace */
    private function asOwner(array $workspace): self
    {
        return $this->actingAs($workspace['owner'])->withSession([ClientContext::SESSION_KEY => $workspace['client']]);
    }
}
