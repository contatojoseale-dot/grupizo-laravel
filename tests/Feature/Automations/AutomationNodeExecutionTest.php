<?php

declare(strict_types=1);

namespace Tests\Feature\Automations;

use App\Domain\Automations\AutomationEngine;
use App\Domain\Automations\AutomationRepository;
use App\Domain\Automations\AutomationWorkflow;
use App\Support\LegacyDb;
use Tests\Support\CampaignFixtures;
use Tests\Support\TruncatesDatabase;
use Tests\TestCase;

/**
 * Porte de tests/automation_node_execution.php do original.
 */
final class AutomationNodeExecutionTest extends TestCase
{
    use CampaignFixtures;
    use TruncatesDatabase;

    public function testOriginalScenario(): void
    {
        /** Testa execução parcial, cadeia anterior, JSON e isolamento por titular. */


        $pdo = LegacyDb::connection();
        $pdo->exec("INSERT INTO users (id,email,password_hash,plan_code) VALUES (1,'owner@example.test','x','plus'),(2,'other@example.test','x','plus')");
        $pdo->exec("INSERT INTO clients (id,user_id,name) VALUES (10,1,'Cliente A'),(20,2,'Cliente B')");
        $this->legacyOrganizations();

        $node = static fn (string $id, string $type, array $config, int $x): array => [
            'id' => $id, 'type' => $type, 'name' => $id, 'config' => $config,
            'position' => ['x' => $x, 'y' => 120], 'disabled' => false,
        ];
        $workflow = [
            'schemaVersion' => 1,
            'nodes' => [
                $node('trigger', 'trigger.manual', [], 100),
                $node('seed', 'data.set_variable', ['output' => 'seed', 'value' => 7], 380),
                $node('total', 'data.math', ['left' => '{{variables.seed}}', 'operation' => 'add', 'right' => 5, 'precision' => 2, 'output' => 'total'], 660),
                $node('after', 'logic.stop', ['reason' => 'Não deve executar'], 940),
                // Node solto e incompleto: não pode impedir o teste da cadeia válida.
                $node('draft_only', 'whatsapp.send', ['recipient' => '', 'message' => ''], 660),
            ],
            'edges' => [
                ['source' => 'trigger', 'target' => 'seed', 'branch' => 'default'],
                ['source' => 'seed', 'target' => 'total', 'branch' => 'default'],
                ['source' => 'total', 'target' => 'after', 'branch' => 'default'],
            ],
        ];
        $automationId = app(AutomationRepository::class)->create(10, 1, 'Teste parcial', '', $workflow);
        $executionId = app(AutomationRepository::class)->queueNodeTest($automationId, 10, 1, 'total');
        $claimed = app(AutomationEngine::class)->claimNext();
        if (is_array($claimed)) {
            app(AutomationEngine::class)->run($claimed);
        }
        $execution = app(AutomationRepository::class)->executionOwned($executionId, $automationId, 10, 1);
        $logs = app(AutomationRepository::class)->nodeExecutionsOwned($executionId, 10, 1);
        $nodeIds = array_column($logs, 'node_id');
        $output = json_decode((string) ($logs[2]['output_json'] ?? '{}'), true);
        $foreign = app(AutomationRepository::class)->executionOwned($executionId, $automationId, 20, 2);

        // Um segundo teste do mesmo caminho reaproveita os predecessores já
        // concluídos. Eles continuam registrados para compor INPUT/OUTPUT, mas não
        // consomem novas operações nem repetem ações externas.
        $usageBeforeReuse = (int) ($pdo->query("SELECT used_operations FROM automation_usage WHERE client_id = 10")->fetchColumn() ?: 0);
        $reusedExecutionId = app(AutomationRepository::class)->queueNodeTest($automationId, 10, 1, 'total', $executionId);
        $reusedSnapshot = app(AutomationRepository::class)->executionOwned($reusedExecutionId, $automationId, 10, 1);
        $reusedWorkflow = is_array($reusedSnapshot) ? app(AutomationWorkflow::class)->decode((string) $reusedSnapshot['workflow_json']) : [];
        $reusedNodes = [];
        foreach ((array) ($reusedWorkflow['nodes'] ?? []) as $reusedNode) {
            $reusedNodes[(string) $reusedNode['id']] = $reusedNode;
        }
        $reusedClaim = app(AutomationEngine::class)->claimNext();
        if (is_array($reusedClaim)) {
            app(AutomationEngine::class)->run($reusedClaim);
        }
        $reusedExecution = app(AutomationRepository::class)->executionOwned($reusedExecutionId, $automationId, 10, 1);
        $usageAfterReuse = (int) ($pdo->query("SELECT used_operations FROM automation_usage WHERE client_id = 10")->fetchColumn() ?: 0);

        $branchWorkflow = [
            'schemaVersion' => 1,
            'nodes' => [
                $node('branch_trigger', 'trigger.manual', [], 100),
                $node('condition', 'logic.if', ['left' => 1, 'operator' => 'equals', 'right' => 1], 380),
                $node('yes', 'logic.stop', ['reason' => 'Sim'], 660),
                $node('no', 'logic.stop', ['reason' => 'Não'], 660),
            ],
            'edges' => [
                ['source' => 'branch_trigger', 'target' => 'condition', 'branch' => 'default'],
                ['source' => 'condition', 'target' => 'yes', 'branch' => 'true'],
                ['source' => 'condition', 'target' => 'no', 'branch' => 'false'],
            ],
        ];
        $branchAutomationId = app(AutomationRepository::class)->create(10, 1, 'Teste de rota', '', $branchWorkflow);
        $branchExecutionId = app(AutomationRepository::class)->queueNodeTest($branchAutomationId, 10, 1, 'no');
        $branchClaim = app(AutomationEngine::class)->claimNext();
        if (is_array($branchClaim)) {
            app(AutomationEngine::class)->run($branchClaim);
        }
        $branchExecution = app(AutomationRepository::class)->executionOwned($branchExecutionId, $branchAutomationId, 10, 1);

        $astWorkflow = [
            'schemaVersion' => 1,
            'nodes' => [
                $node('ast_trigger', 'trigger.manual', [], 100),
                $node('ast_value', 'data.set_variable', [
                    'output' => 'actor',
                    'value' => [
                        'mode' => 'expression',
                        'expression' => ['type' => 'nodeReference', 'nodeId' => 'ast_trigger', 'accessor' => 'item', 'path' => ['json', 'requested_by']],
                    ],
                ], 380),
            ],
            'edges' => [
                ['source' => 'ast_trigger', 'target' => 'ast_value', 'branch' => 'default'],
            ],
        ];
        $astAutomationId = app(AutomationRepository::class)->create(10, 1, 'Teste de expressão estruturada', '', $astWorkflow);
        $astExecutionId = app(AutomationRepository::class)->queueNodeTest($astAutomationId, 10, 1, 'ast_value');
        $astClaim = app(AutomationEngine::class)->claimNext();
        if (is_array($astClaim)) {
            app(AutomationEngine::class)->run($astClaim);
        }
        $astLogs = app(AutomationRepository::class)->nodeExecutionsOwned($astExecutionId, 10, 1);
        $astLog = $astLogs[1] ?? [];
        $astParameters = json_decode((string) ($astLog['parameters_json'] ?? '{}'), true);
        $astResolved = json_decode((string) ($astLog['resolved_parameters_json'] ?? '{}'), true);
        $astItems = json_decode((string) ($astLog['output_items_json'] ?? '[]'), true);

        $editWorkflow = [
            'schemaVersion' => 1,
            'nodes' => [
                $node('edit_trigger', 'trigger.manual', [], 100),
                $node('edit_fields', 'data.edit_fields', [
                    'fields' => [['name' => 'test', 'value' => true, 'valueType' => 'boolean']],
                    // Simula um workflow antigo que ainda guardava esta opção.
                    'keep_only_defined' => false,
                ], 380),
            ],
            'edges' => [
                ['source' => 'edit_trigger', 'target' => 'edit_fields', 'branch' => 'default'],
            ],
        ];
        $editAutomationId = app(AutomationRepository::class)->create(10, 1, 'Teste Edit Fields isolado', '', $editWorkflow);
        $editExecutionId = app(AutomationRepository::class)->queueNodeTest($editAutomationId, 10, 1, 'edit_fields');
        $editClaim = app(AutomationEngine::class)->claimNext();
        if (is_array($editClaim)) {
            app(AutomationEngine::class)->run($editClaim);
        }
        $editLogs = app(AutomationRepository::class)->nodeExecutionsOwned($editExecutionId, 10, 1);
        $editNodeIds = array_column($editLogs, 'node_id');
        $editLogIndex = array_search('edit_fields', $editNodeIds, true);
        $editOutput = $editLogIndex === false ? null : json_decode((string) ($editLogs[$editLogIndex]['output_json'] ?? '{}'), true);
        $editOutputItems = $editLogIndex === false ? null : json_decode((string) ($editLogs[$editLogIndex]['output_items_json'] ?? '[]'), true);

        $mergeWorkflow = [
            'schemaVersion' => 1,
            'nodes' => [
                $node('merge_trigger', 'trigger.manual', [], 100),
                $node('merge_left', 'data.set_variable', ['output' => 'leftValue', 'value' => 'A'], 380),
                $node('merge_right', 'data.set_variable', ['output' => 'rightValue', 'value' => 'B'], 380),
                $node('merge_target', 'data.merge', ['mode' => 'position'], 660),
            ],
            'edges' => [
                ['source' => 'merge_trigger', 'target' => 'merge_left', 'branch' => 'default'],
                ['source' => 'merge_trigger', 'target' => 'merge_right', 'branch' => 'default'],
                ['source' => 'merge_left', 'target' => 'merge_target', 'branch' => 'default', 'target_port' => 'input_1'],
                ['source' => 'merge_right', 'target' => 'merge_target', 'branch' => 'default', 'target_port' => 'input_2'],
            ],
        ];
        $mergeAutomationId = app(AutomationRepository::class)->create(10, 1, 'Teste Merge físico', '', $mergeWorkflow);
        $mergeExecutionId = app(AutomationRepository::class)->queueNodeTest($mergeAutomationId, 10, 1, 'merge_target');
        $mergeClaim = app(AutomationEngine::class)->claimNext();
        if (is_array($mergeClaim)) {
            app(AutomationEngine::class)->run($mergeClaim);
        }
        $mergeExecution = app(AutomationRepository::class)->executionOwned($mergeExecutionId, $mergeAutomationId, 10, 1);
        $mergeLogs = app(AutomationRepository::class)->nodeExecutionsOwned($mergeExecutionId, 10, 1);
        $mergeNodeIds = array_column($mergeLogs, 'node_id');
        $mergeOutputItems = json_decode((string) (($mergeLogs[array_search('merge_target', $mergeNodeIds, true)]['output_items_json'] ?? '[]')), true);
        if (!is_array($mergeExecution) || $mergeExecution['status'] !== 'succeeded') {
        }

        $checks = [
            'execução parcial termina com sucesso' => is_array($execution) && $execution['status'] === 'succeeded',
            'executa gatilho e todos os predecessores' => $nodeIds === ['trigger', 'seed', 'total'],
            'não executa nodes posteriores ou soltos' => !in_array('after', $nodeIds, true) && !in_array('draft_only', $nodeIds, true),
            'persiste output JSON do node' => is_array($output) && (float) ($output['total'] ?? 0) === 12.0,
            'isola histórico por titular' => $foreign === false,
            'reaproveita os dados dos predecessores já executados' => isset($reusedNodes['trigger']['config']['_pinned_output'], $reusedNodes['seed']['config']['_pinned_output']) && !isset($reusedNodes['total']['config']['_pinned_output']),
            'executa somente o node solicitado após reutilizar predecessores' => is_array($reusedExecution) && $reusedExecution['status'] === 'succeeded' && $usageAfterReuse - $usageBeforeReuse === 1,
            'falha quando a condição não alcança o alvo' => is_array($branchExecution) && $branchExecution['status'] === 'failed' && str_contains((string) $branchExecution['error_summary'], 'não alcançou'),
            'persiste AST sem converter para texto' => ($astParameters['value']['mode'] ?? null) === 'expression' && ($astParameters['value']['expression']['nodeId'] ?? null) === 'ast_trigger',
            'persiste parâmetros resolvidos do teste' => (int) ($astResolved['value'] ?? 0) === 1,
            'persiste WorkflowItem[] do output' => is_array($astItems) && (int) ($astItems[0]['json']['actor'] ?? 0) === 1,
            'Edit Fields não herda o output do node anterior' => $editOutput === ['test' => true] && ($editOutputItems[0]['json'] ?? null) === ['test' => true],
            'fan-out executa os dois caminhos do Merge' => is_array($mergeExecution) && $mergeExecution['status'] === 'succeeded' && in_array('merge_left', $mergeNodeIds, true) && in_array('merge_right', $mergeNodeIds, true),
            'Merge aguarda e combina as duas entradas físicas' => is_array($mergeOutputItems) && ($mergeOutputItems[0]['json']['leftValue'] ?? null) === 'A' && ($mergeOutputItems[0]['json']['rightValue'] ?? null) === 'B',
        ];
        foreach ($checks as $label => $passed) {
        }
        self::assertNotContains(false, $checks, 'Falharam: ' . implode(', ', array_keys(array_filter($checks, static fn (bool $ok): bool => !$ok))));

        // As conferências acima lançam exceção se o comportamento do original não se mantiver.
        $this->addToAssertionCount(1);
    }
}
