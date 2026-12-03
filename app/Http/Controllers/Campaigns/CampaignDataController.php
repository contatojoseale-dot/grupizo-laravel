<?php

declare(strict_types=1);

namespace App\Http\Controllers\Campaigns;

use App\Domain\Campaigns\CampaignRepository;
use App\Domain\Campaigns\CampaignSmartLinkRepository;
use App\Domain\Campaigns\OperationProgress;
use App\Domain\WhatsApp\WhatsAppConnector;
use App\Http\Controllers\Campaigns\Concerns\ReadsCampaignRequest;
use App\Http\Controllers\Controller;
use DomainException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use LogicException;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

/**
 * Leituras em JSON que a tela da campanha faz enquanto está aberta (antes public/api/campaign-evasion.php,
 * campaign-live-metrics.php, campaign-link-availability.php, community-members.php, campaign-polls.php,
 * campaign-poll.php, campaign-broadcasts.php e operation-progress.php). Todas exigem acesso à campanha.
 */
final class CampaignDataController extends Controller
{
    use ReadsCampaignRequest;

    private const JSON_FLAGS = JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES;
    private const NO_STORE = ['Cache-Control' => 'private, no-store, max-age=0', 'X-Content-Type-Options' => 'nosniff'];
    private const LIVE_METRICS_SECONDS = 30;

    public function __construct(private readonly CampaignRepository $campaigns)
    {
    }

    public function evasion(Request $request): JsonResponse
    {
        $campaignId = $this->accessibleCampaign($request);
        if ($campaignId === null) {
            return $this->notFound();
        }

        return $this->json($this->campaigns->memberExitSummaryForUser($campaignId, $this->userId($request)));
    }

    /** Fluxo SSE de 30 segundos: só consulta o banco; o conector atualiza as métricas pelos eventos do WhatsApp. */
    public function liveMetrics(Request $request): JsonResponse|StreamedResponse
    {
        $campaignId = $this->accessibleCampaign($request);
        if ($campaignId === null) {
            return $this->notFound();
        }
        $userId = $this->userId($request);
        if ($request->prefers(['text/event-stream', 'application/json']) === 'application/json') {
            return $this->json($this->campaigns->communityLiveMetricsForUser($campaignId, $userId))
                ->header('Vary', 'Accept');
        }

        return new StreamedResponse(function () use ($campaignId, $userId): void {
            echo "retry: 4000\n\n";
            flush();
            $lastPayload = null;
            $endsAt = microtime(true) + self::LIVE_METRICS_SECONDS;
            while (connection_aborted() === 0 && microtime(true) < $endsAt) {
                $payload = json_encode($this->campaigns->communityLiveMetricsForUser($campaignId, $userId), JSON_THROW_ON_ERROR);
                echo $payload !== $lastPayload ? "event: metrics\ndata: " . $payload . "\n\n" : ": keep-alive\n\n";
                $lastPayload = $payload;
                flush();
                usleep(2_000_000);
            }
        }, 200, [
            'Content-Type' => 'text/event-stream; charset=utf-8',
            'Vary' => 'Accept',
            'Cache-Control' => 'no-cache, no-store, must-revalidate',
            'X-Accel-Buffering' => 'no',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    public function linkAvailability(Request $request, CampaignSmartLinkRepository $links): JsonResponse
    {
        $campaignId = $this->positiveQuery($request, 'campaign');
        if ($campaignId === null) {
            return $this->json(['available' => false, 'message' => __('campaigns.client_api.invalid_campaign')], 422);
        }
        $campaign = $this->campaigns->forUser($campaignId, $this->userId($request));
        if (!is_array($campaign)) {
            return $this->json(['available' => false, 'message' => __('campaigns.errors.not_found')], 404);
        }
        try {
            $slug = $links->normalizeSlug(is_string($request->query('slug')) ? $request->query('slug') : '');
            $hostname = $links->hostnameForClient((int) $campaign['client_id']);
            $available = $links->isAvailable($hostname, $slug, $campaignId);

            return $this->json([
                'available' => $available,
                'hostname' => $hostname,
                'slug' => $slug,
                'url' => 'https://' . $hostname . '/' . $slug,
                'message' => $available ? __('campaigns.detail.interaction.link_disponivel') : __('campaigns.client_api.link_in_use'),
            ]);
        } catch (LogicException $exception) {
            return $this->json(['available' => false, 'message' => $exception->getMessage()]);
        }
    }

    /** Membros de uma Comunidade consultados no WhatsApp, guardados como o número mais recente. */
    public function communityMembers(Request $request, WhatsAppConnector $connector): JsonResponse
    {
        $campaignId = $this->positiveQuery($request, 'campaign');
        $instanceId = $this->positiveQuery($request, 'community');
        $userId = $this->userId($request);
        $community = $campaignId !== null && $instanceId !== null ? $this->campaigns->communityInstanceForUser($instanceId, $campaignId, $userId) : false;
        $campaign = $campaignId !== null ? $this->campaigns->forUser($campaignId, $userId) : false;
        if (
            $campaignId === null || $instanceId === null || !is_array($community) || !is_array($campaign)
            || !in_array((string) ($community['status'] ?? ''), ['active', 'full'], true)
            || !is_string($community['community_jid'] ?? null) || $community['community_jid'] === ''
        ) {
            return $this->notFound();
        }

        $metadata = $connector->communityMetadata((string) $campaign['whatsapp_connection_id'], $community['community_jid']);
        $members = is_array($metadata) ? filter_var($metadata['participants'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]) : false;
        if (!is_int($members)) {
            return $this->json(['error' => 'metadata_unavailable'], 503);
        }
        $this->campaigns->updateCommunityMemberCountForUser($instanceId, $campaignId, $userId, $members);
        $evasion = $this->campaigns->memberExitSummaryForCommunityInstance($instanceId, $campaignId, $userId);

        return $this->json(['members' => $members, 'departures' => $evasion['departures'], 'period_days' => $evasion['period_days']]);
    }

    public function polls(Request $request): JsonResponse
    {
        return $this->page($request, fn (int $campaignId, int $userId, int $page): array => $this->campaigns->pollsForUser($campaignId, $userId, $page, 5));
    }

    public function broadcasts(Request $request): JsonResponse
    {
        return $this->page($request, fn (int $campaignId, int $userId, int $page): array => $this->campaigns->broadcastsForUser($campaignId, $userId, $page, 5));
    }

    public function poll(Request $request): JsonResponse
    {
        $campaignId = $this->positiveQuery($request, 'campaign');
        $pollId = $this->positiveQuery($request, 'poll');
        $poll = $campaignId !== null && $pollId !== null ? $this->campaigns->pollDetailsForUser($pollId, $campaignId, $this->userId($request)) : false;

        return is_array($poll) ? $this->json($poll) : $this->notFound();
    }

    public function operationProgress(Request $request, OperationProgress $progress): JsonResponse
    {
        $campaignId = $this->positiveQuery($request, 'campaign');
        $type = $request->query('type');
        $id = $request->query('id');
        if (
            $campaignId === null || !is_string($type) || !in_array($type, ['broadcast', 'model', 'configuration'], true) || !is_string($id)
            || preg_match($type === 'broadcast' ? '/^[1-9][0-9]{0,18}$/D' : '/^[A-Za-z0-9:._-]{8,128}$/D', $id) !== 1
        ) {
            return $this->json(['error' => 'invalid_request'], 400);
        }
        try {
            return $this->json($progress->for($type, $id, $campaignId, $this->userId($request)));
        } catch (DomainException) {
            return $this->notFound();
        } catch (Throwable $exception) {
            Log::error('Falha ao consultar progresso da operação.', ['exception' => $exception::class]);

            return $this->json(['error' => 'unavailable'], 503);
        }
    }

    /** @param callable(int, int, int): array<mixed> $load */
    private function page(Request $request, callable $load): JsonResponse
    {
        $campaignId = $this->accessibleCampaign($request);
        if ($campaignId === null) {
            return $this->notFound();
        }

        return $this->json($load($campaignId, $this->userId($request), $this->positiveQuery($request, 'page') ?? 1));
    }

    private function accessibleCampaign(Request $request): ?int
    {
        $campaignId = $this->positiveQuery($request, 'campaign');

        return $campaignId !== null && $this->campaigns->forUser($campaignId, $this->userId($request)) !== false ? $campaignId : null;
    }

    private function notFound(): JsonResponse
    {
        return $this->json(['error' => 'not_found'], 404);
    }

    /** @param array<mixed> $body */
    private function json(array $body, int $status = 200): JsonResponse
    {
        return new JsonResponse($body, $status, self::NO_STORE, self::JSON_FLAGS);
    }
}
