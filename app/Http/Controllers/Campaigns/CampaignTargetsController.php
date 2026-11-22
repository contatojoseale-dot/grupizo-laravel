<?php

declare(strict_types=1);

namespace App\Http\Controllers\Campaigns;

use App\Domain\Accounts\InstallationPolicy;
use App\Domain\Campaigns\CampaignRepository;
use App\Domain\Clients\ClientContext;
use App\Domain\Security\AuditLogger;
use App\Domain\WhatsApp\WhatsAppConnector;
use App\Http\Controllers\Campaigns\Concerns\ReadsCampaignRequest;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use LogicException;
use RuntimeException;
use Throwable;

/**
 * Grupos e Comunidades do WhatsApp da campanha que ainda podem ser adicionados a ela (antes
 * public/api/campaign-available-groups.php e campaign-available-communities.php) e o convite atualizado de uma
 * Comunidade da campanha (antes public/api/community-invite.php).
 */
final class CampaignTargetsController extends Controller
{
    use ReadsCampaignRequest;

    private const HEADERS = ['Cache-Control' => 'no-store, private'];

    public function __construct(
        private readonly CampaignRepository $campaigns,
        private readonly WhatsAppConnector $connector,
    ) {
    }

    public function availableGroups(Request $request): JsonResponse
    {
        $campaign = $this->activeCampaign($request);
        if (is_int($campaign)) {
            return $this->json(['error' => $campaign === 403 ? 'plus_required' : 'not_found'], $campaign);
        }
        if ((string) ($campaign['structure_type'] ?? '') !== 'group' || (is_string($campaign['community_jid'] ?? null) && $campaign['community_jid'] !== '')) {
            return $this->json(['error' => 'not_available'], 404);
        }
        $groups = $this->connector->availableGroups((string) $campaign['whatsapp_connection_id']);
        if ($groups === null) {
            return $this->json(['error' => 'groups_unavailable'], 503);
        }

        return $this->json(['groups' => $this->unassigned($groups, 'groupId', $this->campaigns->assignedGroupJidsForUser($this->userId($request)), 'Grupo sem nome')]);
    }

    public function availableCommunities(Request $request): JsonResponse
    {
        $campaign = $this->activeCampaign($request);
        if (is_int($campaign)) {
            return $this->json(['error' => $campaign === 403 ? 'plus_required' : 'not_found'], $campaign);
        }
        if ((string) ($campaign['structure_type'] ?? '') !== 'community' || !is_string($campaign['community_jid'] ?? null) || $campaign['community_jid'] === '') {
            return $this->json(['error' => 'not_available'], 404);
        }
        $communities = $this->connector->availableCommunities((string) $campaign['whatsapp_connection_id']);
        if ($communities === null) {
            return $this->json(['error' => 'communities_unavailable'], 503);
        }

        return $this->json(['communities' => $this->unassigned($communities, 'communityId', $this->campaigns->assignedCommunityJidsForUser($this->userId($request)), 'Comunidade sem nome')]);
    }

    /** Pede ao WhatsApp um convite válido para a Comunidade e o guarda; a Comunidade precisa ser do cliente ativo. */
    public function communityInvite(Request $request, ClientContext $clientContext, AuditLogger $audit): JsonResponse
    {
        $campaignId = $this->positiveQuery($request, 'campaign');
        $instanceId = $this->positiveQuery($request, 'community');
        $userId = $this->userId($request);
        try {
            $activeClient = $clientContext->current($userId, $request);
            if ($campaignId === null || $instanceId === null || $activeClient === null) {
                throw new LogicException(__('groups.invite_api.select_community'));
            }
            $campaign = $this->campaigns->forUser($campaignId, $userId);
            $community = $this->campaigns->communityInstanceForUser($instanceId, $campaignId, $userId);
            if (
                !is_array($campaign) || (int) ($campaign['client_id'] ?? 0) !== $activeClient['id'] || !is_array($community)
                || !in_array((string) ($community['status'] ?? ''), ['active', 'full'], true)
                || !is_string($community['community_jid'] ?? null) || $community['community_jid'] === ''
            ) {
                throw new LogicException(__('groups.invite_api.unavailable'));
            }
            $connectionId = (string) ($campaign['whatsapp_connection_id'] ?? '');
            $status = $connectionId !== '' ? $this->connector->connectionStatus($connectionId) : null;
            if (!is_array($status) || ($status['status'] ?? null) !== 'connected') {
                throw new LogicException(__('groups.invite_api.reconnect_update'));
            }
            $invite = $this->connector->communityInvite($connectionId, $community['community_jid']);
            $inviteUrl = is_string($invite['inviteUrl'] ?? null) ? $invite['inviteUrl'] : '';
            if (preg_match('#^https://chat\.whatsapp\.com/[A-Za-z0-9_-]{8,64}$#D', $inviteUrl) !== 1) {
                $connectorError = $this->connector->lastError();
                throw new LogicException(is_array($connectorError) && is_string($connectorError['message'] ?? null) ? $connectorError['message'] : __('groups.invite_api.invalid_invite'));
            }
            if (!$this->campaigns->updateCommunityInstanceInviteForUser($instanceId, $campaignId, $userId, $inviteUrl)) {
                throw new RuntimeException('Unable to store the community invite.');
            }
            $audit->record('whatsapp_invite_requested', $userId, [
                'campaign_id' => $campaignId,
                'community_instance_id' => $instanceId,
                'entity_type' => 'community',
            ], $request);

            return $this->json(['inviteUrl' => $inviteUrl]);
        } catch (LogicException $exception) {
            $connectorError = $this->connector->lastError();
            $statusCode = is_array($connectorError) ? (int) ($connectorError['status_code'] ?? 422) : 422;

            return $this->json([
                'error' => $exception->getMessage(),
                'code' => is_array($connectorError) ? ($connectorError['code'] ?? 'VALIDATION_FAILED') : 'VALIDATION_FAILED',
                'retryable' => is_array($connectorError) && ($connectorError['retryable'] ?? false) === true,
            ], in_array($statusCode, [409, 422, 429, 503], true) ? $statusCode : 422);
        } catch (Throwable $exception) {
            Log::error('Falha ao atualizar convite da Comunidade.', ['exception' => $exception::class, 'message' => $exception->getMessage()]);

            return $this->json(['error' => __('groups.invite_api.update_failed')], 500);
        }
    }

    /**
     * A campanha ativa do usuário, ou o código HTTP da recusa.
     *
     * @return array<mixed>|int
     */
    private function activeCampaign(Request $request): array|int
    {
        $campaignId = $this->positiveQuery($request, 'campaign');
        if ($campaignId === null) {
            return 404;
        }
        if (!InstallationPolicy::allows('campaigns')) {
            return 403;
        }
        $campaign = $this->campaigns->forUser($campaignId, $this->userId($request));

        return is_array($campaign) && (string) ($campaign['status'] ?? '') === 'active' ? $campaign : 404;
    }

    /**
     * Itens do WhatsApp que ainda não pertencem a nenhuma campanha, em ordem alfabética.
     *
     * @param array<mixed> $items
     * @param list<string> $assignedJids
     * @return list<array<string, int|string>>
     */
    private function unassigned(array $items, string $idKey, array $assignedJids, string $unnamed): array
    {
        $assigned = array_fill_keys($assignedJids, true);
        $available = [];
        foreach ($items as $item) {
            if (!is_array($item)) {
                continue;
            }
            $id = is_string($item[$idKey] ?? null) ? $item[$idKey] : '';
            if (preg_match('/^[0-9-]{8,96}@g\.us$/', $id) !== 1 || isset($assigned[$id])) {
                continue;
            }
            $name = is_string($item['name'] ?? null) ? trim($item['name']) : '';
            $memberCount = filter_var($item['memberCount'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]);
            $available[] = [
                $idKey => $id,
                'name' => $name !== '' ? $name : $unnamed,
                'description' => is_string($item['description'] ?? null) ? $item['description'] : '',
                'memberCount' => is_int($memberCount) ? $memberCount : 0,
            ];
        }
        usort($available, static fn (array $first, array $second): int => strcasecmp((string) $first['name'], (string) $second['name']));

        return $available;
    }

    /** @param array<mixed> $body */
    private function json(array $body, int $status = 200): JsonResponse
    {
        return new JsonResponse($body, $status, self::HEADERS, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }
}
