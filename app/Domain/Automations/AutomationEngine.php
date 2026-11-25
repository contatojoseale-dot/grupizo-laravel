<?php

declare(strict_types=1);

namespace App\Domain\Automations;

use App\Domain\Automations\Execution\AutomationExecutionStore;
use App\Domain\Automations\Integrations\Google\GoogleNodeExecutor;
use App\Domain\Automations\WorkflowEngine\ExecutionContext;
use App\Domain\Automations\WorkflowEngine\ExpressionEngine;
use App\Domain\Automations\WorkflowEngine\ExpressionResolutionException;
use App\Domain\Automations\WorkflowEngine\WorkflowItem;
use App\Domain\Contacts\ContactRepository;
use App\Domain\Phone\PhoneIdentity;
use App\Domain\WhatsApp\WhatsAppConnector;
use App\Support\LegacyDb;
use DateTimeImmutable;
use DateTimeZone;
use JsonException;
use LogicException;
use PDO;
use RuntimeException;
use Throwable;

/** Executor persistente. Deve ser chamado somente pelo worker CLI. */
final class AutomationEngine
{
    private const MAX_NODES_PER_EXECUTION = 500;
    private const MAX_NODES_PER_CLAIM = 50;
    private const MAX_CONTEXT_BYTES = 2_097_152;
    private static ?bool $contactsEmailColumn = null;

    public function resumeDueWaits(int $limit = 50): int
    {
        $pdo = LegacyDb::connection();
        $now = gmdate('Y-m-d H:i:s');
        $statement = $pdo->prepare(
            "SELECT automation_waits.* FROM automation_waits INNER JOIN automation_executions ON automation_executions.id = automation_waits.execution_id "
            . "WHERE automation_waits.status = 'pending' AND automation_waits.resume_at <= :now AND automation_executions.status = 'waiting' "
            . 'ORDER BY automation_waits.resume_at ASC LIMIT ' . max(1, min(200, $limit))
        );
        $statement->execute(['now' => $now]);
        $resumed = 0;
        foreach ($statement->fetchAll() as $wait) {
            LegacyDb::begin();
            $didResume = false;
            try {
                $mark = $pdo->prepare("UPDATE automation_waits SET status = 'resumed', resumed_at = :now WHERE id = :id AND status = 'pending'");
                $mark->execute(['now' => $now, 'id' => $wait['id']]);
                if ($mark->rowCount() === 1) {
                    $execution = $pdo->prepare(
                        "UPDATE automation_executions SET status = 'queued', current_node_id = :node_id, context_json = :context, available_at = :available_at, lock_token = NULL, locked_at = NULL, updated_at = :updated_at "
                        . "WHERE id = :execution_id AND status = 'waiting'"
                    );
                    $execution->execute(['node_id' => $wait['next_node_id'], 'context' => $wait['payload_json'], 'available_at' => $now, 'updated_at' => $now, 'execution_id' => $wait['execution_id']]);
                    $didResume = $execution->rowCount() === 1;
                    $resumed += $didResume ? 1 : 0;
                }
                LegacyDb::commit();
                if ($didResume) {
                    $this->completeWaitingNode((int) $wait['execution_id'], (string) $wait['node_id']);
                    app(AutomationExecutionStore::class)->emit((int) $wait['execution_id'], 'execution.resumed', [
                        'status' => 'running',
                        'resumeAt' => (string) $wait['resume_at'],
                        'resumedAt' => app(AutomationExecutionStore::class)->now(),
                    ]);
                }
            } catch (Throwable $exception) {
                if ($pdo->inTransaction()) {
                    LegacyDb::rollBack();
                }
                throw $exception;
            }
        }
        return $resumed;
    }

    /** @return array<string,mixed>|null */
    public function claimNext(): ?array
    {
        $pdo = LegacyDb::connection();
        $now = gmdate('Y-m-d H:i:s');
        $stale = gmdate('Y-m-d H:i:s', time() - 300);
        LegacyDb::begin();
        try {
            $suffix = LegacyDb::supportsForUpdate()
                ? ' FOR UPDATE' . (LegacyDb::isPostgreSql() ? ' SKIP LOCKED' : '')
                : '';
            $select = $pdo->prepare(
                "SELECT * FROM automation_executions WHERE ((status = 'queued' AND available_at <= :now) "
                . "OR (status = 'running' AND locked_at < :stale)) ORDER BY available_at ASC, id ASC LIMIT 1" . $suffix
            );
            $select->execute(['now' => $now, 'stale' => $stale]);
            $execution = $select->fetch();
            if (!is_array($execution)) {
                LegacyDb::commit();
                return null;
            }
            $alreadyStarted = $execution['started_at'] !== null;
            $token = bin2hex(random_bytes(16));
            $startedAt = app(AutomationExecutionStore::class)->now();
            $claim = $pdo->prepare(
                "UPDATE automation_executions SET status = 'running', lock_token = :token, locked_at = :locked_at, "
                . 'started_at = COALESCE(started_at, :started_at), updated_at = :updated_at WHERE id = :id'
            );
            $claim->execute(['token' => $token, 'locked_at' => $now, 'started_at' => $startedAt, 'updated_at' => $now, 'id' => $execution['id']]);
            LegacyDb::commit();
            $execution['status'] = 'running';
            $execution['lock_token'] = $token;
            $execution['started_at'] = $execution['started_at'] ?: $startedAt;
            app(AutomationExecutionStore::class)->emit((int) $execution['id'], $alreadyStarted ? 'execution.resumed' : 'execution.started', [
                'mode' => (string) ($execution['execution_mode'] ?? 'production'),
                'status' => 'running',
                'nodeId' => $execution['current_node_id'] ?? null,
                'startedAt' => (string) $execution['started_at'],
            ]);
            return $execution;
        } catch (Throwable $exception) {
            if ($pdo->inTransaction()) {
                LegacyDb::rollBack();
            }
            throw $exception;
        }
    }

    /** @param array<string,mixed> $execution */
    public function run(array $execution): void
    {
        $executionId = (int) $execution['id'];
        $clientId = (int) $execution['client_id'];
        $automationId = (int) $execution['automation_id'];
        try {
            $workflow = app(AutomationWorkflow::class)->decode((string) $execution['workflow_json'], true);
            $context = $this->decodeObject((string) $execution['context_json']);
            $context = ExecutionContext::initialize($context, $workflow);
            $runtime = is_array($context['_runtime'] ?? null) ? $context['_runtime'] : [];
            $targetNodeId = is_string($runtime['target_node_id'] ?? null) ? $runtime['target_node_id'] : null;
            $developmentMode = in_array((string) ($execution['execution_mode'] ?? $runtime['mode'] ?? ''), ['manual', 'node_test', 'webhook_test'], true);
            $nodeId = is_string($execution['current_node_id'] ?? null) ? $execution['current_node_id'] : null;
            $processed = 0;
            while ($nodeId !== null && $processed++ < self::MAX_NODES_PER_CLAIM) {
                if ($this->wasCancelled($executionId)) {
                    return;
                }
                $executedCount = (int) $execution['node_execution_count'];
                if ($executedCount >= self::MAX_NODES_PER_EXECUTION) {
                    throw new LogicException('A execução atingiu o limite global de etapas e foi interrompida.');
                }
                $node = app(AutomationWorkflow::class)->node($workflow, $nodeId);
                if (!is_array($node)) {
                    throw new LogicException('A próxima etapa não existe nesta versão da automação.');
                }
                if (($node['type'] ?? '') === 'data.merge' && !$this->mergeInputsReady($workflow, $nodeId, $context)) {
                    $deferredNodeId = $this->deferMergeNode($nodeId, $context);
                    if ($deferredNodeId === null) {
                        throw new LogicException('O Merge ainda não recebeu dados do Input 1 e do Input 2.');
                    }
                    $this->updateProgress($executionId, $deferredNodeId, $context, (int) $execution['node_execution_count']);
                    $nodeId = $deferredNodeId;
                    continue;
                }
                $context = $this->prepareNodeInput($workflow, $node, $context);
                if (($node['disabled'] ?? false) === true) {
                    $this->skipNodeLog($executionId, $node, 'Node desativado');
                    $context['steps'][(string) $node['id']] = ['skipped' => true, 'reason' => 'Node desativado'];
                    $context = ExecutionContext::storeNode($context, $node, ExecutionContext::inputItems($context), 'default');
                    $nextNodeId = $this->queueOutgoingNodes($workflow, (string) $node['id'], 'default', $context);
                    $execution['node_execution_count'] = (int) $execution['node_execution_count'] + 1;
                    if ($nextNodeId === null) {
                        $this->updateProgress($executionId, null, $context, (int) $execution['node_execution_count']);
                        $this->finishTargetAware($executionId, $automationId, $targetNodeId, (string) $node['id']);
                        return;
                    }
                    $this->updateProgress($executionId, $nextNodeId, $context, (int) $execution['node_execution_count']);
                    $nodeId = $nextNodeId;
                    continue;
                }
                $pinnedOutput = $developmentMode && is_array($node['config']['_pinned_output'] ?? null)
                    ? $node['config']['_pinned_output']
                    : null;
                if ($pinnedOutput === null && !$this->consumeOperation($clientId)) {
                    $this->finish($executionId, $automationId, 'blocked_quota', 'O limite mensal de execuções foi atingido.');
                    return;
                }
                $attempt = $this->nextAttempt($executionId, (string) $node['id']);
                $inputItems = ExecutionContext::inputItems($context);
                unset($nodeLogId);
                try {
                    $configToResolve = is_array($node['config'] ?? null) ? $node['config'] : [];
                    unset($configToResolve['_pinned_output'], $configToResolve['_pinned_output_items'], $configToResolve['_pinned_branch']);
                    $resolvedConfig = app(ExpressionEngine::class)->resolve($configToResolve, $context, (string) $node['id'], 0);
                    if (!is_array($resolvedConfig)) {
                        throw new ExpressionResolutionException('Os parâmetros resolvidos do node são inválidos.', ['nodeId' => (string) $node['id']]);
                    }
                    if (is_int($node['settings']['timeout'] ?? null)) {
                        $resolvedConfig['timeout'] = (int) $node['settings']['timeout'];
                    }
                    if (($node['type'] ?? '') === 'data.merge') {
                        $resolvedConfig = $this->mergeConfigFromInputs($workflow, (string) $node['id'], $context, $resolvedConfig);
                        $inputItems = array_merge((array) ($resolvedConfig['left'] ?? []), (array) ($resolvedConfig['right'] ?? []));
                    }
                    $nodeLogId = $this->startNodeLog($executionId, $node, $context, $attempt, $inputItems, (array) ($node['config'] ?? []), $resolvedConfig);
                    if ($pinnedOutput === null) {
                        $result = $this->executeNode($executionId, $automationId, $clientId, $node, $context, $resolvedConfig, false, $executedCount);
                    } else {
                        $result = [
                            'output' => $pinnedOutput,
                            'items' => is_array($node['config']['_pinned_output_items'] ?? null) ? $node['config']['_pinned_output_items'] : [['json' => $pinnedOutput]],
                            'branch' => is_string($node['config']['_pinned_branch'] ?? null) ? $node['config']['_pinned_branch'] : 'default',
                        ];
                        $type = (string) ($node['type'] ?? '');
                        if ($type === 'contact.save') {
                            $result['contact'] = $pinnedOutput;
                        } elseif (in_array($type, ['contact.find', 'contact.exists'], true) && is_array($pinnedOutput['contact'] ?? null)) {
                            $result['contact'] = $pinnedOutput['contact'];
                        }
                        $outputName = is_string($node['config']['output'] ?? null) ? $node['config']['output'] : '';
                        if ($outputName !== '' && array_key_exists($outputName, $pinnedOutput)) {
                            $result['variables'] = [$outputName => $pinnedOutput[$outputName]];
                        }
                    }
                    $output = is_array($result['output'] ?? null) ? $result['output'] : [];
                    $context['steps'][(string) $node['id']] = $output;
                    if (isset($result['contact']) && is_array($result['contact'])) {
                        $context['contact'] = $result['contact'];
                    }
                    if (isset($result['variables']) && is_array($result['variables'])) {
                        $context['variables'] = array_merge(is_array($context['variables'] ?? null) ? $context['variables'] : [], $result['variables']);
                    }
                    if (isset($result['webhook_response']) && is_array($result['webhook_response'])) {
                        $this->saveWebhookResponse($executionId, $result['webhook_response']);
                    }
                    $this->assertContextSize($context);
                    $branch = is_string($result['branch'] ?? null) ? $result['branch'] : 'default';
                    $outputItems = $this->outputItems($result, $output, $context);
                    $context = ExecutionContext::storeNode($context, $node, $outputItems, $branch);
                    $this->assertContextSize($context);
                    $nextNodeId = ($result['stop'] ?? false) === true
                        ? $this->dequeuePendingNode($context)
                        : $this->queueOutgoingNodes($workflow, (string) $node['id'], $branch, $context);
                    $execution['node_execution_count'] = $executedCount + 1;

                    if ($targetNodeId !== null && hash_equals($targetNodeId, (string) $node['id'])) {
                        $this->finishNodeLog($nodeLogId, 'succeeded', $output, $outputItems, null, null, $branch);
                        $this->updateProgress($executionId, null, $context, (int) $execution['node_execution_count']);
                        $this->finish($executionId, $automationId, 'succeeded', null);
                        return;
                    }
                    if (isset($result['wait_until']) && is_string($result['wait_until'])) {
                        $this->wait($executionId, (string) $node['id'], $nextNodeId, $result['wait_until'], $context, $nodeLogId, $output, $outputItems, $branch, (int) $execution['node_execution_count']);
                        return;
                    }
                    $this->finishNodeLog($nodeLogId, 'succeeded', $output, $outputItems, null, null, $branch);
                    if ($nextNodeId === null) {
                        $this->updateProgress($executionId, null, $context, (int) $execution['node_execution_count']);
                        $this->finishTargetAware($executionId, $automationId, $targetNodeId, (string) $node['id']);
                        return;
                    }
                    $this->updateProgress($executionId, $nextNodeId, $context, (int) $execution['node_execution_count']);
                    $nodeId = $nextNodeId;
                } catch (Throwable $exception) {
                    $message = $this->friendlyError($exception);
                    if (!isset($nodeLogId)) {
                        $nodeLogId = $this->startNodeLog($executionId, $node, $context, $attempt, $inputItems, (array) ($node['config'] ?? []), []);
                    }
                    $this->finishNodeLog($nodeLogId, 'failed', [], [], $message, $exception, 'error');
                    $settingsRetry = ($node['settings']['retryOnFail'] ?? false) === true;
                    $retryCount = $settingsRetry
                        ? max(1, min(9, (int) ($node['settings']['maxAttempts'] ?? 3) - 1))
                        : max(0, min(3, (int) ($node['config']['retry_count'] ?? 0)));
                    // Envios pelo WhatsApp são efeitos externos não reversíveis. Se a
                    // requisição expirar depois de aceita pelo provedor, repetir o node
                    // pode duplicar a mensagem. Falhe de forma explícita e deixe uma
                    // nova tentativa depender de ação consciente do operador.
                    $automaticRetryIsSafe = !in_array((string) ($node['type'] ?? ''), [
                        'whatsapp.send',
                        'whatsapp.send_group',
                        'whatsapp.send_community',
                    ], true);
                    if ($attempt <= $retryCount && $automaticRetryIsSafe) {
                        $baseDelay = $settingsRetry
                            ? max(1, min(3600, (int) ($node['settings']['retryDelaySeconds'] ?? 2)))
                            : max(5, min(3600, (int) ($node['config']['retry_delay_seconds'] ?? 30)));
                        $delay = $settingsRetry ? $baseDelay : $baseDelay * (2 ** ($attempt - 1));
                        $this->requeue($executionId, $nodeId, $context, (int) $execution['node_execution_count'], $delay, $message);
                        return;
                    }
                    if (($node['settings']['continueOnError'] ?? false) === true) {
                        $errorOutput = ['error' => true, 'message' => $message, 'node_id' => $nodeId];
                        $context['error'] = $errorOutput;
                        $context['steps'][$nodeId] = $errorOutput;
                        $context = ExecutionContext::storeNode($context, $node, [WorkflowItem::make($errorOutput)], 'default');
                        $nextNodeId = $this->queueOutgoingNodes($workflow, $nodeId, 'default', $context);
                        $execution['node_execution_count'] = $executedCount + 1;
                        if ($nextNodeId === null) {
                            $this->updateProgress($executionId, null, $context, (int) $execution['node_execution_count']);
                            $this->finishTargetAware($executionId, $automationId, $targetNodeId, $nodeId);
                            return;
                        }
                        $this->updateProgress($executionId, $nextNodeId, $context, (int) $execution['node_execution_count']);
                        $nodeId = $nextNodeId;
                        continue;
                    }
                    $errorNodeId = $this->queueExactOutgoingNodes($workflow, $nodeId, 'error', $context);
                    if ($errorNodeId !== null) {
                        $context['error'] = [
                            'node_id' => $nodeId,
                            'node_type' => (string) $node['type'],
                            'message' => $message,
                            'attempt' => $attempt,
                        ];
                        $execution['node_execution_count'] = $executedCount + 1;
                        $this->updateProgress($executionId, $errorNodeId, $context, (int) $execution['node_execution_count']);
                        $nodeId = $errorNodeId;
                        continue;
                    }
                    throw new RuntimeException($message, 0, $exception);
                }
            }
            if ($nodeId !== null) {
                $this->requeue($executionId, $nodeId, $context, (int) $execution['node_execution_count'], 1, null);
            }
        } catch (Throwable $exception) {
            $this->finish($executionId, $automationId, 'failed', $this->friendlyError($exception));
        }
    }

    /**
     * @param array<string,mixed> $workflow
     * @param array<mixed> $node
     * @param array<mixed> $context
     * @return array<mixed>
     */
    private function prepareNodeInput(array $workflow, array $node, array $context): array
    {
        if (str_starts_with((string) ($node['type'] ?? ''), 'trigger.')) {
            return $context;
        }
        $incoming = app(AutomationWorkflow::class)->incomingEdges($workflow, (string) $node['id']);
        if ($incoming === []) {
            return ExecutionContext::withInputItems($context, []);
        }
        if (($node['type'] ?? '') === 'data.merge') {
            $items = [];
            foreach ($incoming as $edge) {
                $items = array_merge($items, ExecutionContext::nodeItems($context, (string) $edge['source']));
            }
            return ExecutionContext::withInputItems($context, $items);
        }
        $sourceNodeId = (string) $incoming[0]['source'];
        return ExecutionContext::withInputItems($context, ExecutionContext::nodeItems($context, $sourceNodeId), $sourceNodeId);
    }

    /**
     * @param array<string,mixed> $workflow
     * @param array<mixed> $context
     */
    private function mergeInputsReady(array $workflow, string $nodeId, array $context): bool
    {
        $ports = [];
        foreach (app(AutomationWorkflow::class)->incomingEdges($workflow, $nodeId) as $edge) {
            $port = (string) ($edge['target_port'] ?? 'input_1');
            if (ExecutionContext::hasNode($context, (string) $edge['source'])) {
                $ports[$port] = true;
            }
        }
        return isset($ports['input_1'], $ports['input_2']);
    }

    /**
     * @param array<string,mixed> $workflow
     * @param array<mixed> $context
     * @param array<mixed> $config
     * @return array<mixed>
     */
    private function mergeConfigFromInputs(array $workflow, string $nodeId, array $context, array $config): array
    {
        $config['left'] = [];
        $config['right'] = [];
        foreach (app(AutomationWorkflow::class)->incomingEdges($workflow, $nodeId) as $edge) {
            $items = ExecutionContext::nodeItems($context, (string) $edge['source']);
            if (($edge['target_port'] ?? 'input_1') === 'input_2') {
                $config['right'] = $items;
            } else {
                $config['left'] = $items;
            }
        }
        return $config;
    }

    /**
     * @param array<string,mixed> $context
     * @return array<mixed>
     */
    private function pendingNodes(array $context): array
    {
        $pending = $context['_runtime']['pending_node_ids'] ?? [];
        return is_array($pending) ? array_values(array_filter($pending, fn (mixed $id): bool => is_string($id) && $id !== '')) : [];
    }

    /**
     * @param array<string,mixed> $context
     * @param array<mixed> $pending
     */
    private function storePendingNodes(array &$context, array $pending): void
    {
        $context['_runtime'] = is_array($context['_runtime'] ?? null) ? $context['_runtime'] : [];
        $context['_runtime']['pending_node_ids'] = array_values(array_unique($pending));
    }

    /** @param array<string,mixed> $context */
    private function dequeuePendingNode(array &$context): ?string
    {
        $pending = $this->pendingNodes($context);
        do {
            $next = array_shift($pending);
        } while (is_string($next) && ExecutionContext::hasNode($context, $next));
        $this->storePendingNodes($context, $pending);
        return is_string($next) && $next !== '' ? $next : null;
    }

    /**
     * @param array<string,mixed> $workflow
     * @param array<mixed> $context
     */
    private function queueOutgoingNodes(array $workflow, string $source, string $branch, array &$context): ?string
    {
        $pending = $this->pendingNodes($context);
        foreach (app(AutomationWorkflow::class)->nextNodeIds($workflow, $source, $branch) as $next) {
            if (!ExecutionContext::hasNode($context, $next) && !in_array($next, $pending, true)) {
                $pending[] = $next;
            }
        }
        $this->storePendingNodes($context, $pending);
        return $this->dequeuePendingNode($context);
    }

    /**
     * @param array<string,mixed> $workflow
     * @param array<mixed> $context
     */
    private function queueExactOutgoingNodes(array $workflow, string $source, string $branch, array &$context): ?string
    {
        $targets = [];
        foreach ((array) ($workflow['edges'] ?? []) as $edge) {
            if (is_array($edge) && ($edge['source'] ?? null) === $source && ($edge['branch'] ?? 'default') === $branch) {
                $targets[] = (string) $edge['target'];
            }
        }
        if ($targets === []) {
            return null;
        }
        $pending = $this->pendingNodes($context);
        foreach (array_reverse(array_values(array_unique($targets))) as $target) {
            if (!ExecutionContext::hasNode($context, $target)) {
                $pending = array_values(array_filter($pending, fn (string $queued): bool => $queued !== $target));
                array_unshift($pending, $target);
            }
        }
        $this->storePendingNodes($context, $pending);
        return $this->dequeuePendingNode($context);
    }

    /** @param array<string,mixed> $context */
    private function deferMergeNode(string $nodeId, array &$context): ?string
    {
        $pending = array_values(array_filter($this->pendingNodes($context), fn (string $queued): bool => $queued !== $nodeId));
        if ($pending === []) {
            $this->storePendingNodes($context, []);
            return null;
        }
        $pending[] = $nodeId;
        $this->storePendingNodes($context, $pending);
        return $this->dequeuePendingNode($context);
    }

    /**
     * @param array<string,mixed> $node
     * @param array<mixed> $context
     * @return array<mixed>
     * @param null|array<mixed> $resolvedConfig
     */
    private function executeNode(int $executionId, int $automationId, int $clientId, array $node, array $context, ?array $resolvedConfig = null, bool $singleItem = false, int $runIndex = 0): array
    {
        $type = (string) $node['type'];
        $config = $resolvedConfig ?? app(ExpressionEngine::class)->resolve($node['config'], $context, (string) $node['id'], 0);
        $inputItems = ExecutionContext::inputItems($context);
        $itemAwareTypes = ['data.edit_fields', 'data.set_variable', 'data.format_phone', 'data.format_text', 'data.format_date', 'data.format_number', 'data.math', 'data.json_parse'];
        if (!$singleItem && count($inputItems) > 1 && in_array($type, $itemAwareTypes, true)) {
            $items = [];
            foreach ($inputItems as $itemIndex => $inputItem) {
                $itemConfig = app(ExpressionEngine::class)->resolve($node['config'] ?? [], $context, (string) $node['id'], $itemIndex);
                $single = $this->executeNode($executionId, $automationId, $clientId, $node, $context, is_array($itemConfig) ? $itemConfig : [], true, $runIndex);
                $singleOutput = is_array($single['output'] ?? null) ? $single['output'] : [];
                $items[] = WorkflowItem::make($singleOutput, ['nodeId' => ExecutionContext::lastNodeId($context), 'item' => $itemIndex]);
            }
            return ['output' => ['items' => count($items)], 'items' => $items];
        }
        if (str_starts_with($type, 'trigger.')) {
            return ['output' => is_array($context['event'] ?? null) ? $context['event'] : []];
        }
        if (str_starts_with($type, 'google.')) {
            return app(GoogleNodeExecutor::class)->execute($type, $clientId, $config);
        }
        if ($type === 'contact.save') {
            $phone = app(ContactRepository::class)->normalizePhone((string) ($config['phone'] ?? ($context['event']['participant_phone'] ?? '')));
            $name = trim((string) ($config['name'] ?? ($context['event']['participant_name'] ?? '')));
            $email = trim((string) ($config['email'] ?? ''));
            if ($phone === null) {
                throw new LogicException('O telefone do contato está inválido.');
            }
            $contact = $this->upsertContact($clientId, $phone, $name, $email, (string) ($config['existing_policy'] ?? 'update'));
            foreach (array_slice((array) ($config['tags'] ?? []), 0, 20) as $tagName) {
                $this->assignContactTag($clientId, (int) $contact['id'], trim((string) $tagName), true);
            }
            return ['output' => $contact, 'contact' => $contact];
        }
        if ($type === 'contact.find' || $type === 'contact.exists') {
            $lookupBy = (string) ($config['lookup_by'] ?? 'phone');
            $lookupValue = $config['lookup_value'] ?? ($config['phone'] ?? ($context['contact']['phone'] ?? ''));
            $contact = $this->findContactBy($clientId, $lookupBy, $lookupValue);
            if ($type === 'contact.find') {
                return ['output' => ['found' => is_array($contact), 'contact' => is_array($contact) ? $contact : null], 'contact' => is_array($contact) ? $contact : []];
            }
            return ['output' => ['exists' => is_array($contact)], 'contact' => is_array($contact) ? $contact : [], 'branch' => is_array($contact) ? 'true' : 'false'];
        }
        if ($type === 'community.member' || $type === 'community.is_admin' || $type === 'community.list_members') {
            $targetType = ($config['target_type'] ?? 'community') === 'group' ? 'group' : 'community';
            $targetId = (string) ($config[$targetType === 'group' ? 'group_id' : 'community_id'] ?? '');
            $members = $this->targetMembers(
                $clientId,
                (int) ($config['account_id'] ?? 0),
                $targetType,
                $targetId,
            );
            if ($type === 'community.list_members') {
                $include = (string) ($config['include'] ?? 'all');
                $filtered = array_values(array_filter($members['members'], fn (array $member): bool => match ($include) {
                    'admins' => ($member['isAdmin'] ?? false) === true,
                    'members' => ($member['isAdmin'] ?? false) !== true,
                    default => true,
                }));
                $items = [];
                foreach ($filtered as $index => $member) {
                    $items[] = WorkflowItem::make($member, ['nodeId' => (string) $node['id'], 'item' => $index]);
                }
                return [
                    'output' => ['target_id' => $targetId, 'target_type' => $targetType, 'member_count' => count($filtered)],
                    'items' => $items,
                ];
            }
            $membership = $this->membershipFromMembers(
                $members,
                (string) ($config['participant'] ?? ($context['contact']['phone'] ?? $context['event']['participant_phone'] ?? '')),
            );
            $matches = $type === 'community.member' ? $membership['member'] : $membership['admin'];
            return ['output' => $membership, 'branch' => $matches ? 'true' : 'false'];
        }
        if ($type === 'tag.add' || $type === 'tag.remove') {
            $lookupBy = (string) ($config['contact_by'] ?? 'id');
            $lookupValue = $config['contact_value'] ?? ($context['contact'][$lookupBy] ?? $context['contact']['id'] ?? '');
            $contact = $this->findContactBy($clientId, $lookupBy, $lookupValue);
            $contactId = is_array($contact) ? (int) ($contact['id'] ?? 0) : 0;
            $tagName = trim((string) ($config['tag'] ?? ''));
            if ($contactId < 1 || $tagName === '' || mb_strlen($tagName) > 60) {
                throw new LogicException('Selecione um contato e uma tag válida.');
            }
            $tagId = $this->assignContactTag($clientId, $contactId, $tagName, $type === 'tag.add');
            return ['output' => ['contactId' => $contactId, 'tag_id' => $tagId, 'tag' => $tagName, 'action' => $type === 'tag.add' ? 'added' : 'removed']];
        }
        if ($type === 'logic.wait') {
            if (($config['mode'] ?? 'duration') === 'until') {
                return $this->waitUntilResult($config);
            }
            $multiplier = match ((string) ($config['unit'] ?? 'seconds')) {
                'minutes' => 60,
                'hours' => 3_600,
                'days' => 86_400,
                default => 1,
            };
            $seconds = max(1, min(31_536_000, (int) ($config['duration'] ?? $config['seconds'] ?? 60) * $multiplier));
            return ['output' => ['seconds' => $seconds], 'wait_until' => gmdate('Y-m-d H:i:s', time() + $seconds)];
        }
        if ($type === 'logic.wait_until') {
            return $this->waitUntilResult($config);
        }
        if ($type === 'logic.rate_limit') {
            $unitSeconds = match ((string) ($config['unit'] ?? 'seconds')) {
                'minutes' => 60,
                'hours' => 3_600,
                default => 1,
            };
            $window = max(1, min(86_400, (int) ($config['interval'] ?? $config['interval_seconds'] ?? 5) * $unitSeconds));
            $amount = max(1, min(1_000, (int) ($config['amount'] ?? 1)));
            $interval = max(1, (int) ceil($window / $amount));
            $key = trim((string) ($config['key'] ?? ($context['contact']['phone'] ?? 'global')));
            if ($key === '') {
                $key = 'global';
            }
            $slot = $this->reserveRateSlot($automationId, $clientId, $key, $interval);
            $output = ['key_hash' => hash('sha256', $key), 'amount' => $amount, 'window_seconds' => $window, 'interval_seconds' => $interval, 'slot_at' => gmdate(DATE_ATOM, $slot)];
            return $slot > time() ? ['output' => $output, 'wait_until' => gmdate('Y-m-d H:i:s', $slot)] : ['output' => $output];
        }
        if ($type === 'logic.if') {
            $results = [];
            foreach ($inputItems ?: [WorkflowItem::make([])] as $itemIndex => $_item) {
                $itemConfig = app(ExpressionEngine::class)->resolve($node['config'] ?? [], $context, (string) $node['id'], $itemIndex);
                $results[] = $this->conditionsMatch($itemConfig);
            }
            $matches = !in_array(false, $results, true);
            if (in_array(true, $results, true) && in_array(false, $results, true)) {
                throw new LogicException('Esta condição recebeu itens para os dois caminhos. Adicione Percorrer itens antes do IF para processá-los individualmente.');
            }
            return ['output' => ['result' => $matches, 'items' => count($results)], 'items' => $inputItems, 'branch' => $matches ? 'true' : 'false'];
        }
        if ($type === 'logic.filter') {
            $filtered = [];
            foreach ($inputItems ?: [WorkflowItem::make([])] as $itemIndex => $inputItem) {
                $itemConfig = app(ExpressionEngine::class)->resolve($node['config'] ?? [], $context, (string) $node['id'], $itemIndex);
                if ($this->conditionsMatch($itemConfig)) {
                    $filtered[] = $inputItem;
                }
            }
            return ['output' => ['matched' => count($filtered), 'received' => count($inputItems)], 'items' => $filtered, 'stop' => $filtered === []];
        }
        if ($type === 'logic.loop') {
            $limit = max(1, min(1000, (int) ($config['batch_size'] ?? 100)));
            $configuredItems = WorkflowItem::normalizeMany($config['items'] ?? []);
            if ($configuredItems !== []) {
                $inputItems = $configuredItems;
            }
            if (count($inputItems) > $limit * 100) {
                throw new LogicException('A coleção ultrapassa o limite seguro deste loop.');
            }
            return ['output' => ['items' => count($inputItems), 'batch_size' => $limit], 'items' => $inputItems, 'branch' => $inputItems === [] ? 'done' : 'loop'];
        }
        if ($type === 'logic.switch') {
            $value = $config['value'] ?? null;
            $cases = is_array($config['cases'] ?? null) ? array_slice($config['cases'], 0, 5) : [];
            foreach ($cases as $index => $case) {
                if (!is_array($case)) {
                    continue;
                }
                $operator = (string) ($case['operator'] ?? 'equals');
                if ($this->compare($value, $operator, $case['value'] ?? null)) {
                    return ['output' => ['value' => $value, 'matched_case' => $index + 1], 'branch' => 'case_' . ($index + 1)];
                }
            }
            return ['output' => ['value' => $value, 'matched_case' => null], 'branch' => 'default'];
        }
        if ($type === 'logic.deduplicate') {
            $key = trim((string) ($config['key'] ?? ''));
            if ($key === '') {
                throw new LogicException('Defina a chave usada para evitar duplicidade.');
            }
            $hash = hash('sha256', $key);
            if (($config['scope'] ?? 'execution') === 'execution') {
                $seen = false;
                foreach ((array) ($context['steps'] ?? []) as $step) {
                    if (is_array($step) && hash_equals((string) ($step['key_hash'] ?? ''), $hash)) {
                        $seen = true;
                        break;
                    }
                }
                return ['output' => ['new' => !$seen, 'key_hash' => $hash, 'scope' => 'execution'], 'stop' => $seen];
            }
            $expirationMultiplier = ($config['expiration_unit'] ?? 'days') === 'hours' ? 3_600 : 86_400;
            $ttl = max(60, min(31_536_000, (int) ($config['expiration'] ?? 1) * $expirationMultiplier));
            $new = $this->deduplicate($automationId, $clientId, $hash, $ttl);
            return ['output' => ['new' => $new, 'key_hash' => $hash, 'scope' => 'persistent'], 'stop' => !$new];
        }
        if ($type === 'logic.noop') {
            return ['output' => ['passed' => true, 'items' => count($inputItems)], 'items' => $inputItems];
        }
        if ($type === 'logic.stop') {
            return ['output' => ['reason' => mb_substr((string) ($config['reason'] ?? 'Automação encerrada'), 0, 240)], 'stop' => true];
        }
        if ($type === 'webhook.respond') {
            $statusCode = max(200, min(599, (int) ($config['status_code'] ?? 200)));
            $contentType = (string) ($config['content_type'] ?? 'application/json');
            if (!in_array($contentType, ['application/json', 'text/plain'], true)) {
                throw new LogicException('O tipo de conteúdo da resposta não é permitido.');
            }
            $bodyValue = $config['body'] ?? '';
            if ($contentType === 'application/json') {
                if (is_array($bodyValue)) {
                    $body = app(AutomationRepository::class)->json($bodyValue);
                } else {
                    $body = trim((string) $bodyValue);
                    if ($body === '') {
                        $body = '{}';
                    }
                    json_decode($body, true, 24, JSON_THROW_ON_ERROR);
                }
            } else {
                $body = is_scalar($bodyValue) ? (string) $bodyValue : app(AutomationRepository::class)->json($bodyValue);
            }
            if (strlen($body) > 262_144) {
                throw new LogicException('A resposta do webhook ultrapassa 256 KB.');
            }
            $headers = [];
            foreach ((array) ($config['headers'] ?? []) as $name => $value) {
                if (!is_string($name) || preg_match('/^(?:x-[a-z0-9-]+|cache-control|content-language)$/i', $name) !== 1
                    || (!is_scalar($value) && $value !== null) || preg_match('/[\r\n]/', (string) $value) === 1) {
                    throw new LogicException('Um cabeçalho da resposta não é permitido.');
                }
                $headers[$name] = (string) $value;
            }
            $response = ['status_code' => $statusCode, 'content_type' => $contentType, 'headers' => $headers, 'body' => $body];
            $runtimeMode = (string) ($context['_runtime']['mode'] ?? '');
            return [
                'output' => ['status_code' => $statusCode, 'content_type' => $contentType, 'body_bytes' => strlen($body), 'delivered' => in_array($runtimeMode, ['production', 'webhook_test'], true)],
                'webhook_response' => $response,
                'stop' => true,
            ];
        }
        if ($type === 'data.edit_fields') {
            $rawFields = is_array($config['fields'] ?? null) ? array_slice($config['fields'], 0, 30, true) : [];
            $fields = [];
            if (array_is_list($rawFields)) {
                foreach ($rawFields as $field) {
                    if (!is_array($field)) {
                        continue;
                    }
                    $name = trim((string) ($field['name'] ?? ''));
                    if ($name === '' || preg_match('/^[A-Za-z_][A-Za-z0-9_.-]{0,63}$/', $name) !== 1) {
                        continue;
                    }
                    $fields[$name] = $this->castFieldValue($field['value'] ?? null, (string) ($field['valueType'] ?? 'auto'));
                }
            } else {
                $fields = $rawFields;
            }
            // Edit Fields constrói um novo item. Os dados recebidos continuam
            // disponíveis nas expressões, mas não vazam automaticamente para
            // a saída do node.
            return ['output' => $fields, 'variables' => $fields];
        }
        if ($type === 'data.merge') {
            $left = WorkflowItem::normalizeMany($config['left'] ?? []);
            $right = WorkflowItem::normalizeMany($config['right'] ?? []);
            $mode = (string) ($config['mode'] ?? 'append');
            if ($mode === 'position') {
                $items = [];
                $length = max(count($left), count($right));
                for ($index = 0; $index < $length; $index++) {
                    $leftJson = is_array($left[$index]['json'] ?? null) ? $left[$index]['json'] : [];
                    $rightJson = is_array($right[$index]['json'] ?? null) ? $right[$index]['json'] : [];
                    $items[] = WorkflowItem::make(array_merge($leftJson, $rightJson), ['item' => $index]);
                }
            } elseif ($mode === 'key') {
                $leftKey = trim((string) ($config['left_key'] ?? ''));
                $rightKey = trim((string) ($config['right_key'] ?? ''));
                if ($leftKey === '' || $rightKey === '') {
                    throw new LogicException('Informe as chaves usadas para mesclar os dados.');
                }
                $rightIndex = [];
                foreach ($right as $rightItem) {
                    $json = is_array($rightItem['json'] ?? null) ? $rightItem['json'] : [];
                    $rightIndex[(string) $this->pathValue($json, $rightKey)] = $json;
                }
                $items = [];
                foreach ($left as $index => $leftItem) {
                    $json = is_array($leftItem['json'] ?? null) ? $leftItem['json'] : [];
                    $items[] = WorkflowItem::make(array_merge($json, $rightIndex[(string) $this->pathValue($json, $leftKey)] ?? []), ['item' => $index]);
                }
            } else {
                $items = array_values(array_merge($left, $right));
            }
            return ['output' => ['items' => count($items), 'mode' => $mode], 'items' => $items];
        }
        if ($type === 'data.set_variable') {
            $outputName = $this->variableName((string) ($config['output'] ?? 'valor'));
            $value = $config['value'] ?? null;
            return ['output' => [$outputName => $value], 'variables' => [$outputName => $value]];
        }
        if ($type === 'data.format_phone') {
            $rawPhone = preg_replace('/\D+/', '', (string) ($config['phone'] ?? '')) ?? '';
            if (($config['add_country'] ?? true) === true && strlen($rawPhone) >= 10 && strlen($rawPhone) <= 11) {
                $rawPhone = (string) ($config['country'] ?? '55') . $rawPhone;
            }
            $phone = app(ContactRepository::class)->normalizePhone($rawPhone);
            if ($phone === null) {
                throw new LogicException('O telefone não pôde ser normalizado.');
            }
            $formatted = ($config['format'] ?? 'e164') === 'display' ? app(ContactRepository::class)->displayPhone($phone) : $phone;
            $outputName = $this->variableName((string) ($config['output'] ?? 'telefoneFormatado'));
            return ['output' => [$outputName => $formatted, 'normalized' => $phone], 'variables' => [$outputName => $formatted]];
        }
        if ($type === 'data.format_text') {
            $value = (string) ($config['value'] ?? '');
            $operation = (string) ($config['operation'] ?? 'trim');
            $formatted = match ($operation) {
                'upper' => mb_strtoupper($value),
                'lower' => mb_strtolower($value),
                'title' => mb_convert_case(mb_strtolower($value), MB_CASE_TITLE),
                'replace' => str_replace((string) ($config['search'] ?? ''), (string) ($config['replacement'] ?? ''), $value),
                'remove' => str_replace((string) ($config['search'] ?? ''), '', $value),
                'limit' => mb_substr($value, 0, max(1, (int) ($config['limit'] ?? 1))),
                'normalize_spaces' => trim(preg_replace('/\s+/u', ' ', $value) ?? $value),
                default => trim(preg_replace('/\s+/u', ' ', $value) ?? $value),
            };
            $outputName = $this->variableName((string) ($config['output'] ?? 'texto'));
            return ['output' => [$outputName => $formatted], 'variables' => [$outputName => $formatted]];
        }
        if ($type === 'data.format_date') {
            try {
                $sourceTimezone = new DateTimeZone((string) ($config['source_timezone'] ?? 'UTC'));
                $targetTimezone = new DateTimeZone((string) ($config['target_timezone'] ?? 'America/Sao_Paulo'));
                $date = new DateTimeImmutable((string) ($config['value'] ?? 'now'), $sourceTimezone);
            } catch (Throwable) {
                throw new LogicException('A data ou o fuso horário informado não pôde ser interpretado.');
            }
            $operation = (string) ($config['operation'] ?? 'format');
            if (in_array($operation, ['add', 'subtract'], true)) {
                $amount = max(1, (int) ($config['amount'] ?? 1));
                $unit = match ((string) ($config['amount_unit'] ?? 'minutes')) {
                    'hours' => 'hours', 'days' => 'days', default => 'minutes'
                };
                $date = $date->modify(($operation === 'subtract' ? '-' : '+') . $amount . ' ' . $unit);
            }
            $format = (string) ($config['format'] ?? 'd/m/Y H:i:s');
            if ($format === 'custom') {
                $format = (string) ($config['custom_format'] ?? 'd/m/Y H:i:s');
            }
            if ($format === '' || strlen($format) > 40 || preg_match('/[\x00-\x1F]/', $format) === 1) {
                throw new LogicException('O formato de data é inválido.');
            }
            $formatted = $date->setTimezone($targetTimezone)->format($format);
            $outputName = $this->variableName((string) ($config['output'] ?? 'data'));
            return ['output' => [$outputName => $formatted], 'variables' => [$outputName => $formatted]];
        }
        if ($type === 'data.format_number') {
            $value = filter_var($config['value'] ?? null, FILTER_VALIDATE_FLOAT);
            if ($value === false) {
                throw new LogicException('O valor informado não é um número válido.');
            }
            $precision = max(0, min(8, (int) ($config['precision'] ?? 2)));
            $operation = (string) ($config['operation'] ?? 'decimals');
            $formatted = match ($operation) {
                'currency' => (($config['currency'] ?? 'BRL') === 'BRL' ? 'R$ ' : (string) ($config['currency'] ?? 'USD') . ' ') . number_format((float) $value, $precision, ',', '.'),
                'percent' => number_format((float) $value * 100, $precision, ',', '.') . '%',
                'separator' => number_format((float) $value, $precision, ',', '.'),
                'number' => (float) $value,
                default => round((float) $value, $precision),
            };
            $outputName = $this->variableName((string) ($config['output'] ?? 'numeroFormatado'));
            return ['output' => [$outputName => $formatted], 'variables' => [$outputName => $formatted]];
        }
        if ($type === 'data.math') {
            $left = filter_var($config['left'] ?? null, FILTER_VALIDATE_FLOAT);
            $operation = (string) ($config['operation'] ?? 'add');
            $right = $operation === 'round' ? 0.0 : filter_var($config['right'] ?? null, FILTER_VALIDATE_FLOAT);
            if ($left === false || $right === false) {
                throw new LogicException('Use dois valores numéricos no cálculo.');
            }
            if (in_array($operation, ['divide', 'percent'], true) && (float) $right === 0.0) {
                throw new LogicException('Não é possível dividir por zero.');
            }
            $result = match ($operation) {
                'subtract' => (float) $left - (float) $right,
                'multiply' => (float) $left * (float) $right,
                'divide' => (float) $left / (float) $right,
                'percent' => ((float) $left / (float) $right) * 100,
                'round' => round((float) $left),
                'min' => min((float) $left, (float) $right),
                'max' => max((float) $left, (float) $right),
                default => (float) $left + (float) $right,
            };
            $precision = max(0, min(8, (int) ($config['precision'] ?? 2)));
            $result = round($result, $precision);
            $outputName = $this->variableName((string) ($config['output'] ?? 'resultado'));
            return ['output' => [$outputName => $result], 'variables' => [$outputName => $result]];
        }
        if ($type === 'data.json_parse') {
            $json = (string) ($config['value'] ?? '');
            if (strlen($json) > 131_072) {
                throw new LogicException('O JSON ultrapassa o limite de 128 KB.');
            }
            try {
                $decoded = json_decode($json, true, 24, JSON_THROW_ON_ERROR);
            } catch (JsonException) {
                throw new LogicException('O texto informado não é um JSON válido.');
            }
            if (($config['replace_item'] ?? false) === true) {
                $output = is_array($decoded) ? $decoded : ['value' => $decoded];
                return ['output' => $output];
            }
            $outputName = $this->variableName((string) ($config['output'] ?? 'parsed'));
            return ['output' => [$outputName => $decoded], 'variables' => [$outputName => $decoded]];
        }
        if ($type === 'data.unique_id') {
            $bytes = random_bytes(16);
            $bytes[6] = chr((ord($bytes[6]) & 0x0f) | 0x40);
            $bytes[8] = chr((ord($bytes[8]) & 0x3f) | 0x80);
            $uuid = vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($bytes), 4));
            $outputName = $this->variableName((string) ($config['output'] ?? 'id_unico'));
            return ['output' => [$outputName => $uuid], 'variables' => [$outputName => $uuid]];
        }
        if ($type === 'whatsapp.connected') {
            $accountId = (int) ($config['account_id'] ?? 0);
            $sql = 'SELECT id, display_name, phone_number, connection_status FROM whatsapp_accounts WHERE client_id = :client_id';
            $parameters = ['client_id' => $clientId];
            if ($accountId > 0) {
                $sql .= ' AND id = :account_id';
                $parameters['account_id'] = $accountId;
            }
            $sql .= ' ORDER BY id ASC LIMIT 1';
            $statement = LegacyDb::connection()->prepare($sql);
            $statement->execute($parameters);
            $account = $statement->fetch();
            $connected = is_array($account) && (string) $account['connection_status'] === 'connected';
            $connectionId = is_array($account) ? (int) $account['id'] : null;
            $phone = is_array($account) ? (string) ($account['phone_number'] ?? '') : null;
            return ['output' => [
                'connected' => $connected,
                'connectionId' => $connectionId,
                'phone' => $phone,
                'status' => $connected ? 'connected' : 'disconnected',
                // Chaves antigas permanecem durante a migração de expressions.
                'account_id' => $connectionId,
                'number' => is_array($account) ? (string) ($account['display_name'] ?: $account['phone_number']) : null,
            ], 'branch' => $connected ? 'true' : 'false'];
        }
        if (in_array($type, ['whatsapp.send', 'whatsapp.send_group', 'whatsapp.send_community'], true)) {
            $operationId = 'automation:' . $executionId . ':' . substr(hash('sha256', (string) ($node['id'] ?? '') . ':' . $runIndex), 0, 32);
            $account = $this->connectedAccount($clientId, (int) ($config['account_id'] ?? 0));
            $messageType = (string) ($config['message_type'] ?? 'text');
            $message = trim((string) ($messageType === 'text' ? ($config['message'] ?? '') : ($config['caption'] ?? '')));
            $media = $messageType === 'text' ? null : trim((string) ($config['media'] ?? ''));
            $filename = $messageType === 'document' ? trim((string) ($config['filename'] ?? '')) : null;
            if (!in_array($messageType, ['text', 'image', 'video', 'audio', 'document'], true)) {
                throw new LogicException('Escolha um tipo de mensagem compatível com o WhatsApp.');
            }
            if (mb_strlen($message) > 4_000) {
                throw new LogicException('A mensagem do WhatsApp ultrapassa 4.000 caracteres.');
            }
            if ($type === 'whatsapp.send') {
                $recipient = app(ContactRepository::class)->normalizePhone((string) ($config['recipient'] ?? ($context['contact']['phone'] ?? '')));
                if ($recipient === null || ($message === '' && $media === null)) {
                    throw new LogicException('Revise o destinatário e a mensagem do WhatsApp.');
                }
                $result = app(WhatsAppConnector::class)->sendDirectMessage((string) $account['connection_id'], $recipient, $message, (string) ($media ?? ''), $messageType, $filename, $operationId);
                $confirmed = is_array($result) && ($result['status'] ?? null) === 'sent' && is_string($result['messageId'] ?? null) && $result['messageId'] !== '';
                if (!$confirmed) {
                    throw new RuntimeException('O WhatsApp não confirmou o envio. Verifique a operação ' . $operationId . ' antes de tentar novamente.');
                }
                $messageId = $result['messageId'];
                return ['output' => [
                    'messageId' => $messageId,
                    'to' => $recipient,
                    'type' => $messageType,
                    'status' => 'sent',
                    'connection' => (string) ($account['display_name'] ?? ''),
                ]];
            }
            $targetId = trim((string) ($config[$type === 'whatsapp.send_group' ? 'group_id' : 'community_id'] ?? ''));
            if (preg_match('/^[0-9A-Za-z_.:-]+@g\.us$/', $targetId) !== 1 || ($message === '' && $media === null)) {
                throw new LogicException('Revise o destino e o conteúdo da mensagem do WhatsApp.');
            }
            $result = $type === 'whatsapp.send_group'
                ? app(WhatsAppConnector::class)->sendGroupMessage((string) $account['connection_id'], $targetId, $message, $media, $messageType, $filename, $operationId)
                : app(WhatsAppConnector::class)->sendCommunityAnnouncement((string) $account['connection_id'], $targetId, $message, $media, $messageType, $filename, $operationId);
            if (!is_array($result) || ($result['status'] ?? null) !== 'sent' || !is_string($result['messageId'] ?? null) || $result['messageId'] === '') {
                throw new RuntimeException('O WhatsApp não confirmou o envio. Verifique a operação ' . $operationId . ' antes de tentar novamente.');
            }
            return ['output' => [
                'messageId' => $result['messageId'],
                ($type === 'whatsapp.send_group' ? 'groupId' : 'communityId') => $targetId,
                'type' => $messageType,
                'status' => 'sent',
                'connection' => (string) ($account['display_name'] ?? ''),
            ]];
        }
        if ($type === 'http.request' || $type === 'webhook.send') {
            $headers = is_array($config['headers'] ?? null) ? $config['headers'] : [];
            $method = $type === 'webhook.send' ? 'POST' : (string) ($config['method'] ?? 'GET');
            if ($type === 'webhook.send' && !isset($headers['Content-Type'])) {
                $headers['Content-Type'] = 'application/json';
            }
            $url = (string) ($config['url'] ?? '');
            if ($type === 'http.request' && is_array($config['query'] ?? null) && $config['query'] !== []) {
                $query = http_build_query($config['query'], '', '&', PHP_QUERY_RFC3986);
                $url .= (str_contains($url, '?') ? '&' : '?') . $query;
            }
            if (($config['authentication'] ?? 'none') === 'header') {
                $name = trim((string) ($config['auth_header_name'] ?? 'X-API-Key'));
                if (preg_match('/^(?:x-[a-z0-9-]+|authorization)$/i', $name) !== 1) {
                    throw new LogicException('Use um header de autenticação válido.');
                }
                $headers[$name] = (string) ($config['auth_header_value'] ?? '');
            } elseif (($config['authentication'] ?? 'none') === 'basic') {
                $headers['Authorization'] = 'Basic ' . base64_encode((string) ($config['auth_username'] ?? '') . ':' . (string) ($config['auth_password'] ?? ''));
            }
            $body = isset($config['body']) ? (string) $config['body'] : null;
            if ($type === 'http.request' && in_array((string) ($config['body_type'] ?? 'none'), ['form', 'urlencoded'], true)) {
                $body = http_build_query((array) ($config['body_fields'] ?? []), '', '&', PHP_QUERY_RFC3986);
                $headers['Content-Type'] = 'application/x-www-form-urlencoded';
            } elseif ($type === 'http.request' && ($config['body_type'] ?? 'none') === 'json') {
                json_decode((string) $body, true, 24, JSON_THROW_ON_ERROR);
                $headers['Content-Type'] = 'application/json';
            } elseif ($type === 'http.request' && ($config['body_type'] ?? 'none') === 'none') {
                $body = null;
            }
            $result = app(AutomationHttpClient::class)->request($method, $url, array_map('strval', $headers), $body, (int) ($config['timeout'] ?? 15), true);
            if ((int) $result['status'] >= 400) {
                throw new RuntimeException('A API externa respondeu com status ' . (int) $result['status'] . '.');
            }
            return ['output' => ['response' => $result]];
        }
        throw new LogicException('Esta etapa ainda não possui um executor publicado.');
    }

    /** @return array{id:int,connection_id:string,display_name:string} */
    private function connectedAccount(int $clientId, int $accountId = 0): array
    {
        $sql = "SELECT id, connection_id, display_name FROM whatsapp_accounts WHERE client_id = :client_id AND connection_status = 'connected'";
        $parameters = ['client_id' => $clientId];
        if ($accountId > 0) {
            $sql .= ' AND id = :account_id';
            $parameters['account_id'] = $accountId;
        }
        $sql .= ' ORDER BY id ASC LIMIT 1';
        $statement = LegacyDb::connection()->prepare($sql);
        $statement->execute($parameters);
        $account = $statement->fetch();
        if (!is_array($account)) {
            throw new LogicException('Nenhum número conectado está disponível para esta etapa.');
        }
        return ['id' => (int) $account['id'], 'connection_id' => (string) $account['connection_id'], 'display_name' => (string) ($account['display_name'] ?? '')];
    }

    /** @return array{target_id:string,target_type:string,members:list<array<string,mixed>>} */
    private function targetMembers(int $clientId, int $accountId, string $targetType, string $targetId): array
    {
        $targetId = trim($targetId);
        if ($targetId === '' || strlen($targetId) > 100 || preg_match('/^[0-9A-Za-z_.:-]+@g\.us$/', $targetId) !== 1) {
            throw new LogicException('Revise o Grupo ou a Comunidade usados na consulta.');
        }
        $account = $this->connectedAccount($clientId, $accountId);
        $result = $targetType === 'group'
            ? app(WhatsAppConnector::class)->groupMetadata($account['connection_id'], $targetId)
            : app(WhatsAppConnector::class)->communityMembers($account['connection_id'], $targetId);
        if (!is_array($result) || !is_array($result['members'] ?? null)) {
            throw new RuntimeException('O WhatsApp não confirmou os membros do destino.');
        }
        return ['target_id' => $targetId, 'target_type' => $targetType, 'members' => array_values(array_filter($result['members'], 'is_array'))];
    }

    /**
     * @param array{target_id:string,target_type:string,members:list<array<string,mixed>>} $targetMembers
     * @return array<mixed>
     */
    private function membershipFromMembers(array $targetMembers, string $participant): array
    {
        $phone = app(ContactRepository::class)->normalizePhone($participant);
        if ($phone === null) {
            throw new LogicException('O telefone usado na verificação é inválido.');
        }
        foreach ($targetMembers['members'] as $member) {
            if (is_array($member) && hash_equals($phone, (string) ($member['phone'] ?? ''))) {
                return ['member' => true, 'admin' => ($member['isAdmin'] ?? false) === true, 'phone' => $phone, 'target_id' => $targetMembers['target_id'], 'target_type' => $targetMembers['target_type']];
            }
        }
        return ['member' => false, 'admin' => false, 'phone' => $phone, 'target_id' => $targetMembers['target_id'], 'target_type' => $targetMembers['target_type']];
    }

    /** Reserva slots serializados por chave. Retorna o instante UTC em que esta execução pode prosseguir. */
    private function reserveRateSlot(int $automationId, int $clientId, string $key, int $interval): int
    {
        $pdo = LegacyDb::connection();
        $dedupeKey = hash('sha256', 'rate:' . $key);
        $now = time();
        LegacyDb::begin();
        try {
            $suffix = LegacyDb::supportsForUpdate() ? ' FOR UPDATE' : '';
            $select = $pdo->prepare('SELECT expires_at FROM automation_deduplication WHERE automation_id = :automation_id AND dedupe_key = :dedupe_key' . $suffix);
            $select->execute(['automation_id' => $automationId, 'dedupe_key' => $dedupeKey]);
            $existing = $select->fetchColumn();
            $slot = is_string($existing) ? max($now, (int) strtotime($existing . ' UTC')) : $now;
            $nextAvailable = gmdate('Y-m-d H:i:s', $slot + $interval);
            $write = $pdo->prepare(
                'INSERT INTO automation_deduplication (automation_id, client_id, dedupe_key, expires_at) '
                . 'VALUES (:automation_id, :client_id, :dedupe_key, :expires_at) '
                . 'ON CONFLICT(automation_id, dedupe_key) DO UPDATE SET client_id = excluded.client_id, expires_at = excluded.expires_at'
            );
            $write->execute(['automation_id' => $automationId, 'client_id' => $clientId, 'dedupe_key' => $dedupeKey, 'expires_at' => $nextAvailable]);
            LegacyDb::commit();
            return $slot;
        } catch (Throwable $exception) {
            if ($pdo->inTransaction()) {
                LegacyDb::rollBack();
            }
            throw $exception;
        }
    }

    /**
     * @param array<string,mixed> $config
     * @return array<mixed>
     */
    private function waitUntilResult(array $config): array
    {
        try {
            $timezone = new DateTimeZone((string) ($config['timezone'] ?? 'America/Sao_Paulo'));
            $target = new DateTimeImmutable((string) ($config['datetime'] ?? ''), $timezone);
        } catch (Throwable) {
            throw new LogicException('A data definida para a espera é inválida.');
        }
        $utc = $target->setTimezone(new DateTimeZone('UTC'));
        if ($utc->getTimestamp() <= time()) {
            return ['output' => ['resume_at' => $utc->format(DATE_ATOM), 'already_due' => true]];
        }
        if ($utc->getTimestamp() > time() + 31_536_000) {
            throw new LogicException('A espera não pode ultrapassar um ano.');
        }
        return ['output' => ['resume_at' => $utc->format(DATE_ATOM)], 'wait_until' => $utc->format('Y-m-d H:i:s')];
    }

    /** @param array<string,mixed> $config */
    private function conditionsMatch(array $config): bool
    {
        $conditions = is_array($config['conditions'] ?? null) ? $config['conditions'] : [];
        if ($conditions === []) {
            return $this->compare($config['left'] ?? null, (string) ($config['operator'] ?? 'equals'), $config['right'] ?? null);
        }
        $results = [];
        foreach (array_slice($conditions, 0, 20) as $condition) {
            if (!is_array($condition)) {
                continue;
            }
            $results[] = $this->compare($condition['left'] ?? null, (string) ($condition['operator'] ?? 'equals'), $condition['right'] ?? null);
        }
        if ($results === []) {
            return false;
        }
        return ($config['combine'] ?? 'and') === 'or' ? in_array(true, $results, true) : !in_array(false, $results, true);
    }

    private function castFieldValue(mixed $value, string $type): mixed
    {
        return match ($type) {
            'string' => is_scalar($value) || $value === null ? (string) $value : app(AutomationRepository::class)->json($value),
            'number' => is_numeric($value) ? (float) $value : 0,
            'boolean' => filter_var($value, FILTER_VALIDATE_BOOL),
            'object' => is_array($value) ? $value : (is_string($value) ? (json_decode($value, true) ?: []) : []),
            'array' => is_array($value) ? array_values($value) : (is_string($value) ? (json_decode($value, true) ?: []) : []),
            default => $value,
        };
    }

    /** @param array<string,mixed> $value */
    private function pathValue(array $value, string $path): mixed
    {
        $current = $value;
        foreach (explode('.', $path) as $segment) {
            if (!is_array($current) || !array_key_exists($segment, $current)) {
                return null;
            }
            $current = $current[$segment];
        }
        return $current;
    }

    private function variableName(string $name): string
    {
        if (preg_match('/^[a-zA-Z][a-zA-Z0-9_]{0,63}$/', $name) !== 1) {
            throw new LogicException('O nome da variável de saída é inválido.');
        }
        return $name;
    }

    private function consumeOperation(int $clientId): bool
    {
        $pdo = LegacyDb::connection();
        // Preserve usage telemetry, without consulting billing or applying a monthly paid-plan cap.
        $q = $pdo->prepare('INSERT INTO automation_usage(client_id,billing_period,included_operations,used_operations) VALUES(?,?,0,1) ON CONFLICT(client_id,billing_period) DO UPDATE SET used_operations=automation_usage.used_operations+1,updated_at=CURRENT_TIMESTAMP');
        $q->execute([$clientId,gmdate('Y-m')]);
        return true;
    }

    /** @return array<string,mixed> */
    private function upsertContact(int $clientId, string $phone, string $name, string $email = '', string $policy = 'update'): array
    {
        $name = trim(preg_replace('/\s+/u', ' ', $name) ?? '');
        if (mb_strlen($name) > 120 || preg_match('/[\p{C}]/u', $name) === 1) {
            $name = '';
        }
        $email = mb_strtolower(trim($email));
        if ($email !== '' && (filter_var($email, FILTER_VALIDATE_EMAIL) === false || mb_strlen($email) > 190)) {
            throw new LogicException('O e-mail do contato está inválido.');
        }
        $pdo = LegacyDb::connection();
        $existing = $this->findContact($clientId, $phone);
        $keepExisting = is_array($existing) && $policy === 'keep';
        $hasEmail = $this->contactsHaveEmailColumn();
        if (is_array($existing)) {
            $canonical = PhoneIdentity::preferredCanonical((string) $existing['phone'], $phone);
            if (!$keepExisting) {
                $assignments = [
                    'name = COALESCE(NULLIF(:name, \'\'), name)',
                    'phone = :phone',
                    'phone_normalized = :normalized',
                    'updated_at = CURRENT_TIMESTAMP',
                ];
                if ($hasEmail) {
                    array_splice($assignments, 1, 0, ['email = COALESCE(NULLIF(:email, \'\'), email)']);
                }
                $update = $pdo->prepare('UPDATE contacts SET ' . implode(', ', $assignments) . ' WHERE id = :id AND client_id = :client_id');
                $parameters = [
                    'id' => (int) $existing['id'],
                    'client_id' => $clientId,
                    'name' => $name,
                    'phone' => app(ContactRepository::class)->displayPhone($canonical),
                    'normalized' => $canonical,
                ];
                if ($hasEmail) {
                    $parameters['email'] = $email;
                }
                $update->execute($parameters);
            }
            $contact = $this->findContact($clientId, $canonical);
            if (!is_array($contact)) {
                throw new RuntimeException('O contato não pôde ser atualizado.');
            }
            $contact['created'] = false;
            $contact['updated'] = !$keepExisting;
            return $contact;
        }
        $display = app(ContactRepository::class)->displayPhone($phone);
        if ($hasEmail) {
            $insert = $pdo->prepare(
                'INSERT INTO contacts (client_id, name, email, phone, phone_normalized) VALUES (:client_id, :name, :email, :phone, :normalized) '
                . ($keepExisting
                    ? 'ON CONFLICT(client_id, phone_normalized) DO NOTHING'
                    : 'ON CONFLICT(client_id, phone_normalized) DO UPDATE SET name = CASE WHEN excluded.name IS NULL OR excluded.name = \'\' THEN contacts.name ELSE excluded.name END, email = CASE WHEN excluded.email IS NULL OR excluded.email = \'\' THEN contacts.email ELSE excluded.email END, phone = excluded.phone, updated_at = CURRENT_TIMESTAMP')
            );
        } else {
            $insert = $pdo->prepare(
                'INSERT INTO contacts (client_id, name, phone, phone_normalized) VALUES (:client_id, :name, :phone, :normalized) '
                . ($keepExisting
                    ? 'ON CONFLICT(client_id, phone_normalized) DO NOTHING'
                    : 'ON CONFLICT(client_id, phone_normalized) DO UPDATE SET name = CASE WHEN excluded.name IS NULL OR excluded.name = \'\' THEN contacts.name ELSE excluded.name END, phone = excluded.phone, updated_at = CURRENT_TIMESTAMP')
            );
        }
        $parameters = ['client_id' => $clientId, 'name' => $name === '' ? null : $name, 'phone' => $display, 'normalized' => $phone];
        if ($hasEmail) {
            $parameters['email'] = $email === '' ? null : $email;
        }
        $insert->execute($parameters);
        $contact = $this->findContact($clientId, $phone);
        if (!is_array($contact)) {
            throw new RuntimeException('O contato não pôde ser salvo.');
        }
        $contact['created'] = true;
        $contact['updated'] = false;
        return $contact;
    }

    /** @return array<string,mixed>|false */
    private function findContact(int $clientId, string $phone): array|false
    {
        $emailColumn = $this->contactsHaveEmailColumn() ? 'email' : 'NULL AS email';
        $phones = PhoneIdentity::equivalents($phone);
        if ($phones === []) {
            return false;
        }
        $placeholders = implode(',', array_fill(0, count($phones), '?'));
        $statement = LegacyDb::connection()->prepare(
            'SELECT id, name, ' . $emailColumn . ', phone, phone_normalized FROM contacts '
            . 'WHERE client_id = ? AND phone_normalized IN (' . $placeholders . ') '
            . 'ORDER BY CASE WHEN LENGTH(phone_normalized) = 13 THEN 0 ELSE 1 END, id ASC LIMIT 1'
        );
        $statement->execute([$clientId, ...$phones]);
        $contact = $statement->fetch();
        if (is_array($contact)) {
            $contact['phone'] = (string) $contact['phone_normalized'];
            unset($contact['phone_normalized']);
        }
        return $contact;
    }

    /** @return array<string,mixed>|false */
    private function findContactBy(int $clientId, string $lookupBy, mixed $value): array|false
    {
        if ($lookupBy === 'phone') {
            $phone = app(ContactRepository::class)->normalizePhone((string) $value);
            return $phone === null ? false : $this->findContact($clientId, $phone);
        }
        if ($lookupBy === 'email') {
            if (!$this->contactsHaveEmailColumn()) {
                return false;
            }
            $email = mb_strtolower(trim((string) $value));
            if ($email === '' || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
                return false;
            }
            $statement = LegacyDb::connection()->prepare('SELECT id, name, email, phone, phone_normalized FROM contacts WHERE client_id = :client_id AND email = :email LIMIT 1');
            $statement->execute(['client_id' => $clientId, 'email' => $email]);
            $contact = $statement->fetch();
            if (!is_array($contact)) {
                return false;
            }
            $contact['phone'] = (string) $contact['phone_normalized'];
            unset($contact['phone_normalized']);
            return $contact;
        }
        if ($lookupBy !== 'id') {
            return false;
        }
        $id = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if (!is_int($id)) {
            return false;
        }
        $emailColumn = $this->contactsHaveEmailColumn() ? 'email' : 'NULL AS email';
        $statement = LegacyDb::connection()->prepare('SELECT id, name, ' . $emailColumn . ', phone, phone_normalized FROM contacts WHERE client_id = :client_id AND id = :id LIMIT 1');
        $statement->execute(['client_id' => $clientId, 'id' => $id]);
        $contact = $statement->fetch();
        if (!is_array($contact)) {
            return false;
        }
        $contact['phone'] = (string) $contact['phone_normalized'];
        unset($contact['phone_normalized']);
        return $contact;
    }

    private function contactsHaveEmailColumn(): bool
    {
        if (self::$contactsEmailColumn !== null) {
            return self::$contactsEmailColumn;
        }
        $pdo = LegacyDb::connection();
        if (LegacyDb::isPostgreSql()) {
            $statement = $pdo->query("SELECT 1 FROM information_schema.columns WHERE table_schema = current_schema() AND table_name = 'contacts' AND column_name = 'email' LIMIT 1");
            return self::$contactsEmailColumn = $statement !== false && $statement->fetchColumn() !== false;
        }
        $columns = $pdo->query('PRAGMA table_info(contacts)');
        foreach ($columns === false ? [] : $columns->fetchAll() as $column) {
            if (is_array($column) && ($column['name'] ?? null) === 'email') {
                return self::$contactsEmailColumn = true;
            }
        }
        return self::$contactsEmailColumn = false;
    }

    private function tagId(int $clientId, string $name): int
    {
        $pdo = LegacyDb::connection();
        if (LegacyDb::isPostgreSql()) {
            $insert = $pdo->prepare('INSERT INTO contact_tags (client_id, name) VALUES (:client_id, :name) ON CONFLICT (client_id, name) DO NOTHING');
        } else {
            $insert = $pdo->prepare('INSERT OR IGNORE INTO contact_tags (client_id, name) VALUES (:client_id, :name)');
        }
        $insert->execute(['client_id' => $clientId, 'name' => $name]);
        $select = $pdo->prepare('SELECT id FROM contact_tags WHERE client_id = :client_id AND name = :name LIMIT 1');
        $select->execute(['client_id' => $clientId, 'name' => $name]);
        $id = $select->fetchColumn();
        if ($id === false) {
            throw new RuntimeException('A tag não pôde ser salva.');
        }
        return (int) $id;
    }

    private function assignContactTag(int $clientId, int $contactId, string $tagName, bool $add): int
    {
        if ($contactId < 1 || $tagName === '' || mb_strlen($tagName) > 60) {
            throw new LogicException('Selecione um contato e uma tag válida.');
        }
        $tagId = $this->tagId($clientId, $tagName);
        $pdo = LegacyDb::connection();
        if ($add) {
            $sql = match (LegacyDb::driver()) {
                'pgsql' => 'INSERT INTO contact_tag_assignments (contact_id, tag_id) VALUES (:contact_id, :tag_id) ON CONFLICT (contact_id, tag_id) DO NOTHING',
                default => 'INSERT OR IGNORE INTO contact_tag_assignments (contact_id, tag_id) VALUES (:contact_id, :tag_id)',
            };
        } else {
            $sql = 'DELETE FROM contact_tag_assignments WHERE contact_id = :contact_id AND tag_id = :tag_id';
        }
        $statement = $pdo->prepare($sql);
        $statement->execute(['contact_id' => $contactId, 'tag_id' => $tagId]);
        return $tagId;
    }

    private function deduplicate(int $automationId, int $clientId, string $key, int $ttl): bool
    {
        $pdo = LegacyDb::connection();
        $now = gmdate('Y-m-d H:i:s');
        $cleanup = $pdo->prepare('DELETE FROM automation_deduplication WHERE automation_id = :automation_id AND dedupe_key = :key AND expires_at IS NOT NULL AND expires_at <= :now');
        $cleanup->execute(['automation_id' => $automationId, 'key' => $key, 'now' => $now]);
        $sql = match (LegacyDb::driver()) {
            'pgsql' => 'INSERT INTO automation_deduplication (automation_id, client_id, dedupe_key, expires_at) VALUES (:automation_id, :client_id, :key, :expires_at) ON CONFLICT (automation_id, dedupe_key) DO NOTHING',
            default => 'INSERT OR IGNORE INTO automation_deduplication (automation_id, client_id, dedupe_key, expires_at) VALUES (:automation_id, :client_id, :key, :expires_at)',
        };
        $insert = $pdo->prepare($sql);
        $insert->execute(['automation_id' => $automationId, 'client_id' => $clientId, 'key' => $key, 'expires_at' => gmdate('Y-m-d H:i:s', time() + $ttl)]);
        return $insert->rowCount() === 1;
    }

    /** @param mixed $left @param mixed $right */
    private function compare(mixed $left, string $operator, mixed $right): bool
    {
        $leftString = is_scalar($left) || $left === null ? (string) $left : app(AutomationRepository::class)->json($left);
        $rightString = is_scalar($right) || $right === null ? (string) $right : app(AutomationRepository::class)->json($right);
        return match ($operator) {
            'not_equals' => $leftString !== $rightString,
            'contains' => str_contains(mb_strtolower($leftString), mb_strtolower($rightString)),
            'not_contains' => !str_contains(mb_strtolower($leftString), mb_strtolower($rightString)),
            'starts_with' => str_starts_with(mb_strtolower($leftString), mb_strtolower($rightString)),
            'ends_with' => str_ends_with(mb_strtolower($leftString), mb_strtolower($rightString)),
            'greater' => is_numeric($left) && is_numeric($right) && (float) $left > (float) $right,
            'greater_or_equal' => is_numeric($left) && is_numeric($right) && (float) $left >= (float) $right,
            'less' => is_numeric($left) && is_numeric($right) && (float) $left < (float) $right,
            'less_or_equal' => is_numeric($left) && is_numeric($right) && (float) $left <= (float) $right,
            'exists' => $left !== null,
            'not_exists' => $left === null,
            'empty' => empty($left),
            'not_empty' => !empty($left),
            'true' => filter_var($left, FILTER_VALIDATE_BOOL),
            'false' => !filter_var($left, FILTER_VALIDATE_BOOL),
            default => $leftString === $rightString,
        };
    }

    /**
     * @param mixed $value
     * @param array<mixed> $context
     * @return mixed
     */
    public function resolveValue(mixed $value, array $context): mixed
    {
        return app(ExpressionEngine::class)->resolve($value, $context);
    }

    /**
     * Converte a resposta legada do executor para WorkflowItem[] e preserva
     * o vínculo com o item de entrada que originou cada resultado.
     *
     * @param array<string,mixed> $result
     * @param array<string,mixed> $output
     * @param array<string,mixed> $context
     * @return list<array<string,mixed>>
     */
    private function outputItems(array $result, array $output, array $context): array
    {
        $raw = isset($result['items']) && is_array($result['items']) ? $result['items'] : $output;
        $items = WorkflowItem::normalizeMany($raw);
        $sourceNodeId = ExecutionContext::lastNodeId($context);
        foreach ($items as $index => &$item) {
            if (!isset($item['pairedItem']) && $sourceNodeId !== null) {
                $item['pairedItem'] = ['nodeId' => $sourceNodeId, 'item' => $index];
            }
        }
        unset($item);
        return $items;
    }

    /**
     * @param array<string,mixed> $node
     * @param array<mixed> $context
     * @param array<mixed> $inputItems
     * @param array<mixed> $parameters
     * @param array<mixed> $resolvedParameters
     */
    private function startNodeLog(int $executionId, array $node, array $context, int $attempt, array $inputItems, array $parameters, array $resolvedParameters): int
    {
        $runIndex = $this->nextRunIndex($executionId, (string) $node['id']);
        $startedAt = app(AutomationExecutionStore::class)->now();
        $statement = LegacyDb::connection()->prepare(
            'INSERT INTO automation_node_executions (execution_id, node_id, node_type, run_index, status, input_json, input_items_json, parameters_json, resolved_parameters_json, attempt, input_items_count, started_at) '
            . 'VALUES (:execution_id, :node_id, :node_type, :run_index, :status, :input_json, :input_items, :parameters, :resolved_parameters, :attempt, :input_items_count, :started_at)'
        );
        $input = [
            'event' => $context['event'] ?? [],
            'contact' => $context['contact'] ?? [],
            'variables' => $context['variables'] ?? [],
            'steps' => $context['steps'] ?? [],
        ];
        $statement->execute([
            'execution_id' => $executionId, 'node_id' => $node['id'], 'node_type' => $node['type'], 'status' => 'running',
            'run_index' => $runIndex,
            'input_json' => app(AutomationRepository::class)->json(app(AutomationEventBus::class)->redact($input)),
            'input_items' => app(AutomationRepository::class)->json(app(AutomationEventBus::class)->redact($inputItems)),
            'parameters' => app(AutomationRepository::class)->json(app(AutomationEventBus::class)->redact($parameters)),
            'resolved_parameters' => app(AutomationRepository::class)->json(app(AutomationEventBus::class)->redact($resolvedParameters)),
            'attempt' => $attempt,
            'input_items_count' => count($inputItems),
            'started_at' => $startedAt,
        ]);
        $nodeLogId = (int) LegacyDb::lastInsertId();
        app(AutomationExecutionStore::class)->emit($executionId, 'node.started', [
            'nodeId' => (string) $node['id'],
            'nodeType' => (string) $node['type'],
            'runIndex' => $runIndex,
            'attempt' => $attempt,
            'status' => 'running',
            'inputItems' => count($inputItems),
            'startedAt' => $startedAt,
        ], (string) $node['id'], $runIndex);
        return $nodeLogId;
    }

    /**
     * @param array<string,mixed> $output
     * @param array<mixed> $outputItems
     */
    private function finishNodeLog(int $nodeLogId, string $status, array $output, array $outputItems, ?string $error, ?Throwable $exception = null, ?string $branch = null): void
    {
        $lookup = LegacyDb::connection()->prepare('SELECT execution_id, node_id, node_type, run_index, attempt, input_items_count, started_at FROM automation_node_executions WHERE id = :id LIMIT 1');
        $lookup->execute(['id' => $nodeLogId]);
        $log = $lookup->fetch();
        if (!is_array($log)) {
            return;
        }
        $errorDetails = $exception instanceof ExpressionResolutionException ? $exception->details() : null;
        $finishedAt = app(AutomationExecutionStore::class)->now();
        $durationMs = app(AutomationExecutionStore::class)->durationMs((string) $log['started_at'], $finishedAt);
        $outputCount = count($outputItems);
        $filteredCount = (string) $log['node_type'] === 'logic.filter' ? max(0, (int) $log['input_items_count'] - $outputCount) : 0;
        $statement = LegacyDb::connection()->prepare('UPDATE automation_node_executions SET status = :status, output_json = :output, output_items_json = :output_items, branch = :branch, output_items_count = :output_count, filtered_items_count = :filtered_count, duration_ms = :duration_ms, error_summary = :error, error_details_json = :error_details, finished_at = :now WHERE id = :id');
        $statement->execute([
            'status' => $status,
            'output' => $output === [] ? null : app(AutomationRepository::class)->json(app(AutomationEventBus::class)->redact($output)),
            'output_items' => $outputItems === [] ? null : app(AutomationRepository::class)->json(app(AutomationEventBus::class)->redact($outputItems)),
            'branch' => $branch,
            'output_count' => $outputCount,
            'filtered_count' => $filteredCount,
            'duration_ms' => $durationMs,
            'error' => $error,
            'error_details' => $errorDetails === null ? null : app(AutomationRepository::class)->json($errorDetails),
            'now' => $finishedAt, 'id' => $nodeLogId,
        ]);
        $eventType = $status === 'failed' ? 'node.failed' : 'node.finished';
        app(AutomationExecutionStore::class)->emit((int) $log['execution_id'], $eventType, [
            'nodeId' => (string) $log['node_id'],
            'nodeType' => (string) $log['node_type'],
            'runIndex' => (int) $log['run_index'],
            'attempt' => (int) $log['attempt'],
            'status' => app(AutomationExecutionStore::class)->canonicalStatus($status),
            'branch' => $branch,
            'durationMs' => $durationMs,
            'inputItems' => (int) $log['input_items_count'],
            'outputItems' => $outputCount,
            'filteredItems' => $filteredCount,
            'error' => $error,
            'finishedAt' => $finishedAt,
        ], (string) $log['node_id'], (int) $log['run_index']);
    }

    private function nextRunIndex(int $executionId, string $nodeId): int
    {
        $statement = LegacyDb::connection()->prepare('SELECT COALESCE(MAX(run_index), -1) + 1 FROM automation_node_executions WHERE execution_id = :execution_id AND node_id = :node_id');
        $statement->execute(['execution_id' => $executionId, 'node_id' => $nodeId]);
        return max(0, (int) $statement->fetchColumn());
    }

    /** @param array<string,mixed> $node */
    private function skipNodeLog(int $executionId, array $node, string $reason): void
    {
        $runIndex = $this->nextRunIndex($executionId, (string) $node['id']);
        $now = app(AutomationExecutionStore::class)->now();
        $statement = LegacyDb::connection()->prepare(
            'INSERT INTO automation_node_executions (execution_id, node_id, node_type, run_index, status, parameters_json, resolved_parameters_json, attempt, branch, input_items_count, output_items_count, filtered_items_count, duration_ms, error_summary, started_at, finished_at) '
            . 'VALUES (:execution_id, :node_id, :node_type, :run_index, :status, :parameters, :resolved_parameters, 1, NULL, 0, 0, 0, 0, :reason, :started_at, :finished_at)'
        );
        $parameters = app(AutomationRepository::class)->json(app(AutomationEventBus::class)->redact((array) ($node['config'] ?? [])));
        $statement->execute([
            'execution_id' => $executionId,
            'node_id' => (string) $node['id'],
            'node_type' => (string) $node['type'],
            'run_index' => $runIndex,
            'status' => 'skipped',
            'parameters' => $parameters,
            'resolved_parameters' => $parameters,
            'reason' => $reason,
            'started_at' => $now,
            'finished_at' => $now,
        ]);
        app(AutomationExecutionStore::class)->emit($executionId, 'node.skipped', [
            'nodeId' => (string) $node['id'],
            'nodeType' => (string) $node['type'],
            'runIndex' => $runIndex,
            'status' => 'skipped',
            'reason' => $reason,
        ], (string) $node['id'], $runIndex);
    }

    private function completeWaitingNode(int $executionId, string $nodeId): void
    {
        $statement = LegacyDb::connection()->prepare(
            "SELECT id, output_json, output_items_json, branch FROM automation_node_executions WHERE execution_id = :execution_id AND node_id = :node_id AND status = 'waiting' ORDER BY id DESC LIMIT 1"
        );
        $statement->execute(['execution_id' => $executionId, 'node_id' => $nodeId]);
        $log = $statement->fetch();
        if (!is_array($log)) {
            return;
        }
        $decode = function (mixed $value): array {
            if (!is_string($value) || $value === '') {
                return [];
            }
            try {
                $decoded = json_decode($value, true, 32, JSON_THROW_ON_ERROR);
            } catch (JsonException) {
                return [];
            }
            return is_array($decoded) ? $decoded : [];
        };
        $this->finishNodeLog((int) $log['id'], 'succeeded', $decode($log['output_json']), $decode($log['output_items_json']), null, null, is_string($log['branch']) ? $log['branch'] : 'default');
    }

    private function nextAttempt(int $executionId, string $nodeId): int
    {
        $statement = LegacyDb::connection()->prepare('SELECT COALESCE(MAX(attempt), 0) + 1 FROM automation_node_executions WHERE execution_id = :execution_id AND node_id = :node_id');
        $statement->execute(['execution_id' => $executionId, 'node_id' => $nodeId]);
        return (int) $statement->fetchColumn();
    }

    /** @param array<string,mixed> $context */
    private function updateProgress(int $executionId, ?string $nodeId, array $context, int $count): void
    {
        $statement = LegacyDb::connection()->prepare('UPDATE automation_executions SET current_node_id = :node_id, context_json = :context, node_execution_count = :count, updated_at = :now WHERE id = :id');
        $statement->execute(['node_id' => $nodeId, 'context' => app(AutomationRepository::class)->json(app(AutomationEventBus::class)->redact($context)), 'count' => $count, 'now' => gmdate('Y-m-d H:i:s'), 'id' => $executionId]);
    }

    /** @param array<string,mixed> $response */
    private function saveWebhookResponse(int $executionId, array $response): void
    {
        $statement = LegacyDb::connection()->prepare(
            'UPDATE automation_executions SET response_json = :response, updated_at = :updated_at WHERE id = :id AND response_json IS NULL'
        );
        $statement->execute([
            'response' => app(AutomationRepository::class)->json($response),
            'updated_at' => gmdate('Y-m-d H:i:s'),
            'id' => $executionId,
        ]);
    }

    /**
     * @param array<string,mixed> $context
     * @param array<mixed> $output
     * @param array<mixed> $outputItems
     */
    private function wait(int $executionId, string $nodeId, ?string $nextNodeId, string $resumeAt, array $context, int $nodeLogId, array $output, array $outputItems, string $branch, int $count): void
    {
        $pdo = LegacyDb::connection();
        LegacyDb::begin();
        try {
            $insert = $pdo->prepare('INSERT INTO automation_waits (execution_id, node_id, next_node_id, resume_at, payload_json, status) VALUES (:execution_id, :node_id, :next_node_id, :resume_at, :payload, :status)');
            $payload = app(AutomationRepository::class)->json(app(AutomationEventBus::class)->redact($context));
            $insert->execute(['execution_id' => $executionId, 'node_id' => $nodeId, 'next_node_id' => $nextNodeId, 'resume_at' => $resumeAt, 'payload' => $payload, 'status' => 'pending']);
            $update = $pdo->prepare("UPDATE automation_executions SET status = 'waiting', current_node_id = :next_node_id, context_json = :context, node_execution_count = :count, lock_token = NULL, locked_at = NULL, updated_at = :now WHERE id = :id");
            $update->execute(['next_node_id' => $nextNodeId, 'context' => $payload, 'count' => $count, 'now' => gmdate('Y-m-d H:i:s'), 'id' => $executionId]);
            $started = $pdo->prepare('SELECT run_index, started_at, input_items_count FROM automation_node_executions WHERE id = :id LIMIT 1');
            $started->execute(['id' => $nodeLogId]);
            $nodeLog = $started->fetch();
            $durationMs = is_array($nodeLog) ? app(AutomationExecutionStore::class)->durationMs((string) $nodeLog['started_at']) : null;
            $log = $pdo->prepare("UPDATE automation_node_executions SET status = 'waiting', output_json = :output, output_items_json = :output_items, branch = :branch, output_items_count = :output_count, duration_ms = :duration_ms, finished_at = NULL WHERE id = :id");
            $log->execute([
                'output' => app(AutomationRepository::class)->json(app(AutomationEventBus::class)->redact($output)),
                'output_items' => app(AutomationRepository::class)->json(app(AutomationEventBus::class)->redact($outputItems)),
                'branch' => $branch,
                'output_count' => count($outputItems),
                'duration_ms' => $durationMs,
                'id' => $nodeLogId,
            ]);
            LegacyDb::commit();
            $runIndex = is_array($nodeLog) ? (int) $nodeLog['run_index'] : 0;
            app(AutomationExecutionStore::class)->emit($executionId, 'node.waiting', [
                'nodeId' => $nodeId,
                'runIndex' => $runIndex,
                'status' => 'waiting',
                'branch' => $branch,
                'resumeAt' => $resumeAt,
                'durationMs' => $durationMs,
            ], $nodeId, $runIndex);
            app(AutomationExecutionStore::class)->emit($executionId, 'execution.waiting', [
                'status' => 'waiting',
                'nodeId' => $nodeId,
                'resumeAt' => $resumeAt,
            ]);
        } catch (Throwable $exception) {
            if ($pdo->inTransaction()) {
                LegacyDb::rollBack();
            }
            throw $exception;
        }
    }

    /** @param array<string,mixed> $context */
    private function requeue(int $executionId, string $nodeId, array $context, int $count, int $delay, ?string $error): void
    {
        $statement = LegacyDb::connection()->prepare(
            "UPDATE automation_executions SET status = 'queued', current_node_id = :node_id, context_json = :context, node_execution_count = :count, "
            . 'available_at = :available_at, error_summary = :error, lock_token = NULL, locked_at = NULL, updated_at = :now WHERE id = :id'
        );
        $statement->execute(['node_id' => $nodeId, 'context' => app(AutomationRepository::class)->json(app(AutomationEventBus::class)->redact($context)), 'count' => $count, 'available_at' => gmdate('Y-m-d H:i:s', time() + $delay), 'error' => $error, 'now' => gmdate('Y-m-d H:i:s'), 'id' => $executionId]);
    }

    private function finish(int $executionId, int $automationId, string $status, ?string $error): void
    {
        $this->markUnvisitedNodesSkipped($executionId);
        $pdo = LegacyDb::connection();
        LegacyDb::begin();
        try {
            $now = app(AutomationExecutionStore::class)->now();
            $started = $pdo->prepare('SELECT started_at, execution_mode FROM automation_executions WHERE id = :id LIMIT 1');
            $started->execute(['id' => $executionId]);
            $metadata = $started->fetch();
            $durationMs = is_array($metadata) ? app(AutomationExecutionStore::class)->durationMs($metadata['started_at'] === null ? null : (string) $metadata['started_at'], $now) : null;
            $execution = $pdo->prepare('UPDATE automation_executions SET status = :status, error_summary = :error, duration_ms = :duration_ms, finished_at = :finished_at, lock_token = NULL, locked_at = NULL, updated_at = :updated_at WHERE id = :id');
            $execution->execute(['status' => $status, 'error' => $error, 'duration_ms' => $durationMs, 'finished_at' => $now, 'updated_at' => $now, 'id' => $executionId]);
            $automation = $pdo->prepare(
                'UPDATE automations SET execution_count = execution_count + 1, error_count = error_count + :error_increment, last_executed_at = :now, updated_at = updated_at WHERE id = :id'
            );
            $automation->execute(['error_increment' => $status === 'failed' ? 1 : 0, 'now' => $now, 'id' => $automationId]);
            LegacyDb::commit();
            app(AutomationExecutionStore::class)->emit($executionId, $status === 'failed' || $status === 'blocked_quota' ? 'execution.failed' : 'execution.finished', [
                'mode' => is_array($metadata) ? (string) $metadata['execution_mode'] : 'production',
                'status' => app(AutomationExecutionStore::class)->canonicalStatus($status),
                'durationMs' => $durationMs,
                'error' => $error,
                'finishedAt' => $now,
            ]);
        } catch (Throwable $exception) {
            if ($pdo->inTransaction()) {
                LegacyDb::rollBack();
            }
            throw $exception;
        }
    }

    private function markUnvisitedNodesSkipped(int $executionId): void
    {
        $statement = LegacyDb::connection()->prepare('SELECT workflow_json FROM automation_executions WHERE id = :id LIMIT 1');
        $statement->execute(['id' => $executionId]);
        $workflowJson = $statement->fetchColumn();
        if (!is_string($workflowJson) || $workflowJson === '') {
            return;
        }
        try {
            $workflow = app(AutomationWorkflow::class)->decode($workflowJson);
        } catch (Throwable) {
            return;
        }
        $visited = LegacyDb::connection()->prepare('SELECT DISTINCT node_id FROM automation_node_executions WHERE execution_id = :execution_id');
        $visited->execute(['execution_id' => $executionId]);
        $visitedIds = array_fill_keys(array_map('strval', $visited->fetchAll(PDO::FETCH_COLUMN)), true);
        foreach ((array) ($workflow['nodes'] ?? []) as $node) {
            if (!is_array($node) || isset($visitedIds[(string) ($node['id'] ?? '')])) {
                continue;
            }
            $this->skipNodeLog($executionId, $node, 'Node fora da rota executada');
        }
    }

    private function finishTargetAware(int $executionId, int $automationId, ?string $targetNodeId, string $lastNodeId): void
    {
        if ($targetNodeId !== null && !hash_equals($targetNodeId, $lastNodeId)) {
            $this->finish($executionId, $automationId, 'failed', 'A rota executada não alcançou o node selecionado. Revise as condições anteriores.');
            return;
        }
        $this->finish($executionId, $automationId, 'succeeded', null);
    }

    private function wasCancelled(int $executionId): bool
    {
        $statement = LegacyDb::connection()->prepare('SELECT status FROM automation_executions WHERE id = :id');
        $statement->execute(['id' => $executionId]);
        return $statement->fetchColumn() === 'cancelled';
    }

    /** @return array<string,mixed> */
    private function decodeObject(string $json): array
    {
        try {
            $value = json_decode($json, true, 32, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw new RuntimeException('O estado persistido da execução está inválido.');
        }
        return is_array($value) ? $value : [];
    }

    /** @param array<string,mixed> $context */
    private function assertContextSize(array $context): void
    {
        if (strlen(app(AutomationRepository::class)->json($context)) > self::MAX_CONTEXT_BYTES) {
            throw new LogicException('Os dados da execução ultrapassaram o limite permitido.');
        }
    }

    private function friendlyError(Throwable $exception): string
    {
        $message = $exception instanceof LogicException || $exception instanceof RuntimeException
            ? trim($exception->getMessage()) : 'A etapa não pôde ser concluída.';
        return mb_substr($message === '' ? 'A etapa não pôde ser concluída.' : $message, 0, 500);
    }
}
