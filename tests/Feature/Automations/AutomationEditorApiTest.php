<?php

declare(strict_types=1);

namespace Tests\Feature\Automations;

use App\Domain\Automations\AutomationCatalog;
use App\Domain\Automations\AutomationRepository;
use App\Domain\Clients\ClientContext;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\Support\CampaignFixtures;
use Tests\Support\TruncatesDatabase;
use Tests\TestCase;

/**
 * Chamadas do editor de automações (antes public/api/automation-*.php), nos mesmos caminhos .php.
 */
final class AutomationEditorApiTest extends TestCase
{
    use CampaignFixtures;
    use TruncatesDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Http::fake(['*' => Http::response(['error' => 'indisponível'], 503)]);
    }

    public function testGuestsAreRefused(): void
    {
        $this->postJson('/api/automation-draft.php', ['automation_id' => 1])->assertUnauthorized();
        $this->getJson('/api/automation-execution.php?automation_id=1&execution_id=1')->assertUnauthorized();
    }

    public function testDraftIsSavedAutomatically(): void
    {
        [$workspace, $automationId] = $this->setUpAutomation();
        $workflow = (string) DB::table('automations')->where('id', $automationId)->value('draft_workflow_json');

        $this->asOwner($workspace)->postJson('/api/automation-draft.php', ['automation_id' => $automationId, 'name' => 'Renomeada', 'description' => '', 'workflow_json' => $workflow])
            ->assertOk()->assertJson(['ok' => true])->assertJsonStructure(['saved_at']);
        self::assertSame('Renomeada', DB::table('automations')->where('id', $automationId)->value('name'));

        $this->asOwner($workspace)->postJson('/api/automation-draft.php', ['automation_id' => 'x', 'workflow_json' => $workflow])
            ->assertStatus(422)->assertJson(['ok' => false, 'error' => __('automations.api.invalid_automation')]);
    }

    public function testDraftAutomationCannotBeActivatedBeforePublishing(): void
    {
        [$workspace, $automationId] = $this->setUpAutomation();

        $this->asOwner($workspace)->postJson('/api/automation-status.php', ['automation_id' => $automationId, 'active' => true])
            ->assertStatus(422)->assertJson(['ok' => false, 'error' => __('automations.api.publish_first')]);
    }

    public function testManualExecutionCanBeFollowedAndCancelled(): void
    {
        [$workspace, $automationId] = $this->setUpAutomation();

        $started = $this->asOwner($workspace)->postJson('/api/automation-execution-start.php', ['automation_id' => $automationId])
            ->assertOk()->assertJson(['ok' => true, 'status' => 'queued']);
        $executionId = (int) $started->json('execution_id');

        $this->asOwner($workspace)->getJson('/api/automation-execution.php?automation_id=' . $automationId . '&execution_id=' . $executionId)
            ->assertOk()->assertJson(['ok' => true])->assertJsonStructure(['execution' => ['public_id', 'status'], 'workflow', 'steps'])
            ->assertJsonMissingPath('execution.context_json');
        $this->asOwner($workspace)->get('/api/automation-execution-stream.php?automation_id=' . $automationId . '&execution_id=' . $executionId)
            ->assertOk()->assertHeader('Content-Type', 'text/event-stream; charset=UTF-8');
        $this->asOwner($workspace)->postJson('/api/automation-execution-cancel.php', ['automation_id' => $automationId, 'execution_id' => $executionId])
            ->assertOk()->assertJson(['ok' => true, 'status' => 'cancelled']);
    }

    public function testNodeTestsNeedAValidNode(): void
    {
        [$workspace, $automationId] = $this->setUpAutomation();

        $this->asOwner($workspace)->postJson('/api/automation-node-run.php', ['automation_id' => $automationId, 'node_id' => '1-invalido'])
            ->assertStatus(422)->assertJson(['error' => __('automations.api.invalid_node')]);
    }

    #[TestWith(['pt-BR', 'Execução inválida.', 'Esta execução não foi encontrada.'])]
    #[TestWith(['en-US', 'Invalid execution.', 'This execution was not found.'])]
    #[TestWith(['es-ES', 'Ejecución no válida.', 'No se ha encontrado esta ejecución.'])]
    public function testExecutionStreamErrorsUseTheAccountLocale(string $locale, string $invalid, string $missing): void
    {
        [$workspace, $automationId] = $this->setUpAutomation();
        $workspace['owner']->update(['locale' => $locale]);

        $this->asOwner($workspace)->get('/api/automation-execution-stream.php')
            ->assertNotFound()->assertHeader('Content-Type', 'text/event-stream; charset=UTF-8')
            ->assertContent("event: stream.error\ndata: " . json_encode(['message' => $invalid], JSON_UNESCAPED_UNICODE) . "\n\n");
        $this->asOwner($workspace)->get('/api/automation-execution-stream.php?automation_id=' . $automationId . '&execution_id=999999')
            ->assertNotFound()
            ->assertContent("event: stream.error\ndata: " . json_encode(['message' => $missing], JSON_UNESCAPED_UNICODE) . "\n\n");
    }

    #[TestWith(['pt-BR', 'Selecione um cliente antes de testar o webhook.'])]
    #[TestWith(['en-US', 'Select a client before testing the webhook.'])]
    #[TestWith(['es-ES', 'Selecciona un cliente antes de probar el webhook.'])]
    public function testWebhookTestWithoutAClientUsesTheAccountLocale(string $locale, string $message): void
    {
        $user = User::factory()->create(['locale' => $locale]);

        $this->actingAs($user)->getJson('/api/automation-webhook-test.php?automation_id=1')
            ->assertUnprocessable()->assertExactJson(['ok' => false, 'error' => $message]);
    }

    public function testWebhookTestListeningCanStartAndStop(): void
    {
        [$workspace, $automationId] = $this->setUpAutomation();

        $this->asOwner($workspace)->getJson('/api/automation-webhook-test.php?automation_id=' . $automationId)->assertOk()->assertJson(['ok' => true]);
        $this->asOwner($workspace)->postJson('/api/automation-webhook-test.php', ['automation_id' => $automationId, 'action' => 'cancel'])
            ->assertOk()->assertJson(['ok' => true, 'active' => false]);
        $this->asOwner($workspace)->postJson('/api/automation-webhook-test.php', ['automation_id' => $automationId, 'action' => 'outra'])
            ->assertStatus(422)->assertJson(['error' => __('automations.api.invalid_test')]);
    }

    public function testAnotherClientsAutomationAndFilesAreNotExposed(): void
    {
        [$workspace] = $this->setUpAutomation();
        $foreignOwner = (int) DB::table('clients')->where('id', $workspace['foreignClient'])->value('user_id');
        $foreign = $this->automation($workspace['foreignClient'], $foreignOwner);

        $this->asOwner($workspace)->postJson('/api/automation-execution-start.php', ['automation_id' => $foreign])->assertStatus(422);
        $this->asOwner($workspace)->getJson('/api/automation-execution.php?automation_id=' . $foreign . '&execution_id=1')->assertNotFound();
        $this->asOwner($workspace)->get('/api/automation-execution-stream.php?automation_id=' . $foreign . '&execution_id=1')->assertNotFound();
        $this->asOwner($workspace)->get('/api/automation-binary.php?file=1')->assertNotFound();
        self::assertSame(0, DB::table('automation_executions')->where('automation_id', $foreign)->count());
    }

    /** @return array{0: array<string, mixed>, 1: int} */
    private function setUpAutomation(): array
    {
        $workspace = $this->campaignWorkspace();

        return [$workspace, $this->automation($workspace['client'], (int) $workspace['owner']->id)];
    }

    private function automation(int $clientId, int $userId): int
    {
        $this->legacyOrganizations();
        $template = $this->app->make(AutomationCatalog::class)->templates()['blank'];

        return $this->app->make(AutomationRepository::class)->create($clientId, $userId, 'Fluxo', '', (array) $template['workflow']);
    }

    /** @param array<string, mixed> $workspace */
    private function asOwner(array $workspace): self
    {
        return $this->actingAs($workspace['owner'])->withSession([ClientContext::SESSION_KEY => $workspace['client']]);
    }
}
