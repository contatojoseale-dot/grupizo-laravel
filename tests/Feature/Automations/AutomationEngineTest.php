<?php

declare(strict_types=1);

namespace Tests\Feature\Automations;

use App\Domain\Automations\AutomationCatalog;
use App\Domain\Automations\AutomationEngine;
use App\Domain\Automations\AutomationEventBus;
use App\Domain\Automations\AutomationRepository;
use App\Domain\Automations\AutomationSchedule;
use App\Domain\Automations\AutomationWebhook;
use App\Domain\Automations\AutomationWorkflow;
use App\Support\LegacyDb;
use DateTimeImmutable;
use DateTimeZone;
use LogicException;
use PDO;
use Tests\Support\CampaignFixtures;
use Tests\Support\TruncatesDatabase;
use Tests\TestCase;

/**
 * Porte de tests/automation_engine_smoke.php do original.
 */
final class AutomationEngineTest extends TestCase
{
    use CampaignFixtures;
    use TruncatesDatabase;

    public function testOriginalScenario(): void
    {
        /** Smoke test do motor persistente num SQLite em memória, sem tocar no banco real. */


        $pdo = LegacyDb::connection();
        $pdo->exec("INSERT INTO users (id,email,password_hash,plan_code) VALUES (1,'owner@example.test','x','plus'),(2,'other@example.test','x','plus')");
        $pdo->exec("INSERT INTO clients (id,user_id,name) VALUES (10,1,'Cliente A'),(20,2,'Cliente B')");
        $this->legacyOrganizations();

        $blank = app(AutomationCatalog::class)->templates()['blank']['workflow'];
        $automationId = app(AutomationRepository::class)->create(10, 1, 'Teste manual', 'Fila idempotente', $blank);
        $version = app(AutomationRepository::class)->publish($automationId, 10, 1);
        $queued = app(AutomationEventBus::class)->publishManual($automationId, 10, 1, ['source' => 'smoke']);
        $claimed = app(AutomationEngine::class)->claimNext();
        if (is_array($claimed)) {
            app(AutomationEngine::class)->run($claimed);
        }
        $status = $pdo->query('SELECT status FROM automation_executions WHERE automation_id = ' . $automationId)->fetchColumn();

        $waitWorkflow = [
            'schemaVersion' => 1,
            'nodes' => [
                ['id' => 'trigger_1', 'type' => 'trigger.manual', 'name' => 'Manual', 'config' => []],
                ['id' => 'wait_1', 'type' => 'logic.wait', 'name' => 'Esperar', 'config' => ['seconds' => 60]],
                ['id' => 'stop_1', 'type' => 'logic.stop', 'name' => 'Encerrar', 'config' => ['reason' => 'Fim']],
            ],
            'edges' => [
                ['source' => 'trigger_1', 'target' => 'wait_1', 'branch' => 'default'],
                ['source' => 'wait_1', 'target' => 'stop_1', 'branch' => 'default'],
            ],
        ];
        $waitAutomationId = app(AutomationRepository::class)->create(10, 1, 'Teste de espera', '', $waitWorkflow);
        app(AutomationRepository::class)->publish($waitAutomationId, 10, 1);
        app(AutomationEventBus::class)->publishManual($waitAutomationId, 10, 1);
        $waitClaim = app(AutomationEngine::class)->claimNext();
        if (is_array($waitClaim)) {
            app(AutomationEngine::class)->run($waitClaim);
        }
        $waitingStatus = $pdo->query('SELECT status FROM automation_executions WHERE automation_id = ' . $waitAutomationId)->fetchColumn();
        $pdo->exec("UPDATE automation_waits SET resume_at = '2000-01-01 00:00:00'");
        $resumed = app(AutomationEngine::class)->resumeDueWaits();
        $resumedClaim = app(AutomationEngine::class)->claimNext();
        if (is_array($resumedClaim)) {
            app(AutomationEngine::class)->run($resumedClaim);
        }
        $resumedStatus = $pdo->query('SELECT status FROM automation_executions WHERE automation_id = ' . $waitAutomationId)->fetchColumn();

        // Confirma que IF e Switch não são apenas elementos visuais: o worker deve
        // seguir exclusivamente a saída correspondente ao valor configurado.
        $ifWorkflow = [
            'schemaVersion' => 1,
            'nodes' => [
                ['id' => 'trigger_if', 'type' => 'trigger.manual', 'name' => 'Manual', 'config' => []],
                ['id' => 'if_1', 'type' => 'logic.if', 'name' => 'Maior que', 'config' => ['left' => 5, 'operator' => 'greater', 'right' => 3]],
                ['id' => 'if_true', 'type' => 'logic.stop', 'name' => 'Rota sim', 'config' => ['reason' => 'Sim']],
                ['id' => 'if_false', 'type' => 'logic.stop', 'name' => 'Rota não', 'config' => ['reason' => 'Não']],
            ],
            'edges' => [
                ['source' => 'trigger_if', 'target' => 'if_1', 'branch' => 'default'],
                ['source' => 'if_1', 'target' => 'if_true', 'branch' => 'true'],
                ['source' => 'if_1', 'target' => 'if_false', 'branch' => 'false'],
            ],
        ];
        $ifAutomationId = app(AutomationRepository::class)->create(10, 1, 'Teste IF', '', $ifWorkflow);
        app(AutomationRepository::class)->publish($ifAutomationId, 10, 1);
        app(AutomationEventBus::class)->publishManual($ifAutomationId, 10, 1);
        $ifClaim = app(AutomationEngine::class)->claimNext();
        if (is_array($ifClaim)) {
            app(AutomationEngine::class)->run($ifClaim);
        }
        $ifExecuted = $pdo->query("SELECT node_id FROM automation_node_executions WHERE status <> 'skipped' AND execution_id = (SELECT id FROM automation_executions WHERE automation_id = " . $ifAutomationId . ' LIMIT 1) ORDER BY id')->fetchAll(PDO::FETCH_COLUMN);
        $ifRouted = in_array('if_true', $ifExecuted, true) && !in_array('if_false', $ifExecuted, true);

        $switchWorkflow = [
            'schemaVersion' => 1,
            'nodes' => [
                ['id' => 'trigger_switch', 'type' => 'trigger.manual', 'name' => 'Manual', 'config' => []],
                ['id' => 'switch_1', 'type' => 'logic.switch', 'name' => 'Escolher caminho', 'config' => ['value' => 'VIP', 'cases' => [['operator' => 'equals', 'value' => 'VIP']]]],
                ['id' => 'switch_vip', 'type' => 'logic.stop', 'name' => 'VIP', 'config' => ['reason' => 'VIP']],
                ['id' => 'switch_default', 'type' => 'logic.stop', 'name' => 'Padrão', 'config' => ['reason' => 'Padrão']],
            ],
            'edges' => [
                ['source' => 'trigger_switch', 'target' => 'switch_1', 'branch' => 'default'],
                ['source' => 'switch_1', 'target' => 'switch_vip', 'branch' => 'case_1'],
                ['source' => 'switch_1', 'target' => 'switch_default', 'branch' => 'default'],
            ],
        ];
        $switchAutomationId = app(AutomationRepository::class)->create(10, 1, 'Teste Switch', '', $switchWorkflow);
        app(AutomationRepository::class)->publish($switchAutomationId, 10, 1);
        app(AutomationEventBus::class)->publishManual($switchAutomationId, 10, 1);
        $switchClaim = app(AutomationEngine::class)->claimNext();
        if (is_array($switchClaim)) {
            app(AutomationEngine::class)->run($switchClaim);
        }
        $switchExecuted = $pdo->query("SELECT node_id FROM automation_node_executions WHERE status <> 'skipped' AND execution_id = (SELECT id FROM automation_executions WHERE automation_id = " . $switchAutomationId . ' LIMIT 1) ORDER BY id')->fetchAll(PDO::FETCH_COLUMN);
        $switchRouted = in_array('switch_vip', $switchExecuted, true) && !in_array('switch_default', $switchExecuted, true);

        // O mesmo evento externo não pode criar duas execuções quando o produtor
        // repete a entrega após timeout.
        $eventWorkflow = [
            'schemaVersion' => 1,
            'nodes' => [
                ['id' => 'trigger_event', 'type' => 'trigger.whatsapp_message_received', 'name' => 'Mensagem recebida', 'config' => ['origin' => 'all', 'ignore_self' => true]],
                ['id' => 'stop_event', 'type' => 'logic.stop', 'name' => 'Encerrar', 'config' => ['reason' => 'Fim']],
            ],
            'edges' => [['source' => 'trigger_event', 'target' => 'stop_event', 'branch' => 'default']],
        ];
        $eventAutomationId = app(AutomationRepository::class)->create(10, 1, 'Evento idempotente', '', $eventWorkflow);
        app(AutomationRepository::class)->publish($eventAutomationId, 10, 1);
        $eventPayload = ['connection_id' => 'connection-test', 'participant_phone' => '5511999999999', 'origin' => 'private', 'from_me' => false];
        $firstEventQueued = app(AutomationEventBus::class)->publish(10, 'whatsapp.message.received', $eventPayload, 'wa-message:idempotency-test');
        $duplicateEventQueued = app(AutomationEventBus::class)->publish(10, 'whatsapp.message.received', $eventPayload, 'wa-message:idempotency-test');
        $eventExecutionCount = (int) $pdo->query('SELECT COUNT(*) FROM automation_executions WHERE automation_id = ' . $eventAutomationId)->fetchColumn();
        $eventClaim = app(AutomationEngine::class)->claimNext();
        if (is_array($eventClaim)) {
            app(AutomationEngine::class)->run($eventClaim);
        }

        // Os gatilhos de entrada e saída podem limitar o monitoramento a todas as
        // Comunidades vinculadas a uma campanha, sem reagir a outra campanha da mesma
        // conexão.
        $pdo->exec("INSERT INTO whatsapp_accounts (id,client_id,connection_id,display_name,phone_number,connection_status) VALUES (100,10,'connection-campaign','WhatsApp QA','5511999999999','connected')");
        $pdo->exec("INSERT INTO campaigns (id,client_id,whatsapp_account_id,name,message_text,status,structure_type) VALUES (501,10,100,'Campanha monitorada','Teste','active','community'),(502,10,100,'Outra campanha','Teste','active','community')");
        $pdo->exec("INSERT INTO campaign_community_instances (id,campaign_id,community_jid,community_sequence,community_name,status) VALUES (601,501,'120363000000000001@g.us',1,'Comunidade monitorada','active'),(602,502,'120363000000000002@g.us',1,'Outra Comunidade','active')");

        $campaignTriggerWorkflow = static function (string $triggerType, int $campaignId): array {
            return [
                'schemaVersion' => 1,
                'nodes' => [
                    ['id' => 'trigger_campaign', 'type' => $triggerType, 'name' => 'Monitorar campanha', 'config' => ['account_id' => 100, 'monitor' => 'specific_campaign', 'campaign_id' => $campaignId]],
                    ['id' => 'stop_campaign', 'type' => 'logic.stop', 'name' => 'Encerrar', 'config' => ['reason' => 'Fim']],
                ],
                'edges' => [['source' => 'trigger_campaign', 'target' => 'stop_campaign', 'branch' => 'default']],
            ];
        };
        $joinedCampaignAutomationId = app(AutomationRepository::class)->create(10, 1, 'Entrada na campanha', '', $campaignTriggerWorkflow('trigger.community_member_joined', 501));
        app(AutomationRepository::class)->publish($joinedCampaignAutomationId, 10, 1);
        $leftCampaignAutomationId = app(AutomationRepository::class)->create(10, 1, 'Saída da campanha', '', $campaignTriggerWorkflow('trigger.community_member_left', 501));
        app(AutomationRepository::class)->publish($leftCampaignAutomationId, 10, 1);

        $monitoredCampaignPayload = [
            'connection_id' => 'connection-campaign',
            'community_id' => '120363000000000001@g.us',
            'group_id' => '120363000000000011@g.us',
            'participant_phone' => '5511988887777',
        ];
        $otherCampaignPayload = $monitoredCampaignPayload;
        $otherCampaignPayload['community_id'] = '120363000000000002@g.us';
        $campaignJoinedQueued = app(AutomationEventBus::class)->publish(10, 'community.member.joined', $monitoredCampaignPayload, 'campaign-joined-match');
        $otherCampaignJoinedQueued = app(AutomationEventBus::class)->publish(10, 'community.member.joined', $otherCampaignPayload, 'campaign-joined-other');
        $campaignLeftQueued = app(AutomationEventBus::class)->publish(10, 'community.member.left', $monitoredCampaignPayload, 'campaign-left-match');
        $otherCampaignLeftQueued = app(AutomationEventBus::class)->publish(10, 'community.member.left', $otherCampaignPayload, 'campaign-left-other');
        $campaignJoinedExecutionCount = (int) $pdo->query('SELECT COUNT(*) FROM automation_executions WHERE automation_id = ' . $joinedCampaignAutomationId)->fetchColumn();
        $campaignLeftExecutionCount = (int) $pdo->query('SELECT COUNT(*) FROM automation_executions WHERE automation_id = ' . $leftCampaignAutomationId)->fetchColumn();
        for ($campaignExecution = 0; $campaignExecution < 2; $campaignExecution++) {
            $campaignClaim = app(AutomationEngine::class)->claimNext();
            if (is_array($campaignClaim)) {
                app(AutomationEngine::class)->run($campaignClaim);
            }
        }

        $campaignWithoutSelectionRejected = false;
        try {
            app(AutomationWorkflow::class)->normalize($campaignTriggerWorkflow('trigger.community_member_joined', 0), true);
        } catch (LogicException) {
            $campaignWithoutSelectionRejected = true;
        }

        // Mesmo com Retry on fail habilitado, um envio WhatsApp com resultado ambíguo
        // não é executado automaticamente uma segunda vez.
        $unsafeRetryWorkflow = [
            'schemaVersion' => 1,
            'nodes' => [
                ['id' => 'trigger_retry', 'type' => 'trigger.manual', 'name' => 'Manual', 'config' => []],
                [
                    'id' => 'send_retry',
                    'type' => 'whatsapp.send',
                    'name' => 'Enviar mensagem',
                    'config' => ['account_id' => 0, 'recipient' => '5511999999999', 'message_type' => 'text', 'message' => 'Teste'],
                    'settings' => ['retryOnFail' => true, 'maxAttempts' => 3, 'retryDelaySeconds' => 1, 'continueOnError' => false],
                ],
            ],
            'edges' => [['source' => 'trigger_retry', 'target' => 'send_retry', 'branch' => 'default']],
        ];
        $unsafeRetryAutomationId = app(AutomationRepository::class)->create(10, 1, 'Envio sem repetição ambígua', '', $unsafeRetryWorkflow);
        app(AutomationRepository::class)->publish($unsafeRetryAutomationId, 10, 1);
        app(AutomationEventBus::class)->publishManual($unsafeRetryAutomationId, 10, 1);
        $unsafeRetryClaim = app(AutomationEngine::class)->claimNext();
        if (is_array($unsafeRetryClaim)) {
            app(AutomationEngine::class)->run($unsafeRetryClaim);
        }
        $unsafeRetryStatus = (string) $pdo->query('SELECT status FROM automation_executions WHERE automation_id = ' . $unsafeRetryAutomationId . ' ORDER BY id DESC LIMIT 1')->fetchColumn();
        $unsafeRetryAttempts = (int) $pdo->query("SELECT COUNT(*) FROM automation_node_executions WHERE execution_id = (SELECT id FROM automation_executions WHERE automation_id = " . $unsafeRetryAutomationId . " ORDER BY id DESC LIMIT 1) AND node_id = 'send_retry'")->fetchColumn();

        $foreign = app(AutomationRepository::class)->findOwned($automationId, 20, 2);
        $cycleRejected = false;
        try {
            // O rascunho pode ficar incompleto/cíclico durante a edição livre;
            // a publicação é a barreira que rejeita ciclos.
            app(AutomationWorkflow::class)->normalize([
                'nodes' => [
                    ['id' => 'trigger_1', 'type' => 'trigger.manual', 'name' => 'Manual', 'config' => []],
                    ['id' => 'node_1', 'type' => 'logic.stop', 'name' => 'A', 'config' => []],
                    ['id' => 'node_2', 'type' => 'logic.stop', 'name' => 'B', 'config' => []],
                ],
                'edges' => [
                    ['source' => 'trigger_1', 'target' => 'node_1', 'branch' => 'default'],
                    ['source' => 'node_1', 'target' => 'node_2', 'branch' => 'default'],
                    ['source' => 'node_2', 'target' => 'node_1', 'branch' => 'default'],
                ],
            ], true);
        } catch (LogicException) {
            $cycleRejected = true;
        }
        $scheduleMatches = app(AutomationSchedule::class)->matches('*/5 9-17 * * 1-5', new DateTimeImmutable('2026-08-26 10:15:00', new DateTimeZone('America/Sao_Paulo')))
            && !app(AutomationSchedule::class)->matches('*/5 9-17 * * 1-5', new DateTimeImmutable('2026-08-26 10:16:00', new DateTimeZone('America/Sao_Paulo')));
        $webhookToken = app(AutomationWebhook::class)->token($automationId);
        $webhookVerified = app(AutomationWebhook::class)->verify($automationId, $webhookToken) && !app(AutomationWebhook::class)->verify($automationId + 1, $webhookToken);

        $passed = $version === 1
            && $queued === 1
            && $status === 'succeeded'
            && $waitingStatus === 'waiting'
            && $resumed === 1
            && $resumedStatus === 'succeeded'
            && $foreign === false
            && $cycleRejected
            && $scheduleMatches
            && $webhookVerified
            && $ifRouted
            && $switchRouted
            && $firstEventQueued === 1
            && $duplicateEventQueued === 0
            && $eventExecutionCount === 1
            && $campaignJoinedQueued === 1
            && $otherCampaignJoinedQueued === 0
            && $campaignLeftQueued === 1
            && $otherCampaignLeftQueued === 0
            && $campaignJoinedExecutionCount === 1
            && $campaignLeftExecutionCount === 1
            && $campaignWithoutSelectionRejected
            && $unsafeRetryStatus === 'failed'
            && $unsafeRetryAttempts === 1;


        self::assertTrue($passed);

        // As conferências acima lançam exceção se o comportamento do original não se mantiver.
        $this->addToAssertionCount(1);
    }
}
