<?php

declare(strict_types=1);

namespace Tests\Feature\Automations;

use App\Domain\Automations\WorkflowEngine\ExecutionContext;
use App\Domain\Automations\WorkflowEngine\ExpressionEngine;
use App\Domain\Automations\WorkflowEngine\ExpressionResolutionException;
use App\Domain\Automations\WorkflowEngine\WorkflowItem;
use Tests\Support\CampaignFixtures;
use Tests\Support\TruncatesDatabase;
use Tests\TestCase;

/**
 * Porte de tests/automation_expression_engine.php do original.
 */
final class AutomationExpressionEngineTest extends TestCase
{
    use CampaignFixtures;
    use TruncatesDatabase;

    public function testOriginalScenario(): void
    {
        $workflow = ['nodes' => [
            ['id' => 'webhook_1', 'name' => 'Webhook'],
            ['id' => 'format_1', 'name' => 'Formatar'],
        ]];
        $context = ExecutionContext::initialize(['event' => ['seed' => true]], $workflow);
        $sourceItems = [
            WorkflowItem::make(['nome' => 'Lucas', 'nested' => ['phones' => ['16999999999']], 'zero' => 0, 'false' => false, 'empty' => '', 'null' => null]),
            WorkflowItem::make(['nome' => 'João', 'nested' => ['phones' => ['16888888888']]]),
        ];
        $context = ExecutionContext::storeNode($context, ['id' => 'webhook_1', 'name' => 'Webhook', 'type' => 'trigger.webhook'], $sourceItems);
        $context['_workflow_data']['current_input_items'] = [
            WorkflowItem::make(['current' => 'second'], ['nodeId' => 'webhook_1', 'item' => 1]),
        ];

        $tests = [
            'node first' => app(ExpressionEngine::class)->resolve('{{ $(\'Webhook\').first().json.nome }}', $context) === 'Lucas',
            'node last' => app(ExpressionEngine::class)->resolve('{{ $(\'Webhook\').last().json.nome }}', $context) === 'João',
            'node all com caminho' => app(ExpressionEngine::class)->resolve('{{ $node["webhook_1"].all().json.nome }}', $context) === ['Lucas', 'João'],
            'node id estável' => app(ExpressionEngine::class)->resolve('{{ $node["webhook_1"].first().json.nested.phones[0] }}', $context) === '16999999999',
            'item linking' => app(ExpressionEngine::class)->resolve('{{ $node["webhook_1"].item.json.nome }}', $context) === 'João',
            'input all' => count(app(ExpressionEngine::class)->resolve('{{ $input.all() }}', $context)) === 1,
            'json atual' => app(ExpressionEngine::class)->resolve('{{ $json.current }}', $context) === 'second',
            'zero preservado' => app(ExpressionEngine::class)->resolve('{{ $node["webhook_1"].first().json.zero }}', $context) === 0,
            'false preservado' => app(ExpressionEngine::class)->resolve('{{ $node["webhook_1"].first().json.false }}', $context) === false,
            'string vazia preservada' => app(ExpressionEngine::class)->resolve('{{ $node["webhook_1"].first().json.empty }}', $context) === '',
            'null preservado' => app(ExpressionEngine::class)->resolve('{{ $node["webhook_1"].first().json.null }}', $context) === null,
            'template misto' => app(ExpressionEngine::class)->resolve('Olá {{ $node["webhook_1"].item.json.nome }}!', $context) === 'Olá João!',
            'referência estruturada' => app(ExpressionEngine::class)->resolve([
                'mode' => 'expression',
                'expression' => ['type' => 'nodeReference', 'nodeId' => 'webhook_1', 'accessor' => 'item', 'path' => ['json', 'nome']],
            ], $context) === 'João',
            'template estruturado' => app(ExpressionEngine::class)->resolve([
                'mode' => 'template',
                'parts' => [
                    ['type' => 'text', 'value' => 'Oi '],
                    ['type' => 'nodeReference', 'nodeId' => 'webhook_1', 'accessor' => 'first', 'path' => ['json', 'nome']],
                ],
            ], $context) === 'Oi Lucas',
            'template estruturado preserva tokens legados' => app(ExpressionEngine::class)->resolve([
                'mode' => 'template',
                'parts' => [
                    ['type' => 'text', 'value' => 'Origem: {{ event.seed }} · '],
                    ['type' => 'nodeReference', 'nodeId' => 'webhook_1', 'accessor' => 'first', 'path' => ['json', 'nome']],
                ],
            ], $context) === 'Origem: true · Lucas',
        ];

        $controlledError = false;
        try {
            app(ExpressionEngine::class)->resolve('{{ $node["deleted_node"].first().json.nome }}', $context, 'format_1');
        } catch (ExpressionResolutionException $exception) {
            $controlledError = ($exception->details()['code'] ?? '') === 'EXPRESSION_RESOLUTION_ERROR';
        }
        $tests['node excluído gera erro controlado'] = $controlledError;

        $unsafeRejected = false;
        try {
            app(ExpressionEngine::class)->resolve('{{ phpinfo() }}', $context);
        } catch (ExpressionResolutionException) {
            $unsafeRejected = true;
        }
        $tests['execução arbitrária bloqueada'] = $unsafeRejected;

        $context = ExecutionContext::storeNode($context, ['id' => 'filter_1', 'name' => 'Filtrar', 'type' => 'logic.filter'], [
            WorkflowItem::make(['current' => 'second'], ['nodeId' => 'webhook_1', 'item' => 1]),
        ]);
        $context = ExecutionContext::storeNode($context, ['id' => 'map_1', 'name' => 'Mapear', 'type' => 'data.edit_fields'], [
            WorkflowItem::make(['mapped' => true], ['nodeId' => 'filter_1', 'item' => 0]),
        ]);
        $tests['item linking atravessa vários nodes'] = app(ExpressionEngine::class)->resolve('{{ $node["webhook_1"].item.json.nome }}', $context) === 'João';

        $failed = array_keys(array_filter($tests, static fn (bool $passed): bool => !$passed));
        self::assertSame([], $failed, 'Casos que falharam.');

        // As conferências acima lançam exceção se o comportamento do original não se mantiver.
        $this->addToAssertionCount(1);
    }
}
