<?php

declare(strict_types=1);

namespace Tests\Feature\Automations;

use App\Domain\Automations\AutomationEngine;
use App\Domain\Automations\AutomationEventBus;
use App\Domain\Automations\AutomationRepository;
use App\Support\LegacyDb;
use Tests\Support\CampaignFixtures;
use Tests\Support\TruncatesDatabase;
use Tests\TestCase;

/**
 * Porte de tests/automation_manual_pin_smoke.php do original.
 */
final class AutomationManualPinTest extends TestCase
{
    use CampaignFixtures;
    use TruncatesDatabase;

    public function testOriginalScenario(): void
    {
        $pdo = LegacyDb::connection();
        $pdo->exec("INSERT INTO users (id,email,password_hash,plan_code) VALUES (1,'owner@example.test','x','plus'),(2,'other@example.test','x','plus')");
        $pdo->exec("INSERT INTO clients (id,user_id,name) VALUES (10,1,'Cliente A'),(20,2,'Cliente B')");
        $this->legacyOrganizations();

        $workflow = [
            'schemaVersion' => 1,
            'nodes' => [[
                'id' => 'trigger', 'type' => 'trigger.community_member_left', 'name' => 'Membro saiu',
                'config' => ['monitor' => 'specific_community', 'target_id' => 'new@g.us'], 'position' => ['x' => 100, 'y' => 100], 'disabled' => false,
            ]],
            'edges' => [],
        ];
        $automationId = app(AutomationRepository::class)->create(10, 1, 'Teste de fixação', '', $workflow);
        $oldEvent = ['community_id' => 'old@g.us', 'participant_phone' => '5511999999999'];
        app(AutomationEventBus::class)->publish(10, 'community.member.left', $oldEvent, 'old-event-0001');
        $waitingId = app(AutomationRepository::class)->queueManualTest($automationId, 10, 1);
        $waiting = app(AutomationRepository::class)->executionOwned($waitingId, $automationId, 10, 1);
        self::assertTrue($waiting['status'] === 'waiting' && $waiting['event_id'] === null, 'O teste deve aguardar um evento novo.');
        self::assertTrue(app(AutomationEngine::class)->claimNext() === null, 'A execução em espera não deve ser processada sem evento.');
        self::assertTrue(app(AutomationRepository::class)->executionOwned($waitingId, $automationId, 20, 2) === false, 'Outro cliente não pode ler o teste.');
        app(AutomationEventBus::class)->publish(20, 'community.member.left', ['community_id' => 'new@g.us'], 'foreign-event-0001');
        self::assertTrue(app(AutomationRepository::class)->executionOwned($waitingId, $automationId, 10, 1)['status'] === 'waiting', 'Evento de outro cliente não deve liberar o teste.');
        app(AutomationEventBus::class)->publish(10, 'community.member.left', ['community_id' => 'other@g.us'], 'other-event-0001');
        self::assertTrue(app(AutomationRepository::class)->executionOwned($waitingId, $automationId, 10, 1)['status'] === 'waiting', 'Evento que não corresponde ao gatilho não deve liberar o teste.');

        $newEvent = ['community_id' => 'new@g.us', 'participant_phone' => '5511888888888'];
        app(AutomationEventBus::class)->publish(10, 'community.member.left', $newEvent, 'new-event-0001');
        $queued = app(AutomationRepository::class)->executionOwned($waitingId, $automationId, 10, 1);
        self::assertTrue($queued['status'] === 'queued', 'O evento novo deve liberar a execução manual.');
        self::assertTrue(json_decode((string) $queued['trigger_payload_json'], true)['community_id'] === 'new@g.us', 'O teste deve usar o evento novo.');
        $claimed = app(AutomationEngine::class)->claimNext();
        self::assertTrue(is_array($claimed) && (int) $claimed['id'] === $waitingId, 'A execução manual deve ser processada.');
        app(AutomationEngine::class)->run($claimed);
        $logs = app(AutomationRepository::class)->nodeExecutionsOwned($waitingId, 10, 1);
        self::assertTrue(json_decode((string) $logs[0]['output_json'], true)['community_id'] === 'new@g.us', 'A saída do gatilho deve corresponder ao evento novo.');

        $workflow['nodes'][0]['config']['_pinned_output'] = $newEvent;
        $workflow['nodes'][0]['config']['_pinned_output_items'] = [['json' => $newEvent]];
        self::assertTrue(app(AutomationRepository::class)->saveDraft($automationId, 10, 1, 'Teste de fixação', '', $workflow), 'O rascunho fixado deve ser salvo.');
        $pinnedId = app(AutomationRepository::class)->queueManualTest($automationId, 10, 1);
        $pinned = app(AutomationRepository::class)->executionOwned($pinnedId, $automationId, 10, 1);
        self::assertTrue($pinned['status'] === 'queued', 'O gatilho fixado deve iniciar sem novo evento.');
        $claimed = app(AutomationEngine::class)->claimNext();
        self::assertTrue(is_array($claimed) && (int) $claimed['id'] === $pinnedId, 'O teste fixado deve ser processado.');
        app(AutomationEngine::class)->run($claimed);
        $logs = app(AutomationRepository::class)->nodeExecutionsOwned($pinnedId, 10, 1);
        self::assertTrue(json_decode((string) $logs[0]['output_json'], true) === $newEvent, 'O teste deve reutilizar os dados fixados.');
        $pdo->exec('DELETE FROM automation_executions WHERE id = ' . $waitingId);
        $savedDraft = app(AutomationRepository::class)->findOwned($automationId, 10, 1);
        $savedWorkflow = json_decode((string) $savedDraft['draft_workflow_json'], true);
        self::assertTrue($savedWorkflow['nodes'][0]['config']['_pinned_output'] === $newEvent, 'Excluir o histórico não deve remover os dados fixados do rascunho.');

        app(AutomationRepository::class)->publish($automationId, 10, 1);
        $published = app(AutomationRepository::class)->findOwned($automationId, 10, 1);
        $publishedWorkflow = json_decode((string) $published['published_workflow_json'], true);
        self::assertTrue(!isset($publishedWorkflow['nodes'][0]['config']['_pinned_output']), 'Dados fixados não podem entrar no fluxo publicado.');
        self::assertTrue(isset($workflow['nodes'][0]['config']['_pinned_output']), 'A publicação não deve remover os dados do rascunho.');
        unset($workflow['nodes'][0]['config']['_pinned_output'], $workflow['nodes'][0]['config']['_pinned_output_items']);
        self::assertTrue(app(AutomationRepository::class)->saveDraft($automationId, 10, 1, 'Teste de fixação', '', $workflow), 'Deve ser possível desafixar.');
        $unPinnedId = app(AutomationRepository::class)->queueManualTest($automationId, 10, 1);
        self::assertTrue(app(AutomationRepository::class)->executionOwned($unPinnedId, $automationId, 10, 1)['status'] === 'waiting', 'Depois de desafixar, o teste deve voltar a aguardar.');
        $nodeWaitId = app(AutomationRepository::class)->queueNodeTest($automationId, 10, 1, 'trigger');
        self::assertTrue(app(AutomationRepository::class)->executionOwned($nodeWaitId, $automationId, 10, 1)['status'] === 'waiting', 'O teste de etapa também deve aguardar um evento novo.');
        $latestEvent = ['community_id' => 'new@g.us', 'participant_phone' => '5511777777777'];
        app(AutomationEventBus::class)->publish(10, 'community.member.left', $latestEvent, 'latest-event-0001');
        self::assertTrue(app(AutomationRepository::class)->executionOwned($unPinnedId, $automationId, 10, 1)['status'] === 'queued', 'O teste desafixado deve ser liberado pelo evento novo.');
        self::assertTrue(app(AutomationRepository::class)->executionOwned($nodeWaitId, $automationId, 10, 1)['status'] === 'queued', 'O teste de etapa deve ser liberado pelo evento novo.');
        $production = $pdo->query("SELECT workflow_json, trigger_payload_json FROM automation_executions WHERE automation_id = $automationId AND execution_mode = 'production' ORDER BY id DESC LIMIT 1")->fetch();
        self::assertTrue(is_array($production), 'O fluxo ativo deve continuar recebendo o evento real.');
        self::assertTrue(json_decode((string) $production['trigger_payload_json'], true)['participant_phone'] === '5511777777777', 'Produção deve utilizar dados reais.');
        self::assertTrue(!isset(json_decode((string) $production['workflow_json'], true)['nodes'][0]['config']['_pinned_output']), 'Produção não pode conter dados fixados.');

        // Original: AUTOMATION_MANUAL_PIN_SMOKE=PASS

        // As conferências acima lançam exceção se o comportamento do original não se mantiver.
        $this->addToAssertionCount(1);
    }
}
