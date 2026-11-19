<?php

declare(strict_types=1);

namespace App\Domain\Automations;

use App\Domain\Automations\Execution\AutomationExecutionStore;
use App\Support\LegacyDb;
use InvalidArgumentException;
use LogicException;
use Throwable;

/**
 * Barramento transacional de eventos internos.
 *
 * Publicadores não conhecem o executor: apenas registram um evento idempotente.
 * Cada automação ativa recebe uma execução com snapshot da versão publicada.
 */
final class AutomationEventBus
{
    /** @param array<string,mixed> $payload */
    public function publish(int $clientId, string $eventType, array $payload, string $eventId, ?string $correlationId = null, ?int $onlyAutomationId = null): int
    {
        if (preg_match('/^[a-z][a-z0-9._-]{1,79}$/', $eventType) !== 1 || preg_match('/^[A-Za-z0-9:._-]{8,96}$/', $eventId) !== 1) {
            throw new InvalidArgumentException('Evento de automação inválido.');
        }
        $payloadJson = app(AutomationRepository::class)->json($this->redact($payload));
        if (strlen($payloadJson) > 131_072) {
            throw new LogicException('O evento excedeu o tamanho permitido.');
        }

        $pdo = LegacyDb::connection();
        LegacyDb::begin();
        try {
            $insertSql = match (LegacyDb::driver()) {
                'pgsql' => 'INSERT INTO automation_events (client_id, event_id, event_type, payload_json, correlation_id) VALUES (:client_id, :event_id, :event_type, :payload, :correlation_id) ON CONFLICT (client_id, event_id) DO NOTHING',
                default => 'INSERT OR IGNORE INTO automation_events (client_id, event_id, event_type, payload_json, correlation_id) VALUES (:client_id, :event_id, :event_type, :payload, :correlation_id)',
            };
            $insert = $pdo->prepare($insertSql);
            $insert->execute(['client_id' => $clientId, 'event_id' => $eventId, 'event_type' => $eventType, 'payload' => $payloadJson, 'correlation_id' => $correlationId]);
            if ($insert->rowCount() !== 1) {
                LegacyDb::commit();
                return 0;
            }
            $databaseEventId = (int) LegacyDb::lastInsertId($pdo);
            $automationSql =
                "SELECT id, client_id, published_version, published_workflow_json FROM automations "
                . "WHERE client_id = :client_id AND status = 'active' AND trigger_type = :event_type AND published_workflow_json IS NOT NULL";
            $automationParameters = ['client_id' => $clientId, 'event_type' => $eventType];
            if ($onlyAutomationId !== null) {
                $automationSql .= ' AND id = :automation_id';
                $automationParameters['automation_id'] = $onlyAutomationId;
            }
            $automations = $pdo->prepare($automationSql);
            $automations->execute($automationParameters);
            $queued = 0;
            $now = gmdate('Y-m-d H:i:s');
            foreach ($automations->fetchAll() as $automation) {
                $workflow = app(AutomationWorkflow::class)->decode((string) $automation['published_workflow_json'], true);
                $trigger = app(AutomationWorkflow::class)->trigger($workflow);
                if (!$this->triggerMatchesEvent($trigger, $payload, $clientId)) {
                    continue;
                }
                $context = ['event' => $payload, 'trigger' => $payload, 'contact' => [], 'variables' => [], 'steps' => [], '_runtime' => ['mode' => 'production']];
                $statement = $pdo->prepare(
                    'INSERT INTO automation_executions (automation_id, client_id, event_id, workflow_version, workflow_json, status, execution_mode, trigger_type, trigger_payload_json, context_json, current_node_id, available_at) '
                    . 'VALUES (:automation_id, :client_id, :event_id, :version, :workflow, :status, :execution_mode, :trigger_type, :payload, :context, :node_id, :available_at)'
                );
                $statement->execute([
                    'automation_id' => $automation['id'], 'client_id' => $clientId, 'event_id' => $databaseEventId,
                    'version' => $automation['published_version'], 'workflow' => $automation['published_workflow_json'], 'status' => 'queued',
                    'execution_mode' => 'production',
                    'trigger_type' => $eventType, 'payload' => $payloadJson, 'context' => app(AutomationRepository::class)->json($context),
                    'node_id' => $trigger['id'], 'available_at' => $now,
                ]);
                app(AutomationExecutionStore::class)->queued((int) LegacyDb::lastInsertId($pdo));
                $queued++;
            }
            // Testes manuais aguardando usam o snapshot do rascunho e somente
            // este evento recém-publicado. Não consultamos o histórico.
            $waitingSql = "SELECT id, workflow_json, context_json FROM automation_executions WHERE client_id = :client_id "
                . "AND trigger_type = :event_type AND execution_mode IN ('manual', 'node_test') "
                . "AND status = 'waiting' AND event_id IS NULL";
            $waitingParameters = ['client_id' => $clientId, 'event_type' => $eventType];
            if ($onlyAutomationId !== null) {
                $waitingSql .= ' AND automation_id = :automation_id';
                $waitingParameters['automation_id'] = $onlyAutomationId;
            }
            $waiting = $pdo->prepare($waitingSql);
            $waiting->execute($waitingParameters);
            $resume = $pdo->prepare(
                "UPDATE automation_executions SET event_id = :event_id, trigger_payload_json = :payload, "
                . "context_json = :context, status = 'queued', available_at = :available_at, updated_at = :updated_at "
                . "WHERE id = :id AND client_id = :client_id AND status = 'waiting' AND event_id IS NULL"
            );
            $capture = $pdo->prepare(
                'INSERT INTO automation_events (client_id, event_id, event_type, payload_json, correlation_id) '
                . 'VALUES (:client_id, :event_id, :event_type, :payload, :correlation_id)'
            );
            foreach ($waiting->fetchAll() as $manualTest) {
                $workflow = app(AutomationWorkflow::class)->decode((string) $manualTest['workflow_json'], true);
                if (!$this->triggerMatchesEvent(app(AutomationWorkflow::class)->trigger($workflow), $payload, $clientId)) {
                    continue;
                }
                $context = json_decode((string) $manualTest['context_json'], true);
                if (!is_array($context)) {
                    $context = [];
                }
                $context['event'] = $payload;
                $context['trigger'] = $payload;
                unset($context['_runtime']['await_trigger']);
                $capture->execute([
                    'client_id' => $clientId,
                    'event_id' => 'manual-capture:' . bin2hex(random_bytes(16)),
                    'event_type' => $eventType,
                    'payload' => $payloadJson,
                    'correlation_id' => $eventId,
                ]);
                $capturedEventId = (int) LegacyDb::lastInsertId($pdo);
                $resume->execute([
                    'event_id' => $capturedEventId, 'payload' => $payloadJson,
                    'context' => app(AutomationRepository::class)->json($context), 'available_at' => $now, 'updated_at' => $now,
                    'id' => (int) $manualTest['id'], 'client_id' => $clientId,
                ]);
                if ($resume->rowCount() === 1) {
                    app(AutomationExecutionStore::class)->queued((int) $manualTest['id']);
                }
            }
            LegacyDb::commit();
            return $queued;
        } catch (Throwable $exception) {
            if ($pdo->inTransaction()) {
                LegacyDb::rollBack();
            }
            throw $exception;
        }
    }

    /** @param array<string,mixed> $payload */
    public function publishManual(int $automationId, int $clientId, int $userId, array $payload = []): int
    {
        app(AutomationRepository::class)->queueManualTest($automationId, $clientId, $userId, $payload);
        return 1;
    }

    public function clientIdForConnection(string $connectionId): ?int
    {
        if (preg_match('/^[A-Za-z0-9_-]{1,64}$/', $connectionId) !== 1) {
            return null;
        }
        $statement = LegacyDb::connection()->prepare('SELECT client_id FROM whatsapp_accounts WHERE connection_id = :connection_id LIMIT 1');
        $statement->execute(['connection_id' => $connectionId]);
        $clientId = $statement->fetchColumn();
        return $clientId === false ? null : (int) $clientId;
    }

    /**
     * @param array<string,mixed> $trigger
     * @param array<mixed> $payload
     */
    private function triggerMatchesEvent(array $trigger, array $payload, int $clientId): bool
    {
        $config = is_array($trigger['config'] ?? null) ? $trigger['config'] : [];
        $connectionId = (string) ($payload['connection_id'] ?? '');
        $accountId = (int) ($config['account_id'] ?? 0);
        if ($accountId > 0) {
            $statement = LegacyDb::connection()->prepare('SELECT 1 FROM whatsapp_accounts WHERE id = :id AND connection_id = :connection_id LIMIT 1');
            $statement->execute(['id' => $accountId, 'connection_id' => $connectionId]);
            if ($statement->fetchColumn() === false) {
                return false;
            }
        }
        if (($trigger['type'] ?? '') === 'trigger.whatsapp_message_received') {
            $origin = (string) ($config['origin'] ?? 'all');
            if (($config['ignore_self'] ?? true) === true && ($payload['from_me'] ?? false) === true) {
                return false;
            }
            return $origin === 'all' || hash_equals($origin, (string) ($payload['origin'] ?? ''));
        }
        if (in_array((string) ($trigger['type'] ?? ''), ['trigger.community_member_joined', 'trigger.community_member_left'], true)) {
            if (!isset($config['monitor']) && !isset($config['target_id'])) {
                return true;
            }
            return match ((string) ($config['monitor'] ?? 'specific_community')) {
                'all_groups' => isset($payload['group_id']),
                'all_communities' => isset($payload['community_id']),
                'specific_group' => hash_equals((string) ($config['target_id'] ?? ''), (string) ($payload['group_id'] ?? '')),
                'specific_campaign' => $this->campaignContainsEventTarget(
                    $clientId,
                    (int) ($config['campaign_id'] ?? 0),
                    $connectionId,
                    (string) ($payload['community_id'] ?? ''),
                    (string) ($payload['group_id'] ?? ''),
                ),
                default => hash_equals((string) ($config['target_id'] ?? ''), (string) ($payload['community_id'] ?? '')),
            };
        }
        return true;
    }

    private function campaignContainsEventTarget(
        int $clientId,
        int $campaignId,
        string $connectionId,
        string $communityId,
        string $groupId,
    ): bool {
        if ($clientId < 1 || $campaignId < 1 || $connectionId === '' || ($communityId === '' && $groupId === '')) {
            return false;
        }
        $statement = LegacyDb::connection()->prepare(
            'SELECT 1 FROM campaigns '
            . 'INNER JOIN whatsapp_accounts ON whatsapp_accounts.id = campaigns.whatsapp_account_id '
            . 'WHERE campaigns.id = :campaign_id AND campaigns.client_id = :client_id '
            . 'AND whatsapp_accounts.connection_id = :connection_id AND ('
            . "EXISTS (SELECT 1 FROM campaign_community_instances WHERE campaign_id = campaigns.id AND community_jid = :community_id AND status IN ('active', 'full')) "
            . "OR EXISTS (SELECT 1 FROM campaign_group_instances WHERE campaign_id = campaigns.id AND group_jid = :group_id AND status IN ('active', 'full'))"
            . ') LIMIT 1'
        );
        $statement->execute([
            'campaign_id' => $campaignId,
            'client_id' => $clientId,
            'connection_id' => $connectionId,
            'community_id' => $communityId,
            'group_id' => $groupId,
        ]);
        return $statement->fetchColumn() !== false;
    }

    /** @param mixed $value @return mixed */
    public function redact(mixed $value, ?string $key = null): mixed
    {
        $sensitive = $key !== null && preg_match('/(?:authorization|token|api[_-]?key|password|secret|cookie)/i', $key) === 1;
        if ($sensitive) {
            return '[protegido]';
        }
        if (!is_array($value)) {
            return is_string($value) && strlen($value) > 32_000 ? mb_substr($value, 0, 32_000) : $value;
        }
        $redacted = [];
        foreach ($value as $childKey => $child) {
            $redacted[$childKey] = $this->redact($child, is_string($childKey) ? $childKey : null);
        }
        return $redacted;
    }
}
