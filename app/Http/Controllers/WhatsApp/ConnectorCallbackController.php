<?php

declare(strict_types=1);

namespace App\Http\Controllers\WhatsApp;

use App\Domain\Campaigns\CampaignEngagementRepository;
use App\Domain\Campaigns\CampaignRepository;
use App\Domain\WhatsApp\Callbacks\ConnectorDispatchGuard;
use App\Domain\WhatsApp\Callbacks\ConnectorEventReceiver;
use App\Http\Controllers\Controller;
use Exception;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;
use JsonException;
use Throwable;

/**
 * Callbacks assinados do conector do WhatsApp (antes public/api/whatsapp-broadcast-status.php,
 * whatsapp-community-member-event.php, whatsapp-poll-response.php, whatsapp-engagement-event.php e
 * mcp-schedule-dispatch-guard.php). A assinatura é conferida pelo middleware VerifyConnectorSignature.
 */
final class ConnectorCallbackController extends Controller
{
    private const CONNECTION = '/^[A-Za-z0-9_-]{1,64}$/';

    public function broadcastStatus(Request $request, CampaignRepository $campaigns): JsonResponse|Response
    {
        try {
            $payload = $this->payload($request, 32);
            $connectionId = is_string($payload['connectionId'] ?? null) ? $payload['connectionId'] : '';
            $job = is_array($payload['job'] ?? null) ? $payload['job'] : null;
            $kind = is_string($payload['kind'] ?? null) ? $payload['kind'] : 'campaign_broadcast';
            if (preg_match(self::CONNECTION, $connectionId) !== 1 || $job === null) {
                return $this->json(['error' => 'invalid_payload'], 422);
            }
            $synchronized = match ($kind) {
                'campaign_broadcast' => $campaigns->synchronizeBroadcastFromConnectorJob($connectionId, $job),
                'community_template_update' => $campaigns->synchronizeCommunityTemplateUpdateFromConnectorJob($connectionId, $job),
                default => false,
            };

            return $synchronized ? response()->noContent() : $this->json(['error' => 'broadcast_not_found'], 404);
        } catch (JsonException) {
            return $this->json(['error' => 'invalid_json'], 422);
        } catch (Throwable $exception) {
            Log::error('Falha ao sincronizar status de disparo.', ['exception' => $exception::class, 'message' => $exception->getMessage()]);

            return $this->json(['error' => 'sync_failed'], 500);
        }
    }

    public function memberEvent(Request $request, ConnectorEventReceiver $receiver): JsonResponse|Response
    {
        try {
            [$status, $body] = $receiver->receive($this->payload($request, 16));

            return $body === null ? response()->noContent() : $this->json($body, $status);
        } catch (Exception) {
            // JSON ou data inválidos (e erros de banco, como no original) não viram 500 para o conector.
            return $this->json(['error' => 'invalid_payload'], 422);
        } catch (Throwable $exception) {
            Log::error('Falha ao registrar evento do conector.', ['exception' => $exception::class, 'message' => $exception->getMessage()]);

            return $this->json(['error' => 'event_not_stored'], 500);
        }
    }

    public function pollResponse(Request $request, CampaignRepository $campaigns): JsonResponse|Response
    {
        return $this->synchronize($request, 16, 'response', 'poll_not_found', 'resposta de enquete', $campaigns->synchronizePollResponse(...));
    }

    public function engagementEvent(Request $request, CampaignEngagementRepository $engagement): JsonResponse|Response
    {
        return $this->synchronize($request, 32, 'event', 'broadcast_not_found', 'engajamento', $engagement->synchronizeEvent(...));
    }

    /** O conector pergunta se um trabalho agendado ou aprovado ainda pode ser executado. */
    public function dispatchGuard(Request $request, ConnectorDispatchGuard $guard): JsonResponse
    {
        try {
            $allowed = $guard->allowed($this->payload($request, 8));

            return $this->json(['allowed' => $allowed], $allowed ? 200 : 409);
        } catch (InvalidArgumentException) {
            return $this->json(['error' => 'invalid_payload'], 422);
        } catch (Throwable) {
            // Falha de banco ou de migração não é permissão para enviar.
            return $this->json(['error' => 'guard_unavailable'], 503);
        }
    }

    /** @param callable(string, array<mixed>): bool $store */
    private function synchronize(Request $request, int $depth, string $key, string $notFound, string $label, callable $store): JsonResponse|Response
    {
        try {
            $payload = $this->payload($request, $depth);
            $connectionId = is_string($payload['connectionId'] ?? null) ? $payload['connectionId'] : '';
            $data = is_array($payload[$key] ?? null) ? $payload[$key] : null;
            if (preg_match(self::CONNECTION, $connectionId) !== 1 || $data === null) {
                return $this->json(['error' => 'invalid_payload'], 422);
            }

            return $store($connectionId, $data) ? response()->noContent() : $this->json(['error' => $notFound], 404);
        } catch (JsonException) {
            return $this->json(['error' => 'invalid_json'], 422);
        } catch (Throwable $exception) {
            Log::error('Falha ao registrar ' . $label . '.', ['exception' => $exception::class, 'message' => $exception->getMessage()]);

            return $this->json(['error' => 'sync_failed'], 500);
        }
    }

    /**
     * @return array<mixed>
     * @throws JsonException
     */
    private function payload(Request $request, int $depth): array
    {
        $payload = json_decode($request->getContent(), true, $depth, JSON_THROW_ON_ERROR);

        return is_array($payload) ? $payload : [];
    }

    /** @param array<mixed> $body */
    private function json(array $body, int $status = 200): JsonResponse
    {
        return new JsonResponse($body, $status, ['Cache-Control' => 'no-store']);
    }
}
