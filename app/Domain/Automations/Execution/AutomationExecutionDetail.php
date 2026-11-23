<?php

declare(strict_types=1);

namespace App\Domain\Automations\Execution;

use App\Domain\Automations\AutomationRepository;
use App\Domain\Automations\AutomationWorkflow;
use Illuminate\Support\Facades\DB;
use JsonException;
use LogicException;

/**
 * Uma execução com cada etapa, para a auditoria no editor (antes montada em public/api/automation-execution.php).
 * Campos internos (contexto, trava e payload bruto) não saem daqui.
 */
final class AutomationExecutionDetail
{
    public function __construct(
        private readonly AutomationRepository $automations,
        private readonly AutomationExecutionStore $store,
        private readonly AutomationWorkflow $workflows,
    ) {
    }

    /**
     * @return array{execution: array<mixed>, workflow: array<mixed>, trigger_payload: mixed, steps: list<array<string, mixed>>}
     * @throws LogicException quando a execução não é desta automação do cliente
     */
    public function forUser(int $executionId, int $automationId, int $clientId, int $userId): array
    {
        $execution = $this->automations->executionOwned($executionId, $automationId, $clientId, $userId);
        if (!is_array($execution)) {
            throw new LogicException(__('automations.api.execution_missing'));
        }
        $publicId = $this->store->ensureMetadata($executionId);
        $workflow = $this->workflows->decode((string) $execution['workflow_json']);
        $nodeNames = [];
        foreach ($workflow['nodes'] as $node) {
            $nodeNames[(string) $node['id']] = (string) $node['name'];
        }
        $steps = array_values(array_map(fn (array $log): array => [
            'id' => (int) $log['id'],
            'node_id' => (string) $log['node_id'],
            'node_name' => $nodeNames[(string) $log['node_id']] ?? (string) $log['node_type'],
            'node_type' => (string) $log['node_type'],
            'status' => $this->store->canonicalStatus((string) $log['status']),
            'attempt' => (int) $log['attempt'],
            'run_index' => (int) ($log['run_index'] ?? 0),
            'branch' => $log['branch'] === null ? null : (string) $log['branch'],
            'duration_ms' => $log['duration_ms'] === null ? null : (int) $log['duration_ms'],
            'input_items_count' => (int) ($log['input_items_count'] ?? 0),
            'output_items_count' => (int) ($log['output_items_count'] ?? 0),
            'filtered_items_count' => (int) ($log['filtered_items_count'] ?? 0),
            'input' => $this->decode($log['input_json'] ?? null),
            'output' => $this->decode($log['output_json'] ?? null),
            'input_items' => $this->decode($log['input_items_json'] ?? null),
            'output_items' => $this->decode($log['output_items_json'] ?? null),
            'parameters' => $this->decode($log['parameters_json'] ?? null),
            'resolved_parameters' => $this->decode($log['resolved_parameters_json'] ?? null),
            'error' => $log['error_summary'] === null ? null : (string) $log['error_summary'],
            'error_details' => $this->decode($log['error_details_json'] ?? null),
            'started_at' => (string) $log['started_at'],
            'finished_at' => $log['finished_at'] === null ? null : (string) $log['finished_at'],
        ], $this->automations->nodeExecutionsOwned($executionId, $clientId, $userId)));
        $triggerPayload = $this->decode($execution['trigger_payload_json'] ?? null);
        $pendingWait = DB::table('automation_waits')->where(['execution_id' => $executionId, 'status' => 'pending'])->orderByDesc('id')->first(['node_id', 'resume_at']);
        $storageStatus = (string) $execution['status'];
        unset($execution['workflow_json'], $execution['context_json'], $execution['trigger_payload_json'], $execution['lock_token']);
        $execution['public_id'] = $publicId;
        $execution['storage_status'] = $storageStatus;
        $execution['status'] = $this->store->canonicalStatus($storageStatus);
        $execution['duration_ms'] = $execution['duration_ms'] === null
            ? $this->store->durationMs($execution['started_at'] === null ? null : (string) $execution['started_at'], $execution['finished_at'] === null ? null : (string) $execution['finished_at'])
            : (int) $execution['duration_ms'];
        $execution['resume_at'] = $pendingWait !== null ? (string) $pendingWait->resume_at : null;
        $execution['waiting_node_id'] = $pendingWait !== null ? (string) $pendingWait->node_id : null;

        return ['execution' => $execution, 'workflow' => $workflow, 'trigger_payload' => $triggerPayload, 'steps' => $steps];
    }

    /** JSON guardado como texto; um valor que não é JSON volta como texto, e vazio volta null. */
    private function decode(mixed $value): mixed
    {
        if (!is_string($value) || $value === '') {
            return null;
        }
        try {
            return json_decode($value, true, 32, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return $value;
        }
    }
}
