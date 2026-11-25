<?php

declare(strict_types=1);

namespace App\Domain\Campaigns\Panel;

use App\Domain\Campaigns\CampaignModelWorkflow;
use App\Domain\Campaigns\CampaignRepository;
use App\Domain\Security\AuditLogger;
use DomainException;
use LogicException;

/**
 * Rascunhos de atualização do modelo de Comunidade: aplicar ou excluir (antes
 * includes/campaign/actions/model-drafts.php).
 */
final class ModelDraftActions implements CampaignPanelAction
{
    public function __construct(
        private readonly CampaignRepository $campaigns,
        private readonly AuditLogger $audit,
    ) {
    }

    public function actions(): array
    {
        return ['execute_community_model_draft', 'delete_community_model_draft'];
    }

    public function handle(string $action, CampaignPanelInput $input): CampaignActionResult
    {
        $draftId = $input->positiveInt('draft_id');
        if ($action === 'delete_community_model_draft') {
            if ($draftId === null || !$this->campaigns->deleteCommunityTemplateDraftForUser($draftId, $input->campaignId, $input->userId)) {
                throw new LogicException(__('campaigns.detail.feedback.este_rascunho_nao_esta_mais_disponivel'));
            }
            $this->audit->record('campaign_community_template_draft_deleted', $input->userId, ['campaign_id' => $input->campaignId, 'draft_id' => $draftId]);

            return CampaignActionResult::success(__('campaigns.detail.feedback.rascunho_removido'));
        }

        $draft = $draftId !== null ? $this->campaigns->communityTemplateDraftForUser($draftId, $input->campaignId, $input->userId) : false;
        if (!is_array($draft)) {
            throw new DomainException('Rascunho indisponível.');
        }
        $stored = $this->campaigns->forUser($input->campaignId, $input->userId);
        if (!is_array($stored)) {
            throw new LogicException(__('campaigns.errors.not_found'));
        }
        $settings = CampaignModelWorkflow::settings($stored);
        $settings['generalChatEnabled'] = (bool) $draft['general_chat_enabled'];
        $operationId = $input->operationId($action);
        CampaignModelWorkflow::submit($input->campaignId, $input->userId, [
            'name' => $draft['model_name'], 'description' => $draft['model_description'],
            'image_path' => $draft['model_image_path'], 'mode' => 'now', 'draft_id' => $draftId,
            'settings' => $settings, 'capacity' => (int) $stored['group_capacity'],
        ], $operationId);

        return CampaignActionResult::success('Aplicação do rascunho registrada para processamento. Aguarde a confirmação no histórico.')
            ->withProgress('model', $operationId, 'model');
    }
}
