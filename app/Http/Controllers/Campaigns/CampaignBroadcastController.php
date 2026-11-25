<?php

declare(strict_types=1);

namespace App\Http\Controllers\Campaigns;

use App\Domain\Campaigns\CampaignBroadcastActions;
use App\Domain\Campaigns\CampaignRepository;
use App\Http\Controllers\Campaigns\Concerns\ReadsCampaignRequest;
use App\Http\Controllers\Controller;
use DomainException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use LogicException;

/**
 * Um disparo ou enquete enviado, com a entrega em cada Comunidade (antes public/api/campaign-broadcast.php).
 * A ação "revoke" apaga a mensagem para todos no WhatsApp; "retry" reenvia só para as Comunidades que falharam.
 */
final class CampaignBroadcastController extends Controller
{
    use ReadsCampaignRequest;

    private const HEADERS = ['Cache-Control' => 'no-store, private', 'X-Content-Type-Options' => 'nosniff'];

    public function __construct(private readonly CampaignRepository $campaigns)
    {
    }

    public function show(Request $request): JsonResponse
    {
        [$campaignId, $broadcastId, $broadcast] = $this->broadcast($request);
        if ($broadcast === null) {
            return $this->json(404, ['error' => 'not_found']);
        }
        $mediaUrl = static fn (string $kind): string => route('campaigns.broadcast-media', ['campaign' => $campaignId, 'broadcast' => $broadcastId, 'kind' => $kind]);
        $revocable = $this->campaigns->revocableBroadcastTargets($broadcast);
        $retryable = $this->campaigns->retryableBroadcastTargets($broadcast);
        $targets = is_array($broadcast['targets'] ?? null) ? $broadcast['targets'] : [];

        return $this->json(200, [
            'id' => (int) $broadcast['id'],
            'message_text' => (string) ($broadcast['message_text'] ?? ''),
            'status' => (string) $broadcast['status'],
            'image_url' => !empty($broadcast['image_path']) ? $mediaUrl('image') : null,
            'audio_url' => !empty($broadcast['audio_path']) ? $mediaUrl('audio') : null,
            // completed_at é regravado a cada nova sincronização do conector.
            'sent_at' => ($broadcast['scheduled_for'] ?? null) ?: $broadcast['created_at'],
            'revoked' => $broadcast['revoked_at'] !== null,
            'can_revoke' => $revocable !== [],
            'revocable_count' => count($revocable),
            'can_retry' => $retryable !== [],
            'retryable_count' => count($retryable),
            'is_poll' => $broadcast['poll_options_json'] !== null,
            'targets' => array_values(array_map(static fn (array $target): array => [
                'name' => (string) ($target['community_name'] ?? ''),
                'status' => $target['revoked_at'] !== null ? 'revoked' : (string) $target['status'],
            ], $targets)),
        ]);
    }

    public function update(Request $request, CampaignBroadcastActions $actions): JsonResponse
    {
        [$campaignId, $broadcastId, $broadcast] = $this->broadcast($request);
        if ($broadcast === null) {
            return $this->json(404, ['error' => 'not_found']);
        }
        $action = $request->input('action');
        if (!in_array($action, ['revoke', 'retry'], true)) {
            return $this->json(400, ['error' => 'invalid_request']);
        }
        $token = csrf_token();
        try {
            if ($action === 'revoke') {
                return $this->json(200, [...$actions->revoke($broadcastId, $campaignId, $this->userId($request)), 'csrf_token' => $token]);
            }
            $result = $actions->retry($broadcastId, $campaignId, $this->userId($request));
            // A página recarrega e abre o modal de progresso das Comunidades reenviadas.
            $request->session()->flash('operation_progress', json_encode([
                'type' => 'broadcast',
                'id' => (string) $broadcastId,
                'kind' => $broadcast['poll_options_json'] !== null ? 'poll' : 'broadcast',
            ], JSON_THROW_ON_ERROR));

            return $this->json(200, [...$result, 'csrf_token' => $token]);
        } catch (LogicException|DomainException $exception) {
            return $this->json(409, ['error' => 'unavailable', 'message' => $exception->getMessage(), 'csrf_token' => $token]);
        }
    }

    /** @return array{0: int, 1: int, 2: ?array<mixed>} */
    private function broadcast(Request $request): array
    {
        $campaignId = $this->positiveQuery($request, 'campaign');
        $broadcastId = $this->positiveQuery($request, 'broadcast');
        if ($campaignId === null || $broadcastId === null) {
            return [0, 0, null];
        }
        $broadcast = $this->campaigns->broadcastDetailForUser($broadcastId, $campaignId, $this->userId($request));

        return [$campaignId, $broadcastId, is_array($broadcast) ? $broadcast : null];
    }

    /** @param array<mixed> $body */
    private function json(int $status, array $body): JsonResponse
    {
        return new JsonResponse($body, $status, self::HEADERS, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }
}
