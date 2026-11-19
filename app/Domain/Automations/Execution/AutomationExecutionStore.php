<?php

declare(strict_types=1);

namespace App\Domain\Automations\Execution;

use App\Domain\Automations\AutomationEventBus;
use App\Domain\Automations\AutomationRepository;
use App\Domain\Automations\AutomationWorkflow;
use App\Domain\Workers\WorkerRuntime;
use App\Support\LegacyDb;
use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use LogicException;
use Throwable;

/**
 * Metadados e eventos imutáveis usados pelo acompanhamento ao vivo.
 *
 * O ID numérico continua interno para preservar FKs. O public_id é o
 * identificador apresentado ao usuário e pode ser usado por integrações.
 */
final class AutomationExecutionStore
{
    private const EVENT_PAYLOAD_LIMIT = 65_535;

    public function ensureMetadata(int $executionId): string
    {
        $pdo = LegacyDb::connection();
        $statement = $pdo->prepare('SELECT public_id, trigger_node_id, workflow_json FROM automation_executions WHERE id = :id LIMIT 1');
        $statement->execute(['id' => $executionId]);
        $execution = $statement->fetch();
        if (!is_array($execution)) {
            throw new LogicException('A execução não foi encontrada.');
        }

        $publicId = is_string($execution['public_id'] ?? null) && $execution['public_id'] !== ''
            ? (string) $execution['public_id']
            : $this->newPublicId();
        $triggerNodeId = is_string($execution['trigger_node_id'] ?? null) && $execution['trigger_node_id'] !== ''
            ? (string) $execution['trigger_node_id']
            : $this->triggerNodeId((string) $execution['workflow_json']);

        $update = $pdo->prepare(
            "UPDATE automation_executions SET public_id = CASE WHEN public_id IS NULL OR public_id = '' THEN :public_id ELSE public_id END, "
            . "trigger_node_id = CASE WHEN trigger_node_id IS NULL OR trigger_node_id = '' THEN :trigger_node_id ELSE trigger_node_id END WHERE id = :id"
        );
        $update->execute(['public_id' => $publicId, 'trigger_node_id' => $triggerNodeId, 'id' => $executionId]);
        return $publicId;
    }

    /** @param array<string,mixed> $payload */
    public function emit(int $executionId, string $type, array $payload = [], ?string $nodeId = null, ?int $runIndex = null): int
    {
        if (preg_match('/^(execution|node)\.[a-z_]+$/', $type) !== 1) {
            throw new InvalidArgumentException('Tipo de evento de execução inválido.');
        }
        $publicId = $this->ensureMetadata($executionId);
        $payload = app(AutomationEventBus::class)->redact($payload + ['executionId' => $publicId]);
        $json = app(AutomationRepository::class)->json($payload);
        if (strlen($json) > self::EVENT_PAYLOAD_LIMIT) {
            $json = app(AutomationRepository::class)->json([
                'executionId' => $publicId,
                'truncated' => true,
                'message' => 'O payload deste evento foi reduzido por segurança.',
            ]);
        }
        $statement = LegacyDb::connection()->prepare(
            'INSERT INTO automation_execution_events (execution_id, event_type, node_id, run_index, payload_json, created_at) '
            . 'VALUES (:execution_id, :event_type, :node_id, :run_index, :payload, :created_at)'
        );
        $statement->execute([
            'execution_id' => $executionId,
            'event_type' => $type,
            'node_id' => $nodeId,
            'run_index' => $runIndex,
            'payload' => $json,
            'created_at' => $this->now(),
        ]);
        return (int) LegacyDb::lastInsertId();
    }

    public function queued(int $executionId): void
    {
        $statement = LegacyDb::connection()->prepare(
            'SELECT execution_mode, status, trigger_type, created_at FROM automation_executions WHERE id = :id LIMIT 1'
        );
        $statement->execute(['id' => $executionId]);
        $execution = $statement->fetch();
        if (!is_array($execution)) {
            return;
        }
        $this->emit($executionId, 'execution.queued', [
            'mode' => (string) $execution['execution_mode'],
            'status' => $this->canonicalStatus((string) $execution['status']),
            'trigger' => (string) $execution['trigger_type'],
            'queuedAt' => (string) $execution['created_at'],
        ]);
        app(WorkerRuntime::class)->signal('automation', $executionId);
    }

    /** @return list<array<string,mixed>> */
    public function eventsOwned(int $executionId, int $automationId, int $clientId, int $userId, int $afterId = 0, int $limit = 250): array
    {
        $limit = max(1, min(500, $limit));
        $statement = LegacyDb::connection()->prepare(
            'SELECT automation_execution_events.id, automation_execution_events.event_type, automation_execution_events.node_id, '
            . 'automation_execution_events.run_index, automation_execution_events.payload_json, automation_execution_events.created_at '
            . 'FROM automation_execution_events '
            . 'INNER JOIN automation_executions ON automation_executions.id = automation_execution_events.execution_id '
            . 'INNER JOIN clients ON clients.id = automation_executions.client_id '
            . 'WHERE automation_execution_events.execution_id = :execution_id AND automation_executions.automation_id = :automation_id '
            . 'AND automation_executions.client_id = :client_id AND EXISTS (SELECT 1 FROM effective_client_access AS eca WHERE eca.client_id = clients.id AND eca.user_id = :user_id) '
            . 'AND automation_execution_events.id > :after_id ORDER BY automation_execution_events.id ASC LIMIT ' . $limit
        );
        $statement->execute([
            'execution_id' => $executionId,
            'automation_id' => $automationId,
            'client_id' => $clientId,
            'user_id' => $userId,
            'after_id' => max(0, $afterId),
        ]);
        return $statement->fetchAll();
    }

    public function canonicalStatus(string $status): string
    {
        return match ($status) {
            'succeeded' => 'success',
            'failed', 'blocked_quota' => 'error',
            default => $status,
        };
    }

    public function now(): string
    {
        $microtime = microtime(true);
        $seconds = (int) $microtime;
        return gmdate('Y-m-d H:i:s', $seconds) . '.' . str_pad((string) ((int) (($microtime - $seconds) * 1_000_000)), 6, '0', STR_PAD_LEFT);
    }

    public function durationMs(?string $startedAt, ?string $finishedAt = null): ?int
    {
        if (!is_string($startedAt) || $startedAt === '') {
            return null;
        }
        try {
            $start = new DateTimeImmutable($startedAt, new DateTimeZone('UTC'));
            $finish = new DateTimeImmutable($finishedAt ?: $this->now(), new DateTimeZone('UTC'));
        } catch (Throwable) {
            return null;
        }
        $startValue = (float) $start->format('U.u');
        $finishValue = (float) $finish->format('U.u');
        return max(0, (int) round(($finishValue - $startValue) * 1000));
    }

    private function newPublicId(): string
    {
        return 'exec_' . bin2hex(random_bytes(13));
    }

    private function triggerNodeId(string $workflowJson): ?string
    {
        try {
            $workflow = app(AutomationWorkflow::class)->decode($workflowJson);
            return (string) app(AutomationWorkflow::class)->trigger($workflow)['id'];
        } catch (Throwable) {
            return null;
        }
    }
}
