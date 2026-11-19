<?php

declare(strict_types=1);

namespace Tests\Feature\Automations;

use App\Domain\Automations\AutomationEngine;
use App\Domain\Automations\AutomationWorkflow;
use App\Domain\Automations\WorkflowEngine\ExecutionContext;
use App\Domain\Automations\WorkflowEngine\ExpressionEngine;
use App\Domain\Automations\WorkflowEngine\WorkflowItem;
use LogicException;
use ReflectionMethod;
use Tests\Support\CampaignFixtures;
use Tests\Support\TruncatesDatabase;
use Tests\TestCase;
use Throwable;

/**
 * Porte de tests/automation_workflow_items.php do original.
 */
final class AutomationWorkflowItemsTest extends TestCase
{
    use CampaignFixtures;
    use TruncatesDatabase;

    public function testOriginalScenario(): void
    {
        $execute = new ReflectionMethod(AutomationEngine::class, 'executeNode');
        $workflow = ['nodes' => [
            ['id' => 'source_1', 'name' => 'Fonte'],
            ['id' => 'loop_1', 'name' => 'Percorrer itens'],
            ['id' => 'filter_1', 'name' => 'Filtrar'],
            ['id' => 'set_1', 'name' => 'Definir valor'],
        ]];

        $source = [];
        for ($index = 0; $index < 300; $index++) {
            $source[] = ['value' => $index, 'keep' => $index % 2 === 0];
        }
        $context = ExecutionContext::initialize(['event' => $source], $workflow);
        $context = ExecutionContext::storeNode($context, ['id' => 'source_1', 'name' => 'Fonte', 'type' => 'trigger.webhook'], WorkflowItem::normalizeMany($source));

        $editContext = ExecutionContext::initialize(['event' => ['source' => 'anterior', 'telefone' => '5516999999999']], $workflow);
        $editContext = ExecutionContext::storeNode($editContext, ['id' => 'source_1', 'name' => 'Fonte', 'type' => 'trigger.webhook'], [
            WorkflowItem::make(['source' => 'anterior', 'telefone' => '5516999999999']),
        ]);
        $edited = $execute->invoke(app(AutomationEngine::class), 0, 0, 0, [
            'id' => 'edit_1', 'name' => 'Edit Fields', 'type' => 'data.edit_fields', 'config' => [],
        ], $editContext, [
            'fields' => [['name' => 'test', 'value' => true, 'valueType' => 'boolean']],
            // Configuração legada não pode reintroduzir o item anterior.
            'keep_only_defined' => false,
        ]);

        $loop = $execute->invoke(app(AutomationEngine::class), 0, 0, 0, [
            'id' => 'loop_1', 'name' => 'Percorrer itens', 'type' => 'logic.loop', 'config' => ['batch_size' => 100],
        ], $context, ['batch_size' => 100]);

        $filterConfig = [
            'left' => ['mode' => 'expression', 'expression' => ['type' => 'nodeReference', 'nodeId' => 'source_1', 'accessor' => 'item', 'path' => ['json', 'keep']]],
            'operator' => 'true',
            'right' => '',
        ];
        $filtered = $execute->invoke(app(AutomationEngine::class), 0, 0, 0, [
            'id' => 'filter_1', 'name' => 'Filtrar', 'type' => 'logic.filter', 'config' => $filterConfig,
        ], $context, app(ExpressionEngine::class)->resolve($filterConfig, $context, 'filter_1', 0));

        $setConfig = [
            'output' => 'copied',
            'value' => ['mode' => 'expression', 'expression' => ['type' => 'nodeReference', 'nodeId' => 'source_1', 'accessor' => 'item', 'path' => ['json', 'value']]],
        ];
        $mapped = $execute->invoke(app(AutomationEngine::class), 0, 0, 0, [
            'id' => 'set_1', 'name' => 'Definir valor', 'type' => 'data.set_variable', 'config' => $setConfig,
        ], $context, app(ExpressionEngine::class)->resolve($setConfig, $context, 'set_1', 0));

        $merged = $execute->invoke(app(AutomationEngine::class), 0, 0, 0, [
            'id' => 'merge_1', 'name' => 'Mesclar', 'type' => 'data.merge', 'config' => [],
        ], $context, [
            'left' => [WorkflowItem::make(['id' => 1, 'left' => true]), WorkflowItem::make(['id' => 2, 'left' => true])],
            'right' => [WorkflowItem::make(['right' => 'a']), WorkflowItem::make(['right' => 'b'])],
            'mode' => 'position',
        ]);

        $structuredWorkflow = [
            'nodes' => [
                ['id' => 'trigger_1', 'type' => 'trigger.manual', 'name' => 'Manual renomeado', 'config' => []],
                ['id' => 'set_1', 'type' => 'data.set_variable', 'name' => 'Definir', 'config' => [
                    'output' => 'valor',
                    'value' => ['mode' => 'expression', 'expression' => ['type' => 'nodeReference', 'nodeId' => 'trigger_1', 'accessor' => 'first', 'path' => ['json', 'source']]],
                ]],
                ['id' => 'stop_1', 'type' => 'logic.stop', 'name' => 'Fim', 'config' => ['reason' => 'Ok']],
            ],
            'edges' => [
                ['source' => 'trigger_1', 'target' => 'set_1', 'branch' => 'default'],
                ['source' => 'set_1', 'target' => 'stop_1', 'branch' => 'default'],
            ],
        ];
        $publishedAstAccepted = true;
        try {
            app(AutomationWorkflow::class)->normalize($structuredWorkflow, true);
        } catch (Throwable) {
            $publishedAstAccepted = false;
        }

        $deletedDraft = $structuredWorkflow;
        $deletedDraft['nodes'] = [
            ['id' => 'trigger_2', 'type' => 'trigger.manual', 'name' => 'Outro gatilho', 'config' => []],
            ...array_values(array_filter($deletedDraft['nodes'], static fn (array $node): bool => $node['id'] !== 'trigger_1')),
        ];
        $deletedDraft['edges'] = [['source' => 'trigger_2', 'target' => 'set_1', 'branch' => 'default'], ['source' => 'set_1', 'target' => 'stop_1', 'branch' => 'default']];
        $deletedDraftAccepted = true;
        try {
            app(AutomationWorkflow::class)->normalize($deletedDraft, false);
        } catch (Throwable) {
            $deletedDraftAccepted = false;
        }
        $deletedPublishRejected = false;
        try {
            app(AutomationWorkflow::class)->normalize($deletedDraft, true);
        } catch (LogicException) {
            $deletedPublishRejected = true;
        }

        $tests = [
            '300 itens atravessam loop' => count((array) ($loop['items'] ?? [])) === 300,
            'filter remove metade' => count((array) ($filtered['items'] ?? [])) === 150,
            'mapeamento preserva 300 itens' => count((array) ($mapped['items'] ?? [])) === 300,
            'item linking preservado' => ($mapped['items'][217]['pairedItem']['item'] ?? null) === 217,
            'valor por item resolvido' => ($mapped['items'][217]['json']['copied'] ?? null) === 217,
            'Edit Fields retorna apenas os campos definidos' => ($edited['output'] ?? null) === ['test' => true],
            'merge por posição' => count((array) ($merged['items'] ?? [])) === 2 && ($merged['items'][1]['json']['right'] ?? null) === 'b',
            'AST publica por nodeId' => $publishedAstAccepted,
            'node removido permanece editável no rascunho' => $deletedDraftAccepted,
            'node removido bloqueia publicação' => $deletedPublishRejected,
        ];

        $failed = array_keys(array_filter($tests, static fn (bool $passed): bool => !$passed));
        self::assertSame([], $failed, 'Casos que falharam.');

        // As conferências acima lançam exceção se o comportamento do original não se mantiver.
        $this->addToAssertionCount(1);
    }
}
