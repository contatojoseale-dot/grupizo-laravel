<?php

declare(strict_types=1);

namespace App\Domain\Automations;

use App\Domain\Automations\Execution\AutomationExecutionStore;
use App\Domain\Clients\ClientService;
use App\Support\LegacyDb;
use DateTimeImmutable;
use DateTimeZone;
use JsonException;
use LogicException;
use PDO;
use Throwable;

/** Persistência do editor, publicações, fila e logs de Automações. */
final class AutomationRepository
{
    /** @return list<array<string,mixed>> */
    public function allForClient(
        int $clientId,
        int $userId,
        string $search = '',
        string $status = '',
        ?int $folderId = null,
        string $sort = 'updated'
    ): array {
        $this->assertClientOwned($clientId, $userId);
        [$where, $parameters, $orderBy] = $this->listQueryParts($clientId, $search, $status, $folderId, $sort);
        $statement = LegacyDb::connection()->prepare(
            $this->listSelectSql()
            . 'WHERE ' . implode(' AND ', $where) . ' ORDER BY ' . $orderBy
        );
        $statement->execute($parameters);
        return $statement->fetchAll();
    }

    /**
     * @return array{items:list<array<string,mixed>>,total:int,page:int,pages:int,per_page:int}
     */
    public function paginateForClient(
        int $clientId,
        int $userId,
        string $search = '',
        string $status = '',
        ?int $folderId = null,
        string $sort = 'updated',
        int $page = 1,
        int $perPage = 10
    ): array {
        $this->assertClientOwned($clientId, $userId);
        $perPage = max(1, min(100, $perPage));
        $page = max(1, $page);
        [$where, $parameters, $orderBy] = $this->listQueryParts($clientId, $search, $status, $folderId, $sort);
        $whereSql = implode(' AND ', $where);

        $count = LegacyDb::connection()->prepare('SELECT COUNT(*) FROM automations WHERE ' . $whereSql);
        $count->execute($parameters);
        $total = (int) ($count->fetchColumn() ?: 0);
        $pages = max(1, (int) ceil($total / $perPage));
        $page = min($page, $pages);
        $offset = ($page - 1) * $perPage;

        $statement = LegacyDb::connection()->prepare(
            $this->listSelectSql()
            . 'WHERE ' . $whereSql . ' ORDER BY ' . $orderBy
            . ' LIMIT ' . $perPage . ' OFFSET ' . $offset
        );
        $statement->execute($parameters);

        return [
            'items' => $statement->fetchAll(),
            'total' => $total,
            'page' => $page,
            'pages' => $pages,
            'per_page' => $perPage,
        ];
    }

    /** @return array<string,mixed> */
    public function summaryForClient(int $clientId, int $userId, string $plan): array
    {
        $this->assertClientOwned($clientId, $userId);
        $statement = LegacyDb::connection()->prepare(
            'SELECT COUNT(*) AS total, '
            . "SUM(CASE WHEN status = 'active' THEN 1 ELSE 0 END) AS active_count, "
            . "SUM(CASE WHEN status = 'error' THEN 1 ELSE 0 END) AS error_count "
            . 'FROM automations WHERE client_id = :client_id'
        );
        $statement->execute(['client_id' => $clientId]);
        $row = $statement->fetch() ?: [];
        $period = gmdate('Y-m');
        $usage = LegacyDb::connection()->prepare('SELECT used_operations FROM automation_usage WHERE client_id = :client_id AND billing_period = :period');
        $usage->execute(['client_id' => $clientId, 'period' => $period]);
        $periodStart = gmdate('Y-m-01 00:00:00');
        $periodEnd = gmdate('Y-m-01 00:00:00', strtotime('+1 month', strtotime($periodStart)));
        $executions = LegacyDb::connection()->prepare(
            'SELECT COUNT(*) AS execution_count, '
            . "SUM(CASE WHEN status = 'failed' THEN 1 ELSE 0 END) AS failed_count, "
            . "SUM(CASE WHEN status = 'succeeded' THEN 1 ELSE 0 END) AS succeeded_count, "
            . 'AVG(duration_ms) AS average_duration_ms '
            . 'FROM automation_executions WHERE client_id = :client_id '
            . 'AND created_at >= :period_start AND created_at < :period_end'
        );
        $executions->execute(['client_id' => $clientId, 'period_start' => $periodStart, 'period_end' => $periodEnd]);
        $executionRow = $executions->fetch() ?: [];
        $executionCount = (int) ($executionRow['execution_count'] ?? 0);
        $failedCount = (int) ($executionRow['failed_count'] ?? 0);
        $used = (int) ($usage->fetchColumn() ?: 0);
        return [
            'total' => (int) ($row['total'] ?? 0),
            'active' => (int) ($row['active_count'] ?? 0),
            'errors' => (int) ($row['error_count'] ?? 0),
            'used' => $used,
            // Commercial quotas are retired: operations are unlimited (domain safety limits still apply).
            'limit' => null,
            'remaining' => null,
            'period' => $period,
            'executions' => $executionCount,
            'failed_executions' => $failedCount,
            'succeeded_executions' => (int) ($executionRow['succeeded_count'] ?? 0),
            'failure_rate' => $executionCount > 0 ? round(($failedCount / $executionCount) * 100, 1) : 0.0,
            'average_duration_ms' => (int) round((float) ($executionRow['average_duration_ms'] ?? 0)),
        ];
    }

    /** @return array<string,mixed>|false */
    public function findOwned(int $automationId, int $clientId, int $userId): array|false
    {
        $statement = LegacyDb::connection()->prepare(
            'SELECT automations.* FROM automations INNER JOIN clients ON clients.id = automations.client_id '
            . 'WHERE automations.id = :automation_id AND automations.client_id = :client_id AND EXISTS (SELECT 1 FROM effective_client_access AS eca WHERE eca.client_id = clients.id AND eca.user_id = :user_id) LIMIT 1'
        );
        $statement->execute(['automation_id' => $automationId, 'client_id' => $clientId, 'user_id' => $userId]);
        return $statement->fetch();
    }

    /** @param array<string,mixed> $workflow */
    public function create(int $clientId, int $userId, string $name, string $description, array $workflow, ?int $folderId = null): int
    {
        $this->assertClientOwned($clientId, $userId);
        $this->assertName($name);
        if ($folderId !== null && !is_array(app(AutomationFolderRepository::class)->findOwned($folderId, $clientId, $userId))) {
            throw new LogicException('A pasta selecionada não pertence a este cliente.');
        }
        $normalized = app(AutomationWorkflow::class)->normalize($workflow);
        $trigger = app(AutomationWorkflow::class)->trigger($normalized);
        $pdo = LegacyDb::connection();
        LegacyDb::begin();
        try {
            $this->assertAutomationCreationAccess($pdo, $clientId, $userId);
            $statement = $pdo->prepare(
                'INSERT INTO automations (client_id, folder_id, name, description, status, trigger_type, schema_version, draft_workflow_json, created_by) '
                . 'VALUES (:client_id, :folder_id, :name, :description, :status, :trigger_type, :schema_version, :workflow, :created_by)'
            );
            $statement->execute([
                'client_id' => $clientId,
                'folder_id' => $folderId,
                'name' => $name,
                'description' => $description === '' ? null : mb_substr($description, 0, 240),
                'status' => 'draft',
                'trigger_type' => $this->eventTypeForTrigger((string) $trigger['type']),
                'schema_version' => AutomationCatalog::SCHEMA_VERSION,
                'workflow' => $this->json($normalized),
                'created_by' => $userId,
            ]);
            $automationId = (int) LegacyDb::lastInsertId($pdo);
            LegacyDb::commit();
            return $automationId;
        } catch (Throwable $exception) {
            if ($pdo->inTransaction()) {
                LegacyDb::rollBack();
            }
            throw $exception;
        }
    }

    /** @param array<string,mixed> $workflow */
    public function saveDraft(int $automationId, int $clientId, int $userId, string $name, string $description, array $workflow): bool
    {
        if (!$this->findOwned($automationId, $clientId, $userId)) {
            return false;
        }
        $this->assertName($name);
        $normalized = app(AutomationWorkflow::class)->normalize($workflow);
        $trigger = app(AutomationWorkflow::class)->trigger($normalized);
        $statement = LegacyDb::connection()->prepare(
            'UPDATE automations SET name = :name, description = :description, trigger_type = :trigger_type, '
            . 'schema_version = :schema_version, draft_workflow_json = :workflow, updated_at = :updated_at '
            . 'WHERE id = :automation_id AND client_id = :client_id'
        );
        $statement->execute([
            'automation_id' => $automationId, 'client_id' => $clientId, 'name' => $name,
            'description' => $description === '' ? null : mb_substr($description, 0, 240),
            'trigger_type' => $this->eventTypeForTrigger((string) $trigger['type']),
            'schema_version' => AutomationCatalog::SCHEMA_VERSION, 'workflow' => $this->json($normalized),
            'updated_at' => gmdate('Y-m-d H:i:s'),
        ]);
        return true;
    }

    /** Publica um snapshot imutável para novas execuções. */
    public function publish(int $automationId, int $clientId, int $userId): int
    {
        $pdo = LegacyDb::connection();
        LegacyDb::begin();
        try {
            $suffix = LegacyDb::supportsForUpdate() ? ' FOR UPDATE' : '';
            $statement = $pdo->prepare(
                'SELECT automations.* FROM automations INNER JOIN clients ON clients.id = automations.client_id '
                . 'WHERE automations.id = :automation_id AND automations.client_id = :client_id AND EXISTS (SELECT 1 FROM effective_client_access AS eca WHERE eca.client_id = clients.id AND eca.user_id = :user_id) LIMIT 1' . $suffix
            );
            $statement->execute(['automation_id' => $automationId, 'client_id' => $clientId, 'user_id' => $userId]);
            $automation = $statement->fetch();
            if (!is_array($automation)) {
                throw new LogicException('Automação não encontrada.');
            }
            $workflow = app(AutomationWorkflow::class)->decode((string) $automation['draft_workflow_json'], true);
            // Dados fixados pertencem apenas ao rascunho e aos testes manuais.
            foreach ($workflow['nodes'] as &$publishedNode) {
                unset($publishedNode['config']['_pinned_output'], $publishedNode['config']['_pinned_output_items'], $publishedNode['config']['_pinned_branch']);
            }
            unset($publishedNode);
            $version = (int) $automation['published_version'] + 1;
            $workflowJson = $this->json($workflow);
            $versionInsert = $pdo->prepare(
                'INSERT INTO automation_versions (automation_id, version_number, schema_version, workflow_json, published_by) '
                . 'VALUES (:automation_id, :version_number, :schema_version, :workflow_json, :published_by)'
            );
            $versionInsert->execute(['automation_id' => $automationId, 'version_number' => $version, 'schema_version' => AutomationCatalog::SCHEMA_VERSION, 'workflow_json' => $workflowJson, 'published_by' => $userId]);
            $update = $pdo->prepare(
                'UPDATE automations SET status = :status, published_workflow_json = :workflow, published_version = :version, updated_at = :updated_at '
                . 'WHERE id = :automation_id AND client_id = :client_id'
            );
            $update->execute(['status' => 'active', 'workflow' => $workflowJson, 'version' => $version, 'updated_at' => gmdate('Y-m-d H:i:s'), 'automation_id' => $automationId, 'client_id' => $clientId]);
            LegacyDb::commit();
            return $version;
        } catch (Throwable $exception) {
            if ($pdo->inTransaction()) {
                LegacyDb::rollBack();
            }
            throw $exception;
        }
    }

    public function setActive(int $automationId, int $clientId, int $userId, bool $active, ?string $expectedStatus = null, ?string $expectedName = null, ?int $expectedVersion = null): bool
    {
        $automation = $this->findOwned($automationId, $clientId, $userId);
        if (!is_array($automation) || ($active && empty($automation['published_workflow_json']))) {
            return false;
        }
        $statement = LegacyDb::connection()->prepare('UPDATE automations SET status = :status, updated_at = :updated_at WHERE id = :id AND client_id = :client_id'
            . ($expectedStatus !== null ? ' AND status = :expected_status' : '')
            . ($expectedName !== null ? ' AND name = :expected_name' : '')
            . ($expectedVersion !== null ? ' AND published_version = :expected_version' : '')
            . ($active ? ' AND published_workflow_json IS NOT NULL' : ''));
        $statement->execute(['status' => $active ? 'active' : 'inactive', 'updated_at' => gmdate('Y-m-d H:i:s'),
            'id' => $automationId, 'client_id' => $clientId,
            ...($expectedStatus !== null ? ['expected_status' => $expectedStatus] : []),
            ...($expectedName !== null ? ['expected_name' => $expectedName] : []),
            ...($expectedVersion !== null ? ['expected_version' => $expectedVersion] : []),
        ]);
        return $statement->rowCount() === 1;
    }

    public function duplicate(int $automationId, int $clientId, int $userId): int
    {
        $automation = $this->findOwned($automationId, $clientId, $userId);
        if (!is_array($automation)) {
            throw new LogicException('Automação não encontrada.');
        }
        $folderId = isset($automation['folder_id']) && (int) $automation['folder_id'] > 0 ? (int) $automation['folder_id'] : null;
        return $this->create($clientId, $userId, mb_substr((string) $automation['name'] . ' — cópia', 0, 120), (string) ($automation['description'] ?? ''), app(AutomationWorkflow::class)->decode((string) $automation['draft_workflow_json']), $folderId);
    }

    public function delete(int $automationId, int $clientId, int $userId): bool
    {
        if (!$this->findOwned($automationId, $clientId, $userId)) {
            return false;
        }
        $storageKeys = app(AutomationWebhookFiles::class)->storageKeysForAutomation($automationId, $clientId);
        $statement = LegacyDb::connection()->prepare(
            'DELETE FROM automations WHERE id = :automation_id AND client_id = :client_id '
            . 'AND EXISTS (SELECT 1 FROM clients WHERE clients.id = automations.client_id AND EXISTS (SELECT 1 FROM effective_client_access AS eca WHERE eca.client_id = clients.id AND eca.user_id = :user_id))'
        );
        $statement->execute(['automation_id' => $automationId, 'client_id' => $clientId, 'user_id' => $userId]);
        $deleted = $statement->rowCount() === 1;
        if ($deleted) {
            app(AutomationWebhookFiles::class)->unlinkStorageKeys($storageKeys);
        }
        return $deleted;
    }

    /** @return list<array<string,mixed>> */
    public function recentExecutions(int $automationId, int $clientId, int $userId, int $limit = 20): array
    {
        if (!$this->findOwned($automationId, $clientId, $userId)) {
            return [];
        }
        $limit = max(1, min(100, $limit));
        $statement = LegacyDb::connection()->prepare(
            'SELECT id, public_id, status, execution_mode, retry_of_execution_id, trigger_type, trigger_node_id, current_node_id, node_execution_count, duration_ms, error_summary, started_at, finished_at, created_at '
            . 'FROM automation_executions WHERE automation_id = :automation_id AND client_id = :client_id ORDER BY id DESC LIMIT ' . $limit
        );
        $statement->execute(['automation_id' => $automationId, 'client_id' => $clientId]);
        $executions = $statement->fetchAll();
        foreach ($executions as &$execution) {
            if (!is_string($execution['public_id'] ?? null) || $execution['public_id'] === '') {
                $execution['public_id'] = app(AutomationExecutionStore::class)->ensureMetadata((int) $execution['id']);
            }
        }
        unset($execution);
        return $executions;
    }

    /**
     * Consulta para integrações de leitura, sem completar metadados nem gravar no banco.
     * @return array<mixed>
     */
    public function recentExecutionsReadOnly(int $automationId, int $clientId, int $userId, int $limit = 20): array
    {
        if (!$this->findOwned($automationId, $clientId, $userId)) {
            return [];
        }
        $limit = max(1, min(100, $limit));
        $statement = LegacyDb::connection()->prepare(
            'SELECT id, status, started_at, finished_at FROM automation_executions '
            . 'WHERE automation_id = :automation_id AND client_id = :client_id ORDER BY id DESC LIMIT ' . $limit
        );
        $statement->execute(['automation_id' => $automationId, 'client_id' => $clientId]);
        return $statement->fetchAll();
    }

    /**
     * Retorna somente o último conjunto de Test Data usado pelo editor.
     * Produção/retry nunca alimentam autocomplete, chips ou previews.
     *
     * @return list<array<string,mixed>>
     */
    public function latestDevelopmentNodeExecutions(int $automationId, int $clientId, int $userId): array
    {
        if (!$this->findOwned($automationId, $clientId, $userId)) {
            return [];
        }
        $execution = LegacyDb::connection()->prepare(
            "SELECT id FROM automation_executions WHERE automation_id = :automation_id AND client_id = :client_id "
            . "AND execution_mode IN ('manual', 'node_test', 'webhook_test') ORDER BY id DESC LIMIT 1"
        );
        $execution->execute(['automation_id' => $automationId, 'client_id' => $clientId]);
        $executionId = (int) ($execution->fetchColumn() ?: 0);
        return $executionId > 0 ? $this->nodeExecutionsOwned($executionId, $clientId, $userId) : [];
    }

    /** @return list<array<string,mixed>> */
    public function nodeExecutionsOwned(int $executionId, int $clientId, int $userId): array
    {
        $statement = LegacyDb::connection()->prepare(
            'SELECT automation_node_executions.* FROM automation_node_executions '
            . 'INNER JOIN automation_executions ON automation_executions.id = automation_node_executions.execution_id '
            . 'INNER JOIN clients ON clients.id = automation_executions.client_id '
            . 'WHERE automation_node_executions.execution_id = :execution_id AND automation_executions.client_id = :client_id AND EXISTS (SELECT 1 FROM effective_client_access AS eca WHERE eca.client_id = clients.id AND eca.user_id = :user_id) '
            . 'ORDER BY automation_node_executions.id ASC'
        );
        $statement->execute(['execution_id' => $executionId, 'client_id' => $clientId, 'user_id' => $userId]);
        return $statement->fetchAll();
    }

    /** @return array<string,mixed>|false */
    public function executionOwned(int $executionId, int $automationId, int $clientId, int $userId): array|false
    {
        $statement = LegacyDb::connection()->prepare(
            'SELECT automation_executions.* FROM automation_executions '
            . 'INNER JOIN clients ON clients.id = automation_executions.client_id '
            . 'WHERE automation_executions.id = :execution_id AND automation_executions.automation_id = :automation_id '
            . 'AND automation_executions.client_id = :client_id AND EXISTS (SELECT 1 FROM effective_client_access AS eca WHERE eca.client_id = clients.id AND eca.user_id = :user_id) LIMIT 1'
        );
        $statement->execute([
            'execution_id' => $executionId,
            'automation_id' => $automationId,
            'client_id' => $clientId,
            'user_id' => $userId,
        ]);
        return $statement->fetch();
    }

    /**
     * Estado mínimo consultado pela requisição síncrona do webhook.
     * @return array<mixed>|false
     */
    public function webhookResponse(int $executionId, int $automationId, int $clientId): array|false
    {
        $statement = LegacyDb::connection()->prepare(
            'SELECT status, response_json, error_summary FROM automation_executions '
            . 'WHERE id = :execution_id AND automation_id = :automation_id AND client_id = :client_id LIMIT 1'
        );
        $statement->execute(['execution_id' => $executionId, 'automation_id' => $automationId, 'client_id' => $clientId]);
        return $statement->fetch();
    }

    /**
     * Abre uma janela única de 120 segundos para o webhook de teste. O
     * rascunho é validado antes da abertura, portanto uma chamada externa
     * nunca descobre só depois que o fluxo estava estruturalmente inválido.
     *
     * @return array{listening_until:string,test_url:string}
     */
    public function startWebhookTest(int $automationId, int $clientId, int $userId): array
    {
        $automation = $this->findOwned($automationId, $clientId, $userId);
        if (!is_array($automation)) {
            throw new LogicException('A automação não foi encontrada.');
        }
        $workflow = app(AutomationWorkflow::class)->decode((string) $automation['draft_workflow_json'], true);
        if ((string) app(AutomationWorkflow::class)->trigger($workflow)['type'] !== 'trigger.webhook') {
            throw new LogicException('Use o gatilho Webhook recebido para escutar um evento de teste.');
        }
        $now = gmdate('Y-m-d H:i:s');
        $listeningUntil = gmdate('Y-m-d H:i:s', time() + AutomationWebhook::TEST_WINDOW_SECONDS);
        $sql = 'INSERT INTO automation_webhook_tests (automation_id, client_id, created_by, listening_until, execution_id, received_at, created_at, updated_at) '
                . 'VALUES (:automation_id, :client_id, :created_by, :listening_until, NULL, NULL, :created_at, :updated_at) '
                . 'ON CONFLICT(automation_id) DO UPDATE SET client_id = excluded.client_id, created_by = excluded.created_by, listening_until = excluded.listening_until, execution_id = NULL, received_at = NULL, updated_at = excluded.updated_at';
        $statement = LegacyDb::connection()->prepare($sql);
        $statement->execute([
            'automation_id' => $automationId,
            'client_id' => $clientId,
            'created_by' => $userId,
            'listening_until' => $listeningUntil,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        return ['listening_until' => $listeningUntil, 'test_url' => app(AutomationWebhook::class)->testUrl($automationId)];
    }

    /** @return array{active:bool,listening_until:?string,execution_id:?int,received_at:?string} */
    public function webhookTestStatus(int $automationId, int $clientId, int $userId): array
    {
        if (!$this->findOwned($automationId, $clientId, $userId)) {
            throw new LogicException('A automação não foi encontrada.');
        }
        $statement = LegacyDb::connection()->prepare(
            'SELECT listening_until, execution_id, received_at FROM automation_webhook_tests WHERE automation_id = :automation_id AND client_id = :client_id LIMIT 1'
        );
        $statement->execute(['automation_id' => $automationId, 'client_id' => $clientId]);
        $row = $statement->fetch();
        if (!is_array($row)) {
            return ['active' => false, 'listening_until' => null, 'execution_id' => null, 'received_at' => null];
        }
        $executionId = $row['execution_id'] === null ? null : (int) $row['execution_id'];
        $active = $executionId === null && $this->utcTimestamp((string) $row['listening_until']) >= time();
        return [
            'active' => $active,
            'listening_until' => (string) $row['listening_until'],
            'execution_id' => $executionId,
            'received_at' => $row['received_at'] === null ? null : (string) $row['received_at'],
        ];
    }

    public function cancelWebhookTest(int $automationId, int $clientId, int $userId): bool
    {
        if (!$this->findOwned($automationId, $clientId, $userId)) {
            return false;
        }
        $statement = LegacyDb::connection()->prepare('DELETE FROM automation_webhook_tests WHERE automation_id = :automation_id AND client_id = :client_id');
        $statement->execute(['automation_id' => $automationId, 'client_id' => $clientId]);
        return true;
    }

    /**
     * Consome atomicamente a escuta de teste e executa o snapshot do rascunho.
     * Uma segunda chamada ao mesmo endereço recebe 404, como no modo de teste
     * do n8n, em vez de criar execuções duplicadas.
     *
     * @param array<string,mixed> $payload
     */
    public function queueWebhookTest(int $automationId, array $payload): int
    {
        $pdo = LegacyDb::connection();
        LegacyDb::begin();
        try {
            $suffix = LegacyDb::supportsForUpdate() ? ' FOR UPDATE' : '';
            $statement = $pdo->prepare(
                'SELECT automation_webhook_tests.client_id, automation_webhook_tests.listening_until, automation_webhook_tests.execution_id, '
                . 'automations.draft_workflow_json FROM automation_webhook_tests '
                . 'INNER JOIN automations ON automations.id = automation_webhook_tests.automation_id '
                . 'WHERE automation_webhook_tests.automation_id = :automation_id LIMIT 1' . $suffix
            );
            $statement->execute(['automation_id' => $automationId]);
            $registration = $statement->fetch();
            if (!is_array($registration) || $registration['execution_id'] !== null || $this->utcTimestamp((string) $registration['listening_until']) < time()) {
                throw new LogicException('O webhook de teste não está mais escutando.');
            }
            $workflow = app(AutomationWorkflow::class)->decode((string) $registration['draft_workflow_json'], true);
            $trigger = app(AutomationWorkflow::class)->trigger($workflow);
            if ((string) $trigger['type'] !== 'trigger.webhook') {
                throw new LogicException('O rascunho não usa um gatilho de webhook.');
            }
            $this->assertWebhookMethod($trigger, (string) ($payload['method'] ?? 'POST'));
            $clientId = (int) $registration['client_id'];
            $eventKey = 'webhook-test:' . bin2hex(random_bytes(16));
            $payloadJson = $this->json($payload);
            $event = $pdo->prepare(
                'INSERT INTO automation_events (client_id, event_id, event_type, payload_json, correlation_id) '
                . 'VALUES (:client_id, :event_id, :event_type, :payload, :correlation_id)'
            );
            $event->execute(['client_id' => $clientId, 'event_id' => $eventKey, 'event_type' => 'webhook.received', 'payload' => $payloadJson, 'correlation_id' => 'webhook-test:' . $automationId]);
            $databaseEventId = (int) LegacyDb::lastInsertId($pdo);
            $context = [
                'event' => $payload,
                'trigger' => $payload,
                'contact' => [],
                'variables' => [],
                'steps' => [],
                '_runtime' => ['mode' => 'webhook_test'],
            ];
            $execution = $pdo->prepare(
                'INSERT INTO automation_executions '
                . '(automation_id, client_id, event_id, workflow_version, workflow_json, status, execution_mode, trigger_type, trigger_payload_json, context_json, current_node_id, available_at) '
                . 'VALUES (:automation_id, :client_id, :event_id, 0, :workflow, :status, :execution_mode, :trigger_type, :payload, :context, :node_id, :available_at)'
            );
            $execution->execute([
                'automation_id' => $automationId,
                'client_id' => $clientId,
                'event_id' => $databaseEventId,
                'workflow' => $this->json($workflow),
                'status' => 'queued',
                'execution_mode' => 'webhook_test',
                'trigger_type' => 'webhook.received',
                'payload' => $payloadJson,
                'context' => $this->json($context),
                'node_id' => (string) $trigger['id'],
                'available_at' => gmdate('Y-m-d H:i:s'),
            ]);
            $executionId = (int) LegacyDb::lastInsertId($pdo);
            $receivedAt = gmdate('Y-m-d H:i:s');
            $consume = $pdo->prepare(
                'UPDATE automation_webhook_tests SET execution_id = :execution_id, received_at = :received_at, updated_at = :updated_at '
                . 'WHERE automation_id = :automation_id AND execution_id IS NULL'
            );
            $consume->execute(['execution_id' => $executionId, 'received_at' => $receivedAt, 'updated_at' => $receivedAt, 'automation_id' => $automationId]);
            if ($consume->rowCount() !== 1) {
                throw new LogicException('Este evento de teste já foi recebido.');
            }
            LegacyDb::commit();
            app(AutomationExecutionStore::class)->queued($executionId);
            return $executionId;
        } catch (Throwable $exception) {
            if ($pdo->inTransaction()) {
                LegacyDb::rollBack();
            }
            throw $exception;
        }
    }

    /**
     * Enfileira um teste do rascunho atual somente até o node solicitado.
     * O snapshot reduzido continua imutável dentro da execução e preserva
     * inputs/outputs exatamente como uma execução normal.
     */
    public function queueNodeTest(int $automationId, int $clientId, int $userId, string $targetNodeId, ?int $reuseExecutionId = null): int
    {
        $automation = $this->findOwned($automationId, $clientId, $userId);
        if (!is_array($automation)) {
            throw new LogicException('A automação não foi encontrada.');
        }
        $draft = app(AutomationWorkflow::class)->decode((string) $automation['draft_workflow_json']);
        $workflow = app(AutomationWorkflow::class)->sliceToNode($draft, $targetNodeId);
        $trigger = app(AutomationWorkflow::class)->trigger($workflow);
        $triggerType = $this->eventTypeForTrigger((string) $trigger['type']);
        if ($triggerType !== 'manual' && !is_array($trigger['config']['_pinned_output'] ?? null)) {
            return $this->queueManualTriggerWait($automationId, $clientId, $workflow, $triggerType, 'node_test', $targetNodeId);
        }
        // Reaproveita somente saídas de uma execução de desenvolvimento do
        // mesmo fluxo/cliente. Os predecessores entram como dados fixados no
        // snapshot imutável; o node solicitado nunca é reutilizado.
        if (is_int($reuseExecutionId) && $reuseExecutionId > 0) {
            $cachedExecution = $this->executionOwned($reuseExecutionId, $automationId, $clientId, $userId);
            $allowedModes = ['manual', 'node_test', 'webhook_test'];
            if (is_array($cachedExecution) && in_array((string) ($cachedExecution['execution_mode'] ?? ''), $allowedModes, true)) {
                $cachedLogs = $this->nodeExecutionsOwned($reuseExecutionId, $clientId, $userId);
                $cachedByNode = [];
                foreach ($cachedLogs as $cachedLog) {
                    if (($cachedLog['status'] ?? null) === 'succeeded' && is_string($cachedLog['node_id'] ?? null)) {
                        $cachedByNode[(string) $cachedLog['node_id']] = $cachedLog;
                    }
                }
                $decodeCached = function (mixed $json): ?array {
                    if (!is_string($json) || $json === '') {
                        return null;
                    }
                    try {
                        $decoded = json_decode($json, true, 48, JSON_THROW_ON_ERROR);
                        return is_array($decoded) ? $decoded : null;
                    } catch (JsonException) {
                        return null;
                    }
                };
                foreach ($workflow['nodes'] as &$workflowNode) {
                    $nodeId = (string) ($workflowNode['id'] ?? '');
                    if ($nodeId === $targetNodeId || !isset($cachedByNode[$nodeId])) {
                        continue;
                    }
                    $cachedLog = $cachedByNode[$nodeId];
                    $cachedOutput = $decodeCached($cachedLog['output_json'] ?? null);
                    $cachedItems = $decodeCached($cachedLog['output_items_json'] ?? null);
                    if ($cachedOutput === null && is_array($cachedItems[0]['json'] ?? null)) {
                        $cachedOutput = $cachedItems[0]['json'];
                    }
                    if ($cachedOutput === null) {
                        continue;
                    }
                    $workflowNode['config'] = is_array($workflowNode['config'] ?? null) ? $workflowNode['config'] : [];
                    $workflowNode['config']['_pinned_output'] = $cachedOutput;
                    $workflowNode['config']['_pinned_output_items'] = is_array($cachedItems) ? $cachedItems : [['json' => $cachedOutput]];
                    $workflowNode['config']['_pinned_branch'] = is_string($cachedLog['branch'] ?? null) ? $cachedLog['branch'] : 'default';
                }
                unset($workflowNode);
            }
        }
        $workflowJson = $this->json($workflow);
        $eventId = 'node-test:' . bin2hex(random_bytes(16));
        $requestMetadata = [
            'requested_by' => $userId,
            'requested_at' => gmdate(DATE_ATOM),
            'target_node_id' => $targetNodeId,
            'reused_execution_id' => $reuseExecutionId,
        ];
        $payload = is_array($trigger['config']['_pinned_output'] ?? null)
            ? $trigger['config']['_pinned_output'] : $requestMetadata;
        $payloadJson = $this->json($payload);
        $context = [
            'event' => $payload,
            'trigger' => $payload,
            'contact' => [],
            'variables' => [],
            'steps' => [],
            '_runtime' => ['mode' => 'node_test', 'target_node_id' => $targetNodeId, 'request' => $requestMetadata],
        ];

        $pdo = LegacyDb::connection();
        LegacyDb::begin();
        try {
            $event = $pdo->prepare(
                'INSERT INTO automation_events (client_id, event_id, event_type, payload_json, correlation_id) '
                . 'VALUES (:client_id, :event_id, :event_type, :payload, :correlation_id)'
            );
            $event->execute([
                'client_id' => $clientId,
                'event_id' => $eventId,
                'event_type' => 'manual.node',
                'payload' => $payloadJson,
                'correlation_id' => 'node:' . $targetNodeId,
            ]);
            $databaseEventId = (int) LegacyDb::lastInsertId($pdo);
            $execution = $pdo->prepare(
                'INSERT INTO automation_executions '
                . '(automation_id, client_id, event_id, workflow_version, workflow_json, status, execution_mode, trigger_type, trigger_payload_json, context_json, current_node_id, available_at) '
                . 'VALUES (:automation_id, :client_id, :event_id, :version, :workflow, :status, :execution_mode, :trigger_type, :payload, :context, :node_id, :available_at)'
            );
            $execution->execute([
                'automation_id' => $automationId,
                'client_id' => $clientId,
                'event_id' => $databaseEventId,
                'version' => (int) $automation['published_version'],
                'workflow' => $workflowJson,
                'status' => 'queued',
                'execution_mode' => 'node_test',
                'trigger_type' => 'manual.node',
                'payload' => $payloadJson,
                'context' => $this->json($context),
                'node_id' => (string) $trigger['id'],
                'available_at' => gmdate('Y-m-d H:i:s'),
            ]);
            $executionId = (int) LegacyDb::lastInsertId($pdo);
            LegacyDb::commit();
            app(AutomationExecutionStore::class)->queued($executionId);
            return $executionId;
        } catch (Throwable $exception) {
            if ($pdo->inTransaction()) {
                LegacyDb::rollBack();
            }
            throw $exception;
        }
    }

    /**
     * Executa o rascunho atual sem exigir publicação ou ativação.
     * @param array<mixed> $payload
     */
    public function queueManualTest(int $automationId, int $clientId, int $userId, array $payload = []): int
    {
        $automation = $this->findOwned($automationId, $clientId, $userId);
        if (!is_array($automation)) {
            throw new LogicException('A automação não foi encontrada.');
        }
        $workflow = app(AutomationWorkflow::class)->decode((string) $automation['draft_workflow_json'], true);
        $trigger = app(AutomationWorkflow::class)->trigger($workflow);
        $triggerType = $this->eventTypeForTrigger((string) $trigger['type']);
        if ($payload === [] && $triggerType !== 'manual' && !is_array($trigger['config']['_pinned_output'] ?? null)) {
            return $this->queueManualTriggerWait($automationId, $clientId, $workflow, $triggerType, 'manual', null);
        }
        if ($payload === [] && is_array($trigger['config']['_pinned_output'] ?? null)) {
            $payload = $trigger['config']['_pinned_output'];
        }
        $payload += [
            'test' => true,
            'source' => 'automation_editor',
            'requested_by' => $userId,
            'requested_at' => gmdate(DATE_ATOM),
            'execution_mode' => 'manual',
        ];
        return $this->queueDevelopmentSnapshot($automationId, $clientId, $workflow, $payload, $triggerType, 'manual', null);
    }

    /**
     * Aguarda um evento novo para o snapshot do rascunho, sem consultar execuções anteriores.
     * @param array<mixed> $workflow
     */
    private function queueManualTriggerWait(int $automationId, int $clientId, array $workflow, string $triggerType, string $mode, ?string $targetNodeId): int
    {
        $trigger = app(AutomationWorkflow::class)->trigger($workflow);
        $context = [
            'event' => [], 'trigger' => [], 'contact' => [], 'variables' => [], 'steps' => [],
            '_runtime' => ['mode' => $mode, 'await_trigger' => true]
                + ($targetNodeId === null ? [] : ['target_node_id' => $targetNodeId]),
        ];
        $pdo = LegacyDb::connection();
        LegacyDb::begin();
        try {
            $now = gmdate('Y-m-d H:i:s');
            $previous = $pdo->prepare(
                "SELECT id FROM automation_executions WHERE automation_id = :automation_id AND client_id = :client_id "
                . "AND execution_mode = :mode AND status = 'waiting' AND event_id IS NULL"
            );
            $previous->execute(['automation_id' => $automationId, 'client_id' => $clientId, 'mode' => $mode]);
            $previousIds = array_map('intval', $previous->fetchAll(PDO::FETCH_COLUMN));
            $cancelPrevious = $pdo->prepare(
                "UPDATE automation_executions SET status = 'cancelled', finished_at = :finished_at, updated_at = :updated_at "
                . 'WHERE automation_id = :automation_id AND client_id = :client_id AND execution_mode = :mode '
                . "AND status = 'waiting' AND event_id IS NULL"
            );
            $cancelPrevious->execute(['finished_at' => $now, 'updated_at' => $now, 'automation_id' => $automationId, 'client_id' => $clientId, 'mode' => $mode]);
            $statement = $pdo->prepare(
                'INSERT INTO automation_executions '
                . '(automation_id, client_id, event_id, workflow_version, workflow_json, status, execution_mode, trigger_type, trigger_payload_json, context_json, current_node_id, available_at) '
                . 'VALUES (:automation_id, :client_id, NULL, 0, :workflow, :status, :execution_mode, :trigger_type, :payload, :context, :node_id, :available_at)'
            );
            $statement->execute([
                'automation_id' => $automationId, 'client_id' => $clientId,
                'workflow' => $this->json($workflow), 'status' => 'waiting', 'execution_mode' => $mode,
                'trigger_type' => $triggerType, 'payload' => $this->json([]), 'context' => $this->json($context),
                'node_id' => (string) $trigger['id'], 'available_at' => $now,
            ]);
            $id = (int) LegacyDb::lastInsertId($pdo);
            LegacyDb::commit();
            foreach ($previousIds as $previousId) {
                app(AutomationExecutionStore::class)->emit($previousId, 'execution.cancelled', ['mode' => $mode, 'status' => 'cancelled']);
            }
            app(AutomationExecutionStore::class)->emit($id, 'execution.waiting', ['mode' => $mode, 'status' => 'waiting', 'trigger' => $triggerType]);
            return $id;
        } catch (Throwable $exception) {
            if ($pdo->inTransaction()) {
                LegacyDb::rollBack();
            }
            throw $exception;
        }
    }

    /**
     * Reexecuta uma falha usando o snapshot original ou o rascunho salvo hoje.
     * O payload original é reaproveitado, mas o contexto intermediário nunca é
     * copiado para evitar continuar uma execução parcialmente corrompida.
     */
    public function retryExecution(int $executionId, int $automationId, int $clientId, int $userId, string $strategy): int
    {
        if (!in_array($strategy, ['original', 'current'], true)) {
            throw new LogicException('Escolha uma forma válida de reexecução.');
        }
        $original = $this->executionOwned($executionId, $automationId, $clientId, $userId);
        $automation = $this->findOwned($automationId, $clientId, $userId);
        if (!is_array($original) || !is_array($automation)) {
            throw new LogicException('Esta execução não foi encontrada.');
        }
        if ((string) $original['status'] !== 'failed') {
            throw new LogicException('Somente execuções com erro podem ser reexecutadas.');
        }
        $workflow = $strategy === 'original'
            ? app(AutomationWorkflow::class)->decode((string) $original['workflow_json'], true)
            : app(AutomationWorkflow::class)->decode((string) $automation['draft_workflow_json'], true);
        try {
            $payload = json_decode((string) $original['trigger_payload_json'], true, 32, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            $payload = [];
        }
        if (!is_array($payload)) {
            $payload = [];
        }
        $trigger = app(AutomationWorkflow::class)->trigger($workflow);
        $context = [
            'event' => $payload,
            'trigger' => $payload,
            'contact' => [],
            'variables' => [],
            'steps' => [],
            '_runtime' => ['mode' => 'retry', 'retry_of_execution_id' => $executionId, 'retry_strategy' => $strategy],
        ];
        $statement = LegacyDb::connection()->prepare(
            'INSERT INTO automation_executions '
            . '(automation_id, client_id, event_id, workflow_version, workflow_json, status, execution_mode, retry_of_execution_id, trigger_type, trigger_payload_json, context_json, current_node_id, available_at) '
            . 'VALUES (:automation_id, :client_id, NULL, :version, :workflow, :status, :execution_mode, :retry_of, :trigger_type, :payload, :context, :node_id, :available_at)'
        );
        $statement->execute([
            'automation_id' => $automationId,
            'client_id' => $clientId,
            'version' => $strategy === 'original' ? (int) $original['workflow_version'] : 0,
            'workflow' => $this->json($workflow),
            'status' => 'queued',
            'execution_mode' => 'retry',
            'retry_of' => $executionId,
            'trigger_type' => (string) $original['trigger_type'],
            'payload' => $this->json($payload),
            'context' => $this->json($context),
            'node_id' => (string) $trigger['id'],
            'available_at' => gmdate('Y-m-d H:i:s'),
        ]);
        $newExecutionId = (int) LegacyDb::lastInsertId();
        app(AutomationExecutionStore::class)->queued($newExecutionId);
        return $newExecutionId;
    }

    public function cancelExecution(int $executionId, int $clientId, int $userId): bool
    {
        $this->assertClientOwned($clientId, $userId);
        $pdo = LegacyDb::connection();
        LegacyDb::begin();
        try {
            $metadata = $pdo->prepare('SELECT started_at, execution_mode FROM automation_executions WHERE id = :execution_id AND client_id = :client_id LIMIT 1');
            $metadata->execute(['execution_id' => $executionId, 'client_id' => $clientId]);
            $execution = $metadata->fetch();
            $now = app(AutomationExecutionStore::class)->now();
            $durationMs = is_array($execution) ? app(AutomationExecutionStore::class)->durationMs($execution['started_at'] === null ? null : (string) $execution['started_at'], $now) : null;
            $statement = $pdo->prepare(
                "UPDATE automation_executions SET status = 'cancelled', duration_ms = :duration_ms, finished_at = :finished_at, lock_token = NULL, locked_at = NULL, updated_at = :updated_at "
                . "WHERE id = :execution_id AND client_id = :client_id AND status IN ('queued', 'running', 'waiting')"
            );
            $statement->execute(['duration_ms' => $durationMs, 'finished_at' => $now, 'updated_at' => $now, 'execution_id' => $executionId, 'client_id' => $clientId]);
            $wait = $pdo->prepare("UPDATE automation_waits SET status = 'cancelled' WHERE execution_id = :execution_id AND status = 'pending'");
            $wait->execute(['execution_id' => $executionId]);
            LegacyDb::commit();
            $cancelled = $statement->rowCount() === 1;
            if ($cancelled) {
                app(AutomationExecutionStore::class)->emit($executionId, 'execution.cancelled', [
                    'mode' => is_array($execution) ? (string) $execution['execution_mode'] : 'production',
                    'status' => 'cancelled',
                    'durationMs' => $durationMs,
                    'finishedAt' => $now,
                ]);
            }
            return $cancelled;
        } catch (Throwable $exception) {
            if ($pdo->inTransaction()) {
                LegacyDb::rollBack();
            }
            throw $exception;
        }
    }

    /**
     * Remove somente histórico terminal e artefatos temporários vencidos.
     * Execuções em fila, rodando ou aguardando nunca entram na limpeza.
     * Os logs de nodes e waits relacionados saem por ON DELETE CASCADE.
     *
     * @return array{executions:int,events:int,deduplication:int,webhook_files:int}
     */
    public function purgeExpiredRuntimeData(int $retentionDays = 30): array
    {
        $retentionDays = max(7, min(365, $retentionDays));
        $cutoff = gmdate('Y-m-d H:i:s', time() - ($retentionDays * 86400));
        $now = gmdate('Y-m-d H:i:s');
        $pdo = LegacyDb::connection();
        $webhookFiles = app(AutomationWebhookFiles::class)->purgeExpired($cutoff);
        LegacyDb::begin();
        try {
            $executions = $pdo->prepare(
                "DELETE FROM automation_executions WHERE status IN ('succeeded','failed','cancelled','blocked_quota') "
                . 'AND COALESCE(finished_at, updated_at, created_at) < :cutoff'
            );
            $executions->execute(['cutoff' => $cutoff]);

            $events = $pdo->prepare('DELETE FROM automation_events WHERE created_at < :cutoff');
            $events->execute(['cutoff' => $cutoff]);

            $deduplication = $pdo->prepare('DELETE FROM automation_deduplication WHERE expires_at IS NOT NULL AND expires_at < :now');
            $deduplication->execute(['now' => $now]);

            $result = [
                'executions' => $executions->rowCount(),
                'events' => $events->rowCount(),
                'deduplication' => $deduplication->rowCount(),
                'webhook_files' => $webhookFiles,
            ];
            LegacyDb::commit();
            return $result;
        } catch (Throwable $exception) {
            if ($pdo->inTransaction()) {
                LegacyDb::rollBack();
            }
            throw $exception;
        }
    }

    public function eventTypeForTrigger(string $nodeType): string
    {
        return match ($nodeType) {
            'trigger.community_member_joined' => 'community.member.joined',
            'trigger.community_member_left' => 'community.member.left',
            'trigger.whatsapp_message_received' => 'whatsapp.message.received',
            'trigger.contact_created' => 'contact.created',
            'trigger.whatsapp_disconnected' => 'whatsapp.disconnected',
            'trigger.schedule' => 'schedule',
            'trigger.webhook' => 'webhook.received',
            default => 'manual',
        };
    }

    private function listSelectSql(): string
    {
        return 'SELECT automations.*, automation_folders.name AS folder_name, '
            . '(SELECT COUNT(*) FROM automation_executions WHERE automation_executions.automation_id = automations.id AND automation_executions.status = \'failed\') AS failed_executions, '
            . '(SELECT status FROM automation_executions WHERE automation_executions.automation_id = automations.id ORDER BY automation_executions.id DESC LIMIT 1) AS last_execution_status '
            . 'FROM automations LEFT JOIN automation_folders ON automation_folders.id = automations.folder_id '
            . 'AND automation_folders.client_id = automations.client_id ';
    }

    /**
     * @return array{0:list<string>,1:array<string,int|string>,2:string}
     */
    private function listQueryParts(
        int $clientId,
        string $search,
        string $status,
        ?int $folderId,
        string $sort
    ): array {
        $where = ['automations.client_id = :client_id'];
        $parameters = ['client_id' => $clientId];
        if ($search !== '') {
            $where[] = '(automations.name LIKE :search_name OR automations.description LIKE :search_description)';
            $escapedSearch = '%' . str_replace(['%', '_'], ['\\%', '\\_'], $search) . '%';
            $parameters['search_name'] = $escapedSearch;
            $parameters['search_description'] = $escapedSearch;
        }
        if (in_array($status, ['draft', 'active', 'inactive', 'error'], true)) {
            $where[] = 'automations.status = :status';
            $parameters['status'] = $status;
        }
        if ($folderId === 0) {
            $where[] = 'automations.folder_id IS NULL';
        } elseif ($folderId !== null && $folderId > 0) {
            $where[] = 'automations.folder_id = :folder_id';
            $parameters['folder_id'] = $folderId;
        }
        $orderBy = match ($sort) {
            'name' => 'automations.name ASC, automations.id DESC',
            'executions' => 'automations.execution_count DESC, automations.updated_at DESC',
            'created' => 'automations.created_at DESC, automations.id DESC',
            default => 'automations.updated_at DESC, automations.id DESC',
        };

        return [$where, $parameters, $orderBy];
    }

    private function assertClientOwned(int $clientId, int $userId): void
    {
        if (!app(ClientService::class)->findAccessible($clientId, $userId)) {
            throw new LogicException('Selecione um cliente válido para continuar.');
        }
    }

    private function assertAutomationCreationAccess(PDO $pdo, int $clientId, int $userId): void
    {
        $sql = 'SELECT organizations.id AS organization_id, users.id AS owner_user_id, users.plan_code FROM clients '
            . 'INNER JOIN users ON users.id = clients.user_id INNER JOIN organizations ON organizations.owner_user_id = users.id '
            . 'WHERE clients.id = :client_id AND EXISTS (SELECT 1 FROM effective_client_access WHERE effective_client_access.client_id = clients.id AND effective_client_access.user_id = :user_id) LIMIT 1';
        if (LegacyDb::supportsForUpdate()) {
            $sql .= ' FOR UPDATE';
        }
        $owner = $pdo->prepare($sql);
        $owner->execute(['client_id' => $clientId, 'user_id' => $userId]);
        $context = $owner->fetch();
        if (!is_array($context)) {
            throw new LogicException('Cliente não encontrado para esta empresa.');
        }
    }

    private function assertName(string $name): void
    {
        if (mb_strlen($name) < 2 || mb_strlen($name) > 120 || preg_match('/[\p{C}]/u', $name) === 1) {
            throw new LogicException('Dê à automação um nome de 2 a 120 caracteres.');
        }
    }

    /** @param mixed $value */
    public function json(mixed $value): string
    {
        return json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    private function utcTimestamp(string $value): int
    {
        try {
            return (new DateTimeImmutable($value, new DateTimeZone('UTC')))->getTimestamp();
        } catch (Throwable) {
            return 0;
        }
    }

    /** @param array<string,mixed> $trigger */
    public function assertWebhookMethod(array $trigger, string $requestMethod): void
    {
        $configured = strtoupper((string) (($trigger['config']['method'] ?? 'POST')));
        if (!in_array($configured, ['GET', 'POST', 'PUT', 'PATCH', 'DELETE'], true)) {
            $configured = 'POST';
        }
        if (!hash_equals($configured, strtoupper($requestMethod))) {
            throw new LogicException('Este webhook aceita somente ' . $configured . '.');
        }
    }

    /**
     * @param array<string,mixed> $workflow
     * @param array<mixed> $payload
     */
    private function queueDevelopmentSnapshot(int $automationId, int $clientId, array $workflow, array $payload, string $triggerType, string $executionMode, ?string $targetNodeId): int
    {
        $eventKey = $executionMode . ':' . bin2hex(random_bytes(16));
        $payloadJson = $this->json($payload);
        $trigger = app(AutomationWorkflow::class)->trigger($workflow);
        $context = [
            'event' => $payload,
            'trigger' => $payload,
            'contact' => [],
            'variables' => [],
            'steps' => [],
            '_runtime' => ['mode' => $executionMode] + ($targetNodeId === null ? [] : ['target_node_id' => $targetNodeId]),
        ];
        $pdo = LegacyDb::connection();
        LegacyDb::begin();
        try {
            $event = $pdo->prepare(
                'INSERT INTO automation_events (client_id, event_id, event_type, payload_json, correlation_id) '
                . 'VALUES (:client_id, :event_id, :event_type, :payload, NULL)'
            );
            $event->execute(['client_id' => $clientId, 'event_id' => $eventKey, 'event_type' => $triggerType, 'payload' => $payloadJson]);
            $databaseEventId = (int) LegacyDb::lastInsertId($pdo);
            $execution = $pdo->prepare(
                'INSERT INTO automation_executions '
                . '(automation_id, client_id, event_id, workflow_version, workflow_json, status, execution_mode, trigger_type, trigger_payload_json, context_json, current_node_id, available_at) '
                . 'VALUES (:automation_id, :client_id, :event_id, 0, :workflow, :status, :execution_mode, :trigger_type, :payload, :context, :node_id, :available_at)'
            );
            $execution->execute([
                'automation_id' => $automationId,
                'client_id' => $clientId,
                'event_id' => $databaseEventId,
                'workflow' => $this->json($workflow),
                'status' => 'queued',
                'execution_mode' => $executionMode,
                'trigger_type' => $triggerType,
                'payload' => $payloadJson,
                'context' => $this->json($context),
                'node_id' => (string) $trigger['id'],
                'available_at' => gmdate('Y-m-d H:i:s'),
            ]);
            $id = (int) LegacyDb::lastInsertId($pdo);
            LegacyDb::commit();
            app(AutomationExecutionStore::class)->queued($id);
            return $id;
        } catch (Throwable $exception) {
            if ($pdo->inTransaction()) {
                LegacyDb::rollBack();
            }
            throw $exception;
        }
    }
}
