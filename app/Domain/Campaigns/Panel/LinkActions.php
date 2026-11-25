<?php

declare(strict_types=1);

namespace App\Domain\Campaigns\Panel;

use App\Domain\Campaigns\CampaignSmartLinkRepository;
use LogicException;

/**
 * Endereço do link inteligente da campanha (antes includes/campaign/actions/link.php).
 */
final class LinkActions implements CampaignPanelAction
{
    public function __construct(private readonly CampaignSmartLinkRepository $links)
    {
    }

    public function actions(): array
    {
        return ['save_campaign_link'];
    }

    public function handle(string $action, CampaignPanelInput $input): CampaignActionResult
    {
        $campaign = $input->campaign;
        $hasTarget = !empty($campaign['active_group_jid'])
            || ((string) ($campaign['structure_type'] ?? '') === 'community' && !empty($campaign['community_jid']));
        if ((string) ($campaign['status'] ?? '') !== 'active' || !$hasTarget) {
            throw new LogicException(__('campaigns.detail.feedback.crie_e_ative_a_primeira_comunidade_antes_de_configurar_o_lin'));
        }
        $link = $this->links->save($input->userId, $campaign, $input->text('campaign_slug'));

        return CampaignActionResult::success(__('campaigns.detail.feedback.smart_link_updated', ['url' => $this->links->url($link)]));
    }
}
