<?php

declare(strict_types=1);

namespace App\Http\Controllers\Workers;

use App\Domain\Auth\RateLimiter;
use App\Domain\Workers\EgressGateway;
use App\Domain\Workers\Exceptions\ExternalWorkerApiException;
use App\Domain\Workers\ExternalWorkerApi;
use App\Domain\Workers\ExternalWorkerRepository;
use App\Domain\Workers\WorkerRuntime;
use App\Http\Controllers\Controller;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * Protocolo dos workers externos (antes public/api/worker/*.php). Os caminhos .php continuam os mesmos porque o
 * grupizo-worker.py já instalado e o conector do WhatsApp chamam esses endereços.
 *
 * - pair, heartbeat, claim e result: chamados pelo worker, autenticados pelo token Bearer do pareamento;
 * - tunnel-auth e tunnel-policy: internos, só para o conector do WhatsApp, assinados com HMAC.
 */
final class ExternalWorkerController extends Controller
{
    public function __construct(
        private readonly ExternalWorkerApi $api,
        private readonly ExternalWorkerRepository $workers,
        private readonly EgressGateway $egress,
    ) {
    }

    /** Troca o código de pareamento (mostrado uma vez em Configurações → Workers) pelo token do worker. */
    public function pair(Request $request, RateLimiter $limiter): JsonResponse|Response
    {
        return $this->guard(function () use ($request, $limiter): JsonResponse {
            $input = $this->api->decodeWorkerPayload($request->getContent());
            $limiterKey = $limiter->key('worker_pair', 'pair', $request);
            if (!$limiter->isAllowed('worker_pair', $limiterKey)) {
                return $this->respond(429, ['error' => 'too_many_attempts']);
            }
            $token = $this->workers->pair($this->text($input, 'code'), $this->text($input, 'version'));
            if ($token === null) {
                $limiter->registerFailure('worker_pair', $limiterKey, 10, 900, 900);

                return $this->respond(403, ['error' => 'invalid_or_expired_code']);
            }

            return $this->respond(200, ['token' => $token]);
        });
    }

    /** A cada 10 s: presença do worker e as métricas da máquina. */
    public function heartbeat(Request $request): JsonResponse|Response
    {
        return $this->guard(function () use ($request): Response {
            $input = $this->api->decodeWorkerPayload($request->getContent());
            $worker = $this->api->authenticateRequest($request, $this->text($input, 'version'));
            if (is_array($input['metrics'] ?? null)) {
                $this->workers->storeMetrics((int) $worker['id'], $input['metrics']);
            }

            return $this->noContent();
        });
    }

    /** Long poll: devolve a próxima chamada de saída deste worker, ou 204 depois de ~20 s sem trabalho. */
    public function claim(Request $request, WorkerRuntime $runtime): JsonResponse|Response
    {
        return $this->guard(function () use ($request, $runtime): JsonResponse|Response {
            $input = $this->api->decodeWorkerPayload($request->getContent());
            $worker = $this->api->authenticateRequest($request, $this->text($input, 'version'));
            @set_time_limit(40);
            $deadline = microtime(true) + (float) config('grupizo.workers.claim_wait_seconds', 20);
            while (true) {
                $job = $this->egress->claim((int) $worker['id']);
                if ($job !== null) {
                    return $this->respond(200, ['job' => $job]);
                }
                if (microtime(true) >= $deadline || connection_aborted() === 1) {
                    break;
                }
                $runtime->waitForSignal('egress', 1);
            }
            // Renova a presença enquanto o worker espera sem trabalho.
            $this->workers->authenticate(ExternalWorkerApi::extractAuthorizationHeader($request));

            return $this->noContent();
        });
    }

    /** Recebe o resultado de uma chamada cuja concessão (lease) pertence a este worker. */
    public function result(Request $request): JsonResponse|Response
    {
        return $this->guard(function () use ($request): JsonResponse {
            $input = $this->api->decodeWorkerPayload($request->getContent());
            $worker = $this->api->authenticateRequest($request);
            $jobId = filter_var($input['id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            $lease = $this->text($input, 'lease');
            if ($jobId === false || preg_match('/^[a-f0-9]{32}$/D', $lease) !== 1) {
                return $this->respond(400, ['error' => 'invalid_job']);
            }
            /** @var array<string, mixed>|null $result */
            $result = is_array($input['result'] ?? null) ? $input['result'] : null;
            $accepted = $this->egress->complete(
                (int) $worker['id'],
                (int) $jobId,
                $lease,
                ($input['ok'] ?? false) === true,
                $result,
                $this->text($input, 'error'),
            );

            return $this->respond($accepted ? 200 : 409, ['accepted' => $accepted]);
        });
    }

    /** Interno: valida o token que um worker apresentou ao abrir o túnel do WhatsApp e marca que ele carrega números. */
    public function tunnelAuth(Request $request): JsonResponse|Response
    {
        return $this->guard(function () use ($request): JsonResponse {
            $data = $this->internalInput($request);
            $worker = $this->workers->authenticate('Bearer ' . $this->text($data, 'token'), $this->text($data, 'version'));
            if ($worker === null) {
                return $this->respond(401, ['error' => 'invalid_token']);
            }
            $this->workers->markTunnel((int) $worker['id']);

            return $this->respond(200, ['worker' => ['id' => (int) $worker['id'], 'name' => (string) $worker['name']]]);
        });
    }

    /** Interno: quais workers podem carregar WhatsApp e se um número com worker fora do ar pode conectar direto. */
    public function tunnelPolicy(Request $request): JsonResponse|Response
    {
        return $this->guard(function () use ($request): JsonResponse {
            $this->internalInput($request);

            return $this->respond(200, [
                'workers' => $this->workers->tunnelWorkers(),
                'allow_direct_fallback' => $this->workers->allowDirectFallback(),
            ]);
        });
    }

    /**
     * Converte os erros do protocolo (token inválido, JSON ruim, assinatura errada) na resposta JSON do original.
     *
     * @param Closure(): (JsonResponse|Response) $handler
     */
    private function guard(Closure $handler): JsonResponse|Response
    {
        try {
            return $handler();
        } catch (ExternalWorkerApiException $exception) {
            return $this->respond($exception->statusCode(), $exception->responseBody());
        }
    }

    /** @return array<string, mixed> */
    private function internalInput(Request $request): array
    {
        $signature = $request->headers->get('X-Grupizo-Signature');

        return $this->api->verifyAndDecodeInternalPayload($request->getContent(), is_string($signature) ? $signature : '');
    }

    /** @param array<string, mixed> $body */
    private function respond(int $status, array $body): JsonResponse
    {
        return response()->json($body, $status, ExternalWorkerApi::responseHeaders(), JSON_UNESCAPED_UNICODE);
    }

    private function noContent(): Response
    {
        $headers = ExternalWorkerApi::responseHeaders();
        unset($headers['Content-Type']);

        return response()->noContent(204, $headers);
    }

    /** @param array<string, mixed> $input */
    private function text(array $input, string $field): string
    {
        $value = $input[$field] ?? '';

        return is_string($value) ? $value : '';
    }
}
