<?php

declare(strict_types=1);

namespace Tests\Feature\Automations;

use App\Domain\Automations\AutomationRepository;
use App\Domain\Clients\ClientContext;
use App\Domain\Workers\WorkerRuntime;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\Support\CampaignFixtures;
use Tests\Support\TruncatesDatabase;
use Tests\TestCase;

final class AutomationWorkerCommandTest extends TestCase
{
    use CampaignFixtures;
    use TruncatesDatabase;

    #[TestWith([2, 'succeeded', null])]
    #[TestWith([0, 'failed', 'Não é possível dividir por zero.'])]
    public function testOnceConsumesOneEditorExecutionAndPersistsItsHistory(int $divisor, string $status, ?string $error): void
    {
        $this->app->instance(WorkerRuntime::class, new WorkerRuntime(redisEnabled: false));
        $workspace = $this->campaignWorkspace();
        $repository = app(AutomationRepository::class);
        $automationId = $repository->create($workspace['client'], (int) $workspace['owner']->id, 'Cálculo sintético', '', [
            'schemaVersion' => 1,
            'nodes' => [
                ['id' => 'trigger_1', 'type' => 'trigger.manual', 'name' => 'Manual', 'config' => []],
                ['id' => 'math_1', 'type' => 'data.math', 'name' => 'Dividir', 'config' => [
                    'left' => 8, 'right' => $divisor, 'operation' => 'divide', 'output' => 'resultado',
                ]],
            ],
            'edges' => [['source' => 'trigger_1', 'target' => 'math_1', 'branch' => 'default']],
        ]);
        $this->actingAs($workspace['owner'])->withSession([ClientContext::SESSION_KEY => $workspace['client']]);
        $first = $this->postJson('/api/automation-execution-start.php', ['automation_id' => $automationId])
            ->assertOk()->assertJsonPath('status', 'queued');
        $firstId = (int) $first->json('execution_id');
        $secondId = $repository->queueManualTest($automationId, $workspace['client'], (int) $workspace['owner']->id);

        $this->artisan('grupizo:automation-worker', ['--once' => true])->assertSuccessful();

        $this->assertDatabaseHas('automation_executions', ['id' => $firstId, 'status' => $status]);
        $this->assertDatabaseHas('automation_executions', ['id' => $secondId, 'status' => 'queued']);
        $this->assertDatabaseHas('automation_node_executions', [
            'execution_id' => $firstId, 'node_id' => 'math_1', 'status' => $status, 'error_summary' => $error,
        ]);
        $this->getJson('/api/automation-execution.php?automation_id=' . $automationId . '&execution_id=' . $firstId)
            ->assertOk()->assertJsonPath('execution.storage_status', $status)
            ->assertJsonPath('steps.1.node_id', 'math_1')->assertJsonPath('steps.1.error', $error);
    }
}
