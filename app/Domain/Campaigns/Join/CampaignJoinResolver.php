<?php

declare(strict_types=1);

namespace App\Domain\Campaigns\Join;

use App\Domain\Campaigns\CampaignLinkSeats;
use App\Domain\Campaigns\CampaignRepository;
use App\Domain\Campaigns\PanelCommunityQueue;
use App\Domain\Campaigns\CampaignSmartLinkRepository;
use App\Domain\WhatsApp\WhatsAppConnector;
use App\Domain\Workers\WorkerRuntime;
use Throwable;

/**
 * Destino de quem abre um link de campanha (antes public/join.php). O endereço com slug
 * (`https://dominio/slug`) leva à próxima Comunidade ou grupo com vaga, reservando um assento provisório para
 * espalhar os cliques de uma live; o link antigo com token (`/join?c=...`) continua funcionando.
 *
 * Nunca cria nem provisiona nada na requisição do visitante: quando falta um grupo, só reserva e avisa o worker.
 */
final class CampaignJoinResolver
{
    private const SLUG = '/^[a-z0-9](?:[a-z0-9-]{0,62}[a-z0-9])?$/';
    private const HOSTNAME = '/^(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}$/';
    private const INVITE = '#^https://chat\.whatsapp\.com/[A-Za-z0-9_-]{8,64}$#';

    public function __construct(
        private readonly CampaignSmartLinkRepository $links,
        private readonly CampaignLinkSeats $seats,
        private readonly CampaignRepository $campaigns,
        private readonly WhatsAppConnector $connector,
        private readonly WorkerRuntime $workers,
    ) {
    }

    /** Caminho rápido: enquanto os destinos do link estão no Redis, responde sem consultar o banco. */
    public function cached(string $host, string $slug): ?string
    {
        $hostname = $this->hostname($host);
        $slug = strtolower(trim($slug));

        return preg_match(self::SLUG, $slug) === 1 && preg_match(self::HOSTNAME, $hostname) === 1
            ? $this->seats->cachedRedirect($hostname, $slug)
            : null;
    }

    public function bySlug(string $host, string $requestedSlug): JoinOutcome
    {
        $hostname = $this->hostname($host);
        $slug = strtolower(trim($requestedSlug));
        if (preg_match(self::HOSTNAME, $hostname) !== 1 || preg_match(self::SLUG, trim($requestedSlug)) !== 1) {
            return JoinOutcome::notice('public.join.not_found', 'public.join.invalid_address', 404);
        }
        $target = $this->links->publicTarget($hostname, $slug);
        if (!is_array($target)) {
            $this->seats->forget($hostname, $slug);

            return JoinOutcome::notice('public.join.not_found', 'public.join.unpublished', 404);
        }
        if (($target['status'] ?? '') !== 'active' || ($target['campaign_status'] ?? '') !== 'active') {
            $this->seats->forget($hostname, $slug);

            return JoinOutcome::notice('public.join.unavailable', 'public.join.paused', 410);
        }
        if (isset($target['link_kind'], $target['link_capacity'], $target['link_candidates'])) {
            $this->seats->store($hostname, $slug, (string) $target['link_kind'], (int) $target['link_capacity'], $target['link_candidates']);
        }
        $inviteUrl = $this->validInvite($target['invite_url'] ?? null);
        if ($inviteUrl === null) {
            return JoinOutcome::notice('public.join.capacity_unavailable', 'public.join.capacity_full', 503);
        }
        if (isset($target['target_kind'], $target['target_id'])) {
            $this->seats->reserve((string) $target['target_kind'], (int) $target['target_id']);
        }

        return JoinOutcome::redirect($inviteUrl);
    }

    public function byToken(string $token): JoinOutcome
    {
        if (preg_match('/^[a-f0-9]{32}$/', $token) !== 1) {
            return JoinOutcome::notice('public.join.not_found', 'public.join.invalid_link', 404);
        }
        $target = $this->campaigns->smartLinkTarget($token);
        if (!is_array($target)) {
            return JoinOutcome::notice('public.join.link_unavailable', 'public.join.preparing_group', 503);
        }
        if ((string) ($target['structure_type'] ?? '') === 'community') {
            return $this->community($target);
        }

        $metadata = $this->connector->groupMetadata((string) $target['connection_id'], (string) $target['group_jid']);
        if (is_array($metadata) && isset($metadata['memberCount']) && is_numeric($metadata['memberCount'])) {
            $memberCount = max(0, (int) $metadata['memberCount']);
            $this->campaigns->updateMemberCount((int) $target['group_instance_id'], $memberCount);
            if ($memberCount >= (int) $target['group_capacity']) {
                try {
                    $next = $this->campaigns->reserveNextGroup((int) $target['campaign_id'], (int) $target['group_instance_id'], $memberCount);
                    if ($next !== null) {
                        $this->workers->signal(PanelCommunityQueue::NAME, $next['creation_key']);

                        return JoinOutcome::notice('public.join.preparing_next_group', 'public.join.updating_group', 503);
                    }
                    $target = $this->campaigns->smartLinkTarget($token);
                    if (!is_array($target)) {
                        return JoinOutcome::notice('public.join.preparing_next_group', 'public.join.updating_group', 503);
                    }
                } catch (Throwable) {
                    return JoinOutcome::notice('public.join.preparing_next_group', 'public.join.previous_group_full', 503);
                }
            }
        }
        $inviteUrl = $this->validInvite($target['invite_url'] ?? null);

        return $inviteUrl !== null
            ? JoinOutcome::redirect($inviteUrl)
            : JoinOutcome::notice('public.join.preparing_invite', 'public.join.group_invite_pending', 503);
    }

    /**
     * Convite da Comunidade lido no WhatsApp. A consulta não revoga nem troca o convite, e evita que um convite de
     * grupo guardado seja servido pelo link da campanha.
     *
     * @param array<mixed> $target
     */
    private function community(array $target): JoinOutcome
    {
        $communityId = is_string($target['community_jid'] ?? null) ? $target['community_jid'] : '';
        if (preg_match('/^[0-9-]{8,96}@g\.us$/', $communityId) !== 1) {
            return JoinOutcome::notice('public.join.preparing_invite', 'public.join.confirming_community', 503);
        }
        try {
            $invite = $this->connector->communityInvite((string) $target['connection_id'], $communityId);
            $inviteUrl = $this->validInvite(is_array($invite) ? ($invite['inviteUrl'] ?? null) : null);
            if ($inviteUrl === null) {
                return JoinOutcome::notice('public.join.preparing_invite', 'public.join.awaiting_invite', 503);
            }
            $this->campaigns->updateCommunityInvite((int) $target['campaign_id'], (int) $target['community_sequence'], $inviteUrl);

            return JoinOutcome::redirect($inviteUrl);
        } catch (Throwable) {
            return JoinOutcome::notice('public.join.invite_unavailable', 'public.join.confirmation_failed', 503);
        }
    }

    private function validInvite(mixed $inviteUrl): ?string
    {
        return is_string($inviteUrl) && preg_match(self::INVITE, $inviteUrl) === 1 ? $inviteUrl : null;
    }

    private function hostname(string $host): string
    {
        return preg_replace('/:\d+$/', '', strtolower(trim($host))) ?? '';
    }
}
