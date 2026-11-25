<?php

declare(strict_types=1);

namespace App\Http\Controllers\Automations;

use App\Domain\Automations\AutomationRepository;
use App\Domain\Automations\AutomationWebhook;
use App\Domain\Automations\AutomationWebhookFiles;
use App\Domain\Automations\AutomationWorkflow;
use App\Domain\Automations\Execution\AutomationExecutionDetail;
use App\Domain\Automations\Execution\AutomationExecutionStore;
use App\Domain\Clients\ClientContext;
use App\Domain\Security\AuditLogger;
use App\Http\Controllers\Controller;
use App\Models\User;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use JsonException;
use LogicException;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

/**
 * Chamadas que o editor de automações faz em segundo plano (antes public/api/automation-*.php). Os caminhos .php do
 * original continuam, porque o JavaScript do editor os chama diretamente. Tudo exige login e o cliente ativo.
 */
final class AutomationApiController extends Controller
{
    private const JSON_FLAGS = JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES;

    public function __construct(
        private readonly ClientContext $clientContext,
        private readonly AutomationRepository $automations,
        private readonly AuditLogger $audit,
    ) {
    }

    /** Salvamento automático do rascunho. */
    public function draft(Request $request, AutomationWorkflow $workflows): JsonResponse
    {
        return $this->respond($request, 300_000, 16, 'Falha no autosave da Automação.', __('settings.common.save_failed'), function (array $payload, int $clientId, int $userId) use ($workflows): array {
            $automationId = $this->automationId($payload);
            $workflow = $workflows->decode(is_string($payload['workflow_json'] ?? null) ? $payload['workflow_json'] : '');
            if (!$this->automations->saveDraft($automationId, $clientId, $userId, trim($this->string($payload, 'name')), trim($this->string($payload, 'description')), $workflow)) {
                throw new LogicException(__('automations.feedback.a_automacao_nao_foi_encontrada'));
            }

            return ['ok' => true, 'saved_at' => gmdate(DATE_ATOM)];
        }, oversized: 'O rascunho ultrapassou o limite permitido.', missingClient: 'Selecione um cliente antes de salvar.');
    }

    public function status(Request $request): JsonResponse
    {
        return $this->respond($request, 0, 8, 'Falha ao alterar status da Automação.', __('automations.api.status_failed'), function (array $payload, int $clientId, int $userId): array {
            $automationId = filter_var($payload['automation_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            $active = ($payload['active'] ?? null) === true;
            if (!is_int($automationId) || !$this->automations->setActive($automationId, $clientId, $userId, $active)) {
                throw new LogicException($active ? __('automations.api.publish_first') : __('automations.feedback.a_automacao_nao_foi_encontrada'));
            }
            $this->audit->record($active ? 'automation_activated' : 'automation_paused', $userId, ['automation_id' => $automationId, 'client_id' => $clientId]);

            return ['ok' => true, 'active' => $active];
        }, invalidJson: __('automations.api.invalid_data'));
    }

    /** Testa uma etapa isolada, reaproveitando a execução anterior quando pedido. */
    public function nodeRun(Request $request): JsonResponse
    {
        return $this->respond($request, 32_000, 8, 'Falha ao executar node isolado.', __('automations.api.node_failed'), function (array $payload, int $clientId, int $userId): array {
            $automationId = filter_var($payload['automation_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            $nodeId = $this->string($payload, 'node_id');
            $reuse = filter_var($payload['reuse_execution_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            if (!is_int($automationId) || preg_match('/^[a-zA-Z][a-zA-Z0-9_-]{0,63}$/', $nodeId) !== 1) {
                throw new LogicException(__('automations.api.invalid_node'));
            }
            $executionId = $this->automations->queueNodeTest($automationId, $clientId, $userId, $nodeId, is_int($reuse) ? $reuse : null);
            $this->audit->record('automation_node_test_queued', $userId, [
                'automation_id' => $automationId, 'client_id' => $clientId, 'node_id' => $nodeId,
                'execution_id' => $executionId, 'reused_execution_id' => is_int($reuse) ? $reuse : null,
            ]);

            return ['ok' => true, 'execution_id' => $executionId];
        }, invalidJson: __('automations.api.invalid_data'));
    }

    public function executionStart(Request $request, AutomationExecutionStore $store): JsonResponse
    {
        return $this->respond($request, 32_000, 8, 'Falha ao iniciar execução manual.', __('automations.api.start_failed'), function (array $payload, int $clientId, int $userId) use ($store): array {
            $automationId = $this->automationId($payload);
            $executionId = $this->automations->queueManualTest($automationId, $clientId, $userId);
            $publicId = $store->ensureMetadata($executionId);
            $this->audit->record('automation_manual_execution_queued', $userId, ['automation_id' => $automationId, 'client_id' => $clientId, 'execution_id' => $executionId]);

            return ['ok' => true, 'execution_id' => $executionId, 'public_id' => $publicId, 'status' => 'queued'];
        }, invalidJson: __('automations.api.invalid_data'));
    }

    public function executionCancel(Request $request): JsonResponse
    {
        return $this->respond($request, 16_384, 8, 'Falha ao cancelar execução.', __('automations.api.cancel_failed'), function (array $payload, int $clientId, int $userId): array {
            [$automationId, $executionId] = $this->executionIds($payload);
            if (!is_array($this->automations->executionOwned($executionId, $automationId, $clientId, $userId))) {
                throw new LogicException(__('automations.api.invalid_execution'));
            }
            if (!$this->automations->cancelExecution($executionId, $clientId, $userId)) {
                throw new LogicException(__('automations.api.execution_finished'));
            }

            return ['ok' => true, 'status' => 'cancelled'];
        }, invalidJson: __('automations.api.invalid_data'));
    }

    public function executionRetry(Request $request): JsonResponse
    {
        return $this->respond($request, 16_384, 8, 'Falha ao reexecutar Automação.', __('automations.api.retry_failed'), function (array $payload, int $clientId, int $userId): array {
            [$automationId, $executionId] = $this->executionIds($payload);
            $strategy = $this->string($payload, 'strategy') !== '' ? $this->string($payload, 'strategy') : 'current';
            $newExecutionId = $this->automations->retryExecution($executionId, $automationId, $clientId, $userId, $strategy);
            $this->audit->record('automation_execution_retried', $userId, [
                'automation_id' => $automationId, 'client_id' => $clientId, 'execution_id' => $executionId,
                'new_execution_id' => $newExecutionId, 'strategy' => $strategy,
            ]);

            return ['ok' => true, 'execution_id' => $newExecutionId];
        }, invalidJson: __('automations.api.invalid_data'));
    }

    public function execution(Request $request, AutomationExecutionDetail $details): JsonResponse
    {
        try {
            $clientId = $this->clientId($request);
            $automationId = $this->positiveQuery($request, 'automation_id');
            $executionId = $this->positiveQuery($request, 'execution_id');
            if ($clientId === null || $automationId === null || $executionId === null) {
                throw new LogicException(__('automations.api.invalid_execution'));
            }

            return $this->json(['ok' => true, ...$details->forUser($executionId, $automationId, $clientId, $this->userId($request))]);
        } catch (LogicException $exception) {
            return $this->json(['ok' => false, 'error' => $exception->getMessage()], 404);
        } catch (Throwable $exception) {
            Log::error('Falha ao consultar execução de Automação.', ['exception' => $exception::class, 'message' => $exception->getMessage()]);

            return $this->json(['ok' => false, 'error' => __('automations.api.load_failed')], 500);
        }
    }

    /** Eventos novos da execução desde o último recebido (o navegador reconecta a cada meio segundo). */
    public function executionStream(Request $request, AutomationExecutionStore $store): Response
    {
        $sse = ['Content-Type' => 'text/event-stream; charset=UTF-8', 'Cache-Control' => 'no-cache, no-store, must-revalidate', 'X-Accel-Buffering' => 'no'];
        $clientId = $this->clientId($request);
        $userId = $this->userId($request);
        $automationId = $this->positiveQuery($request, 'automation_id');
        $executionId = $this->positiveQuery($request, 'execution_id');
        $after = filter_var($request->header('Last-Event-ID') ?? $request->query('after', 0), FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]);
        if ($clientId === null || $automationId === null || $executionId === null) {
            return new Response("event: stream.error\ndata: " . json_encode(['message' => __('automations.api.invalid_execution')], JSON_UNESCAPED_UNICODE) . "\n\n", 404, $sse);
        }
        if (!is_array($this->automations->executionOwned($executionId, $automationId, $clientId, $userId))) {
            return new Response("event: stream.error\ndata: " . json_encode(['message' => __('automations.api.execution_missing')], JSON_UNESCAPED_UNICODE) . "\n\n", 404, $sse);
        }
        $events = $store->eventsOwned($executionId, $automationId, $clientId, $userId, is_int($after) ? $after : 0);

        return new StreamedResponse(static function () use ($events): void {
            echo "retry: 500\n\n";
            foreach ($events as $event) {
                $payload = json_decode((string) $event['payload_json'], true);
                $payload = (is_array($payload) ? $payload : []) + [
                    'eventId' => (int) $event['id'],
                    'type' => (string) $event['event_type'],
                    'nodeId' => $event['node_id'] === null ? null : (string) $event['node_id'],
                    'runIndex' => $event['run_index'] === null ? null : (int) $event['run_index'],
                    'createdAt' => (string) $event['created_at'],
                ];
                echo 'id: ' . (int) $event['id'] . "\nevent: " . (string) $event['event_type'] . "\ndata: " . json_encode($payload, self::JSON_FLAGS) . "\n\n";
            }
            if ($events === []) {
                echo ": heartbeat\n\n";
            }
            flush();
        }, 200, $sse);
    }

    /** GET: estado da escuta do webhook de teste. POST: começa ou cancela a escuta (120 segundos). */
    public function webhookTest(Request $request): JsonResponse
    {
        try {
            $clientId = $this->clientId($request);
            $userId = $this->userId($request);
            if ($clientId === null) {
                throw new LogicException(__('automations.api.webhook_test_requires_client'));
            }
            if ($request->isMethod('GET')) {
                $automationId = $this->positiveQuery($request, 'automation_id') ?? throw new LogicException(__('automations.api.invalid_automation'));

                return $this->json(['ok' => true, ...$this->automations->webhookTestStatus($automationId, $clientId, $userId)]);
            }
            $payload = $this->payload($request, 16_384, 8);
            $automationId = filter_var($payload['automation_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            $action = $this->string($payload, 'action') !== '' ? $this->string($payload, 'action') : 'listen';
            if (!is_int($automationId) || !in_array($action, ['listen', 'cancel'], true)) {
                throw new LogicException(__('automations.api.invalid_test'));
            }
            if ($action === 'cancel') {
                $this->automations->cancelWebhookTest($automationId, $clientId, $userId);
                $this->audit->record('automation_webhook_test_cancelled', $userId, ['automation_id' => $automationId, 'client_id' => $clientId]);

                return $this->json(['ok' => true, 'active' => false]);
            }
            $registration = $this->automations->startWebhookTest($automationId, $clientId, $userId);
            $this->audit->record('automation_webhook_test_listening', $userId, ['automation_id' => $automationId, 'client_id' => $clientId, 'window_seconds' => AutomationWebhook::TEST_WINDOW_SECONDS]);

            return $this->json(['ok' => true, 'active' => true, ...$registration]);
        } catch (JsonException) {
            return $this->json(['ok' => false, 'error' => __('automations.api.invalid_data')], 422);
        } catch (LogicException $exception) {
            return $this->json(['ok' => false, 'error' => $exception->getMessage()], 422);
        } catch (Throwable $exception) {
            Log::error('Falha ao controlar webhook de teste.', ['exception' => $exception::class, 'message' => $exception->getMessage()]);

            return $this->json(['ok' => false, 'error' => __('automations.api.test_failed')], 500);
        }
    }

    /** Arquivo recebido por um webhook, baixado só por quem tem acesso à automação. */
    public function binary(Request $request, AutomationWebhookFiles $files): Response
    {
        $fileId = $this->positiveQuery($request, 'file');
        $record = $fileId !== null ? $files->findOwned($fileId, $this->userId($request)) : false;
        $path = is_array($record) ? $files->absolutePath((string) $record['storage_key']) : null;
        if (!is_array($record) || !is_string($path)) {
            abort(404);
        }
        $name = preg_replace('/[\x00-\x1F\x7F"\\\\]+/u', '_', (string) $record['original_name']);
        $response = new BinaryFileResponse($path, 200, [
            'Content-Type' => (string) $record['mime_type'],
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
        $response->headers->set('Content-Disposition', 'attachment; filename="' . mb_substr(is_string($name) && $name !== '' ? $name : 'arquivo', 0, 180) . '"');

        return $response;
    }

    /**
     * Executa uma ação JSON com as respostas de erro do original: 422 para pedido inválido, 500 para falha interna.
     *
     * @param Closure(array<mixed>, int, int): array<mixed> $action
     */
    private function respond(
        Request $request,
        int $maxBytes,
        int $depth,
        string $logMessage,
        string $failure,
        Closure $action,
        ?string $invalidJson = null,
        ?string $oversized = null,
        ?string $missingClient = null,
    ): JsonResponse {
        try {
            $clientId = $this->clientId($request);
            if ($clientId === null && $missingClient !== null) {
                throw new LogicException($missingClient);
            }
            $payload = $this->payload($request, $maxBytes, $depth, $oversized);
            if ($clientId === null) {
                throw new LogicException(__('automations.api.invalid_request'));
            }

            return $this->json($action($payload, $clientId, $this->userId($request)));
        } catch (JsonException) {
            return $this->json(['ok' => false, 'error' => $invalidJson ?? __('automations.api.invalid_payload')], 422);
        } catch (LogicException $exception) {
            return $this->json(['ok' => false, 'error' => $exception->getMessage()], 422);
        } catch (Throwable $exception) {
            Log::error($logMessage, ['exception' => $exception::class, 'message' => $exception->getMessage()]);

            return $this->json(['ok' => false, 'error' => $failure], 500);
        }
    }

    /**
     * Corpo JSON do pedido; o original só lia até o limite de cada chamada.
     *
     * @return array<mixed>
     * @throws JsonException
     */
    private function payload(Request $request, int $maxBytes, int $depth, ?string $oversized = null): array
    {
        $raw = $request->getContent();
        if ($maxBytes > 0 && strlen($raw) >= $maxBytes) {
            if ($oversized !== null) {
                throw new LogicException($oversized);
            }
            $raw = substr($raw, 0, $maxBytes);
        }
        if ($raw === '' && $oversized !== null) {
            throw new LogicException($oversized);
        }
        $payload = json_decode($raw, true, $depth, JSON_THROW_ON_ERROR);
        if (!is_array($payload)) {
            throw new LogicException(__('automations.api.invalid_request'));
        }

        return $payload;
    }

    /** @param array<mixed> $payload */
    private function automationId(array $payload): int
    {
        $automationId = filter_var($payload['automation_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);

        return is_int($automationId) ? $automationId : throw new LogicException(__('automations.api.invalid_automation'));
    }

    /**
     * @param array<mixed> $payload
     * @return array{0: int, 1: int}
     */
    private function executionIds(array $payload): array
    {
        $automationId = filter_var($payload['automation_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        $executionId = filter_var($payload['execution_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if (!is_int($automationId) || !is_int($executionId)) {
            throw new LogicException(__('automations.api.invalid_execution'));
        }

        return [$automationId, $executionId];
    }

    /** @param array<mixed> $payload */
    private function string(array $payload, string $key): string
    {
        return is_scalar($payload[$key] ?? null) ? (string) $payload[$key] : '';
    }

    private function clientId(Request $request): ?int
    {
        return $this->clientContext->current($this->userId($request), $request)['id'] ?? null;
    }

    private function positiveQuery(Request $request, string $name): ?int
    {
        $value = filter_var($request->query($name), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);

        return is_int($value) ? $value : null;
    }

    private function userId(Request $request): int
    {
        $user = $request->user();

        return $user instanceof User ? (int) $user->id : 0;
    }

    /** @param array<mixed> $body */
    private function json(array $body, int $status = 200): JsonResponse
    {
        return new JsonResponse($body, $status, ['Cache-Control' => 'no-store'], self::JSON_FLAGS);
    }
}
