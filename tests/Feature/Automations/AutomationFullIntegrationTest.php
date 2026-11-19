<?php

declare(strict_types=1);

namespace Tests\Feature\Automations;

use App\Domain\Automations\AutomationCatalog;
use App\Domain\Automations\AutomationEngine;
use App\Domain\Automations\AutomationEventBus;
use App\Domain\Automations\AutomationRepository;
use App\Support\LegacyDb;
use Tests\Support\CampaignFixtures;
use Tests\Support\TruncatesDatabase;
use Tests\TestCase;

/**
 * Porte de tests/automation_full_integration.php do original.
 */
final class AutomationFullIntegrationTest extends TestCase
{
    use CampaignFixtures;
    use TruncatesDatabase;

    public function testOriginalScenario(): void
    {
        /**
         * Integração ponta a ponta do editor definitivo.
         *
         * Valida catálogo, publicação, fan-out, duas entradas físicas do Merge,
         * expressions por nodeId, execução persistida e histórico por node.
         */


        $pdo = LegacyDb::connection();
        $pdo->exec("INSERT INTO users (id,email,password_hash,plan_code) VALUES (1,'integration@example.test','x','free')");
        $pdo->exec("INSERT INTO clients (id,user_id,name) VALUES (10,1,'Integração')");
        $this->legacyOrganizations();

        $node = static fn (string $id, string $type, array $config, int $x, int $y): array => [
            'id' => $id,
            'type' => $type,
            'name' => $id,
            'config' => $config,
            'settings' => ['retryOnFail' => false, 'continueOnError' => false, 'timeout' => null, 'notes' => ''],
            'position' => ['x' => $x, 'y' => $y],
            'disabled' => false,
        ];
        $reference = static fn (string $nodeId, array $path): array => [
            'mode' => 'expression',
            'expression' => ['type' => 'nodeReference', 'nodeId' => $nodeId, 'accessor' => 'first', 'path' => $path],
        ];

        $workflow = [
            'schemaVersion' => AutomationCatalog::SCHEMA_VERSION,
            'nodes' => [
                $node('trigger', 'trigger.manual', [], 80, 180),
                $node('left', 'data.edit_fields', [
                    'fields' => [['name' => 'leftValue', 'value' => 'A', 'valueType' => 'string']],
                    'keep_only_defined' => true,
                ], 340, 100),
                $node('right', 'data.edit_fields', [
                    'fields' => [['name' => 'rightValue', 'value' => 'B', 'valueType' => 'string']],
                    'keep_only_defined' => true,
                ], 340, 260),
                $node('merge', 'data.merge', ['mode' => 'position'], 610, 180),
                $node('condition', 'logic.if', [
                    'conditions' => [[
                        'left' => $reference('merge', ['json', 'leftValue']),
                        'operator' => 'equals',
                        'right' => 'A',
                    ]],
                    'combine' => 'and',
                ], 870, 180),
                $node('stop', 'logic.stop', ['reason' => 'Integração concluída', 'status' => 'completed'], 1130, 130),
            ],
            'edges' => [
                ['source' => 'trigger', 'target' => 'left', 'branch' => 'default'],
                ['source' => 'trigger', 'target' => 'right', 'branch' => 'default'],
                ['source' => 'left', 'target' => 'merge', 'branch' => 'default', 'target_port' => 'input_1'],
                ['source' => 'right', 'target' => 'merge', 'branch' => 'default', 'target_port' => 'input_2'],
                ['source' => 'merge', 'target' => 'condition', 'branch' => 'default'],
                ['source' => 'condition', 'target' => 'stop', 'branch' => 'true'],
            ],
        ];

        $catalog = app(AutomationCatalog::class)->nodes();
        $requiredTypes = [
            'trigger.manual', 'trigger.schedule', 'trigger.webhook',
            'logic.if', 'logic.switch', 'logic.filter', 'logic.loop', 'logic.wait',
            'logic.rate_limit', 'logic.deduplicate', 'logic.noop', 'logic.stop',
            'data.edit_fields', 'data.merge', 'data.math', 'data.json_parse',
            'http.request', 'contact.save', 'contact.find', 'tag.add', 'tag.remove',
            'community.list_members', 'whatsapp.send', 'whatsapp.send_group',
            'whatsapp.send_community', 'whatsapp.connected',
        ];
        $legacyTypes = ['webhook.respond', 'webhook.send', 'logic.wait_until', 'data.set_variable'];

        $automationId = app(AutomationRepository::class)->create(10, 1, 'Integração definitiva', '', $workflow);
        $version = app(AutomationRepository::class)->publish($automationId, 10, 1);
        $queued = app(AutomationEventBus::class)->publishManual($automationId, 10, 1, ['source' => 'integration-test']);
        $claimed = app(AutomationEngine::class)->claimNext();
        if (is_array($claimed)) {
            app(AutomationEngine::class)->run($claimed);
        }
        $execution = app(AutomationRepository::class)->recentExecutions($automationId, 10, 1, 1)[0] ?? null;
        $executionId = is_array($execution) ? (int) $execution['id'] : 0;
        $logs = $executionId > 0 ? app(AutomationRepository::class)->nodeExecutionsOwned($executionId, 10, 1) : [];
        $nodeIds = array_column($logs, 'node_id');
        $mergeIndex = array_search('merge', $nodeIds, true);
        $mergeItems = is_int($mergeIndex) ? json_decode((string) ($logs[$mergeIndex]['output_items_json'] ?? '[]'), true) : [];

        $checks = [
            'catálogo definitivo executável' => array_reduce($requiredTypes, static fn (bool $ok, string $type): bool => $ok && ($catalog[$type]['executable'] ?? false) === true, true),
            'nodes legados fora do catálogo visível' => array_reduce($legacyTypes, static fn (bool $ok, string $type): bool => $ok && ($catalog[$type]['hidden'] ?? false) === true, true),
            'workflow publica' => $version === 1,
            'execução entra na fila' => $queued === 1,
            'execução termina com sucesso' => is_array($execution) && ($execution['status'] ?? null) === 'succeeded',
            'fan-out executa os dois lados' => in_array('left', $nodeIds, true) && in_array('right', $nodeIds, true),
            'Merge combina Input 1 e Input 2' => is_array($mergeItems) && ($mergeItems[0]['json']['leftValue'] ?? null) === 'A' && ($mergeItems[0]['json']['rightValue'] ?? null) === 'B',
            'expression por nodeId direciona IF' => in_array('condition', $nodeIds, true) && in_array('stop', $nodeIds, true),
            'histórico registra toda a cadeia' => count($logs) === 6,
        ];

        foreach ($checks as $label => $passed) {
        }
        self::assertNotContains(false, $checks, 'Falharam: ' . implode(', ', array_keys(array_filter($checks, static fn (bool $ok): bool => !$ok))));

        // As conferências acima lançam exceção se o comportamento do original não se mantiver.
        $this->addToAssertionCount(1);
    }
}
