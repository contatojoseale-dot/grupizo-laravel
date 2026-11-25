<?php

declare(strict_types=1);

namespace App\Domain\Automations;

use App\Domain\Auth\RateLimiter;
use App\Support\LegacyConfig;
use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use JsonException;
use LengthException;
use LogicException;
use Throwable;

/**
 * Webhook público de uma automação (antes public/api/automation-webhook.php): confere o token, limita a taxa,
 * monta o payload (cabeçalhos e corpo com dados sensíveis mascarados), enfileira a execução e, se o gatilho pedir,
 * espera a resposta do workflow por até 30 segundos.
 *
 * @phpstan-type Reply array{status: int, content_type: string, headers: array<string, string>, body: string}
 */
final class AutomationWebhookReceiver
{
    private const MAX_BODY_BYTES = 131_072;
    private const METHODS = ['GET', 'POST', 'PUT', 'PATCH', 'DELETE'];

    public function __construct(
        private readonly AutomationWebhook $webhooks,
        private readonly AutomationWorkflow $workflows,
        private readonly AutomationRepository $automations,
        private readonly AutomationEventBus $events,
        private readonly AutomationWebhookFiles $files,
        private readonly RateLimiter $rateLimiter,
    ) {
    }

    /**
     * @param array<string, mixed> $query parâmetros da URL
     * @param array<string, string> $headers cabeçalhos com nomes em minúsculas
     * @param array<string, mixed> $fields campos de formulário multipart
     * @param array<string, mixed> $uploads arquivos no formato de $_FILES
     * @return Reply
     */
    public function receive(string $method, array $query, array $headers, string $contentType, string $rawBody, array $fields, array $uploads): array
    {
        $stagedFiles = [];
        $filesAttached = false;
        $clientId = 0;
        $automationId = filter_var($query['automation'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        try {
            $token = is_string($query['token'] ?? null) ? $query['token'] : '';
            $mode = ($query['mode'] ?? '') === 'test' ? 'test' : 'production';
            $validToken = is_int($automationId) && ($mode === 'test' ? $this->webhooks->verifyTest($automationId, $token) : $this->webhooks->verify($automationId, $token));
            if (!$validToken) {
                return $this->json(404, ['error' => 'not_found']);
            }
            $method = strtoupper($method);
            if (!in_array($method, self::METHODS, true)) {
                return $this->json(405, ['error' => 'method_not_allowed'], ['Allow' => implode(', ', self::METHODS)]);
            }
            $rateKey = $this->rateLimiter->key('automation_webhook_' . $mode, (string) $automationId);
            if (!$this->rateLimiter->isAllowed('automation_webhook_' . $mode, $rateKey)) {
                return $this->json(429, ['error' => 'rate_limited'], ['Retry-After' => '60']);
            }
            $this->rateLimiter->registerFailure('automation_webhook_' . $mode, $rateKey, 60, 60, 60);

            $automation = $mode === 'test' ? $this->listeningTest($automationId) : $this->activeAutomation($automationId);
            if ($automation === null) {
                return $this->json(404, ['error' => $mode === 'test' ? 'test_webhook_not_listening' : 'not_found']);
            }
            $workflow = $this->workflows->decode((string) $automation['workflow_json'], true);
            $clientId = (int) $automation['client_id'];
            try {
                $this->automations->assertWebhookMethod($this->workflows->trigger($workflow), $method);
            } catch (LogicException) {
                return $this->json(405, ['error' => 'method_not_allowed']);
            }

            unset($query['automation'], $query['token'], $query['mode']);
            $payload = [
                'headers' => $this->events->redact($headers),
                'params' => [],
                'query' => $this->events->redact($query),
                'body' => $this->body($automationId, $clientId, $contentType, $rawBody, $fields, $uploads, $stagedFiles),
                'files' => $stagedFiles,
                'method' => $method,
                'webhook_url' => LegacyConfig::appUrl() . '/api/automation-webhook.php',
                'execution_mode' => $mode,
                'received_at' => gmdate(DATE_ATOM),
            ];
            $settings = $this->responseSettings($workflow);
            $fileIds = array_column($stagedFiles, 'id');

            if ($mode === 'test') {
                $executionId = $this->automations->queueWebhookTest($automationId, $payload);
                $this->files->attach($fileIds, $executionId, $automationId, $clientId);
                $filesAttached = true;
                if ($settings['mode'] !== 'immediate') {
                    return $this->awaitResponse($executionId, $automationId, $clientId, $settings['timeout'], $settings['mode'] === 'after_workflow' ? $settings['response'] : null);
                }

                return $this->json(202, ['accepted' => true, 'mode' => 'test', 'execution_id' => $executionId]);
            }

            // Com X-Idempotency-Key, reenvios do mesmo evento não geram uma segunda execução.
            $providedKey = trim($headers['x-idempotency-key'] ?? '');
            $eventId = 'webhook:' . $automationId . ':' . (preg_match('/^[A-Za-z0-9._-]{8,64}$/', $providedKey) === 1 ? hash('sha256', $providedKey) : bin2hex(random_bytes(16)));
            $queued = $this->events->publish($clientId, 'webhook.received', $payload, $eventId, 'webhook:' . $automationId, $automationId);
            $executionId = (int) DB::table('automation_executions')
                ->join('automation_events', 'automation_events.id', '=', 'automation_executions.event_id')
                ->where(['automation_executions.automation_id' => $automationId, 'automation_events.client_id' => $clientId, 'automation_events.event_id' => $eventId])
                ->value('automation_executions.id');
            if ($queued === 1 && $executionId > 0) {
                $this->files->attach($fileIds, $executionId, $automationId, $clientId);
            } else {
                $this->files->discard($fileIds, $automationId, $clientId);
                $stagedFiles = [];
            }
            $filesAttached = true;
            if ($settings['mode'] !== 'immediate' && $executionId > 0) {
                return $this->awaitResponse($executionId, $automationId, $clientId, $settings['timeout'], $settings['mode'] === 'after_workflow' ? $settings['response'] : null);
            }

            return $this->json(202, ['accepted' => true, 'mode' => 'production', 'queued' => $queued, 'execution_id' => $executionId > 0 ? $executionId : null]);
        } catch (LengthException) {
            return $this->json(413, ['error' => 'payload_too_large']);
        } catch (JsonException) {
            return $this->json(422, ['error' => 'invalid_json']);
        } catch (LogicException $exception) {
            return $this->json(422, ['error' => 'invalid_webhook_payload', 'message' => $exception->getMessage()]);
        } catch (Throwable $exception) {
            Log::error('Falha no webhook de Automação.', ['exception' => $exception::class, 'message' => $exception->getMessage()]);

            return $this->json(500, ['error' => 'webhook_unavailable']);
        } finally {
            if (!$filesAttached && $stagedFiles !== [] && is_int($automationId) && $clientId > 0) {
                $this->files->discard(array_column($stagedFiles, 'id'), $automationId, $clientId);
            }
        }
    }

    /** @return array{client_id: int, workflow_json: string}|null */
    private function listeningTest(int $automationId): ?array
    {
        $row = DB::table('automations')
            ->join('automation_webhook_tests', 'automation_webhook_tests.automation_id', '=', 'automations.id')
            ->where('automations.id', $automationId)
            ->first(['automations.client_id', 'automations.draft_workflow_json', 'automation_webhook_tests.listening_until', 'automation_webhook_tests.execution_id']);
        if ($row === null || $row->execution_id !== null
            || (new DateTimeImmutable((string) $row->listening_until, new DateTimeZone('UTC')))->getTimestamp() < time()) {
            return null;
        }

        return ['client_id' => (int) $row->client_id, 'workflow_json' => (string) $row->draft_workflow_json];
    }

    /** @return array{client_id: int, workflow_json: string}|null */
    private function activeAutomation(int $automationId): ?array
    {
        $row = DB::table('automations')
            ->where(['id' => $automationId, 'status' => 'active', 'trigger_type' => 'webhook.received'])
            ->whereNotNull('published_workflow_json')
            ->first(['client_id', 'published_workflow_json']);

        return $row === null ? null : ['client_id' => (int) $row->client_id, 'workflow_json' => (string) $row->published_workflow_json];
    }

    /**
     * Corpo do pedido conforme o tipo: arquivos multipart são guardados à parte; JSON e formulário viram arrays
     * mascarados; o resto fica como texto.
     *
     * @param array<string, mixed> $fields
     * @param array<string, mixed> $uploads
     * @param list<array<mixed>> $stagedFiles
     * @param-out list<array<mixed>> $stagedFiles
     * @return array<mixed>
     */
    private function body(int $automationId, int $clientId, string $contentType, string $raw, array $fields, array $uploads, array &$stagedFiles): array
    {
        $type = strtolower(trim(explode(';', $contentType !== '' ? $contentType : 'application/octet-stream')[0]));
        if ($type === 'multipart/form-data') {
            $stagedFiles = array_values(array_filter($this->files->stage($uploads, $automationId, $clientId), 'is_array'));
            $redacted = $this->events->redact($fields);

            return ['fields' => is_array($redacted) ? $redacted : []];
        }
        if (strlen($raw) > self::MAX_BODY_BYTES) {
            throw new LengthException('payload_too_large');
        }
        if ($type === 'application/json' && $raw !== '') {
            $body = json_decode($raw, true, 24, JSON_THROW_ON_ERROR);
            $redacted = is_array($body) ? $this->events->redact($body) : null;

            return is_array($redacted) ? $redacted : ['value' => $body];
        }
        if ($type === 'application/x-www-form-urlencoded') {
            parse_str($raw, $body);
            $redacted = $this->events->redact($body);

            return is_array($redacted) ? $redacted : [];
        }

        return $raw === '' ? [] : ['text' => mb_substr($raw, 0, self::MAX_BODY_BYTES), 'content_type' => $type];
    }

    /**
     * @param array<string, mixed> $workflow
     * @return array{mode: string, timeout: int, response: array<string, mixed>}
     */
    private function responseSettings(array $workflow): array
    {
        $config = (array) ($this->workflows->trigger($workflow)['config'] ?? []);
        $mode = (string) ($config['response_mode'] ?? 'immediate');

        return [
            'mode' => in_array($mode, ['after_workflow', 'response_node'], true) ? $mode : 'immediate',
            'timeout' => max(2, min(30, (int) ($config['response_timeout'] ?? 10))),
            'response' => [
                'status_code' => max(200, min(599, (int) ($config['response_status'] ?? 200))),
                'content_type' => 'application/json',
                'headers' => is_array($config['response_headers'] ?? null) ? $config['response_headers'] : [],
                'body' => (string) ($config['response_body'] ?? '{"success":true}'),
            ],
        ];
    }

    /**
     * Espera a resposta definida pelo workflow (node de resposta) ou o fim dele.
     *
     * @param array<string, mixed>|null $fallback resposta configurada no gatilho, usada quando o workflow termina bem
     * @return Reply
     */
    private function awaitResponse(int $executionId, int $automationId, int $clientId, int $timeout, ?array $fallback): array
    {
        $deadline = microtime(true) + $timeout;
        do {
            $execution = $this->automations->webhookResponse($executionId, $automationId, $clientId);
            if (!is_array($execution)) {
                return $this->json(404, ['error' => 'execution_not_found']);
            }
            $response = is_string($execution['response_json'] ?? null) && $execution['response_json'] !== ''
                ? json_decode($execution['response_json'], true, 16)
                : null;
            if (is_array($response)) {
                return $this->custom($response);
            }
            $status = (string) $execution['status'];
            if ($status === 'succeeded' && $fallback !== null) {
                return $this->custom($fallback);
            }
            if (in_array($status, ['failed', 'cancelled', 'blocked_quota', 'succeeded'], true)) {
                return $this->json(502, ['error' => 'workflow_finished_without_response', 'execution_id' => $executionId]);
            }
            usleep(50_000);
        } while (microtime(true) < $deadline);

        return $this->json(504, ['error' => 'webhook_response_timeout', 'execution_id' => $executionId]);
    }

    /**
     * Resposta personalizada do workflow. Só passam cabeçalhos x-*, cache-control e content-language, sem quebra de
     * linha, e os tipos JSON, texto e HTML.
     *
     * @param array<mixed> $response
     * @return Reply
     */
    private function custom(array $response): array
    {
        $contentType = (string) ($response['content_type'] ?? 'application/json');
        $headers = [];
        foreach ((array) ($response['headers'] ?? []) as $name => $value) {
            if (is_string($name) && preg_match('/^(?:x-[a-z0-9-]+|cache-control|content-language)$/i', $name) === 1
                && (is_scalar($value) || $value === null) && preg_match('/[\r\n]/', (string) $value) !== 1) {
                $headers[$name] = (string) $value;
            }
        }

        return [
            'status' => max(200, min(599, (int) ($response['status_code'] ?? 200))),
            'content_type' => (in_array($contentType, ['application/json', 'text/plain', 'text/html'], true) ? $contentType : 'application/json') . '; charset=utf-8',
            'headers' => $headers,
            'body' => is_scalar($response['body'] ?? null) ? (string) $response['body'] : '',
        ];
    }

    /**
     * @param array<string, mixed> $body
     * @param array<string, string> $headers
     * @return Reply
     */
    private function json(int $status, array $body, array $headers = []): array
    {
        return ['status' => $status, 'content_type' => 'application/json; charset=utf-8', 'headers' => $headers, 'body' => (string) json_encode($body)];
    }
}
