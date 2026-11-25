<?php

declare(strict_types=1);

namespace App\Domain\Campaigns\Panel;

use App\Domain\Campaigns\CampaignWhatsAppAccountRepository;
use App\Domain\Mcp\McpCampaignNumberAdditionTools;
use App\Domain\Security\AuditLogger;
use LogicException;

/**
 * Números do WhatsApp da campanha: incluir, tentar de novo, distribuir os disparos e remover (antes
 * includes/campaign/actions/numbers.php).
 */
final class NumberActions implements CampaignPanelAction
{
    public function __construct(
        private readonly CampaignWhatsAppAccountRepository $campaignAccounts,
        private readonly AuditLogger $audit,
    ) {
    }

    public function actions(): array
    {
        return ['add_campaign_whatsapp_account', 'retry_campaign_whatsapp_account', 'update_campaign_whatsapp_weights', 'remove_campaign_whatsapp_account'];
    }

    public function handle(string $action, CampaignPanelInput $input): CampaignActionResult
    {
        return match ($action) {
            'update_campaign_whatsapp_weights' => $this->updateWeights($input),
            'remove_campaign_whatsapp_account' => $this->remove($input),
            default => CampaignActionResult::redirectOnly(['number_operation' => (string) $this->request($input)['approval_id']]),
        };
    }

    /**
     * Pede a inclusão (ou nova tentativa) de um número; o trabalho no WhatsApp segue em segundo plano.
     *
     * @return array<mixed>
     */
    public function request(CampaignPanelInput $input): array
    {
        $accountId = $input->positiveInt('whatsapp_account_id');
        if ($accountId === null) {
            throw new LogicException(__('campaigns.detail.feedback.selecione_um_numero_conectado_para_continuar'));
        }

        return McpCampaignNumberAdditionTools::requestFromPanel($input->campaignId, $accountId, $input->userId);
    }

    private function updateWeights(CampaignPanelInput $input): CampaignActionResult
    {
        $distributionMode = $input->text('distribution_mode') !== '' ? $input->text('distribution_mode') : 'custom';
        $weights = [];
        foreach ($input->list('execution_weights') ?? [] as $rawAccountId => $rawWeight) {
            $accountId = filter_var($rawAccountId, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            // No modo igual, os percentuais arredondados da tela não contam.
            $weight = $distributionMode === 'equal' ? 1 : filter_var($rawWeight, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0, 'max_range' => 100]]);
            if (is_int($accountId) && is_int($weight)) {
                $weights[$accountId] = $weight;
            }
        }
        $this->campaignAccounts->updateWeights($input->campaignId, $input->userId, $weights, null, null, $distributionMode);
        $this->audit->record('campaign_whatsapp_weights_updated', $input->userId, [
            'campaign_id' => $input->campaignId,
            'weights' => $weights,
            'distribution_mode' => $distributionMode,
        ]);

        return CampaignActionResult::success(__('campaigns.detail.feedback.distribuicao_dos_disparos_atualizada'));
    }

    private function remove(CampaignPanelInput $input): CampaignActionResult
    {
        $accountId = $input->positiveInt('whatsapp_account_id');
        if ($accountId === null) {
            throw new LogicException(__('campaigns.detail.feedback.selecione_um_numero_valido_para_remover'));
        }
        $removal = $this->campaignAccounts->removeFromCampaign($input->campaignId, $accountId, $input->userId);
        $this->audit->record('campaign_whatsapp_account_removed', $input->userId, [
            'campaign_id' => $input->campaignId,
            'whatsapp_account_id' => (int) $removal['removed_account_id'],
            'replacement_account_id' => (int) $removal['replacement_account_id'],
        ]);

        return CampaignActionResult::success(__('campaigns.detail.feedback.numero_removido_da_campanha_a_distribuicao_foi_recalculada_a'));
    }
}
