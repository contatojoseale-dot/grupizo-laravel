<?php

declare(strict_types=1);

namespace App\Domain\Campaigns\Panel;

use App\Domain\Accounts\InstallationPolicy;
use App\Domain\Campaigns\CampaignRepository;
use App\Domain\Campaigns\CampaignScheduleDate;
use App\Domain\Campaigns\CampaignScheduledReplacementService;
use App\Domain\Security\AuditLogger;
use App\Domain\WhatsApp\WhatsAppConnector;
use LogicException;

/**
 * Enquete enviada às Comunidades, agora ou agendada; também substitui um agendamento de enquete existente (antes
 * includes/campaign/actions/polls.php).
 */
final class PollActions implements CampaignPanelAction
{
    public function __construct(
        private readonly CampaignRepository $campaigns,
        private readonly BroadcastDispatcher $dispatcher,
        private readonly CampaignScheduleDate $dates,
        private readonly WhatsAppConnector $connector,
        private readonly AuditLogger $audit,
    ) {
    }

    public function actions(): array
    {
        return ['create_campaign_poll'];
    }

    public function handle(string $action, CampaignPanelInput $input): CampaignActionResult
    {
        $question = $input->trimmed('poll_question');
        [$options, $invalidOption] = $this->options($input->list('poll_options'));
        $selectableCount = $input->flag('poll_allow_multiple') ? count($options) : 1;
        $deliveryMode = $input->text('poll_delivery_mode');
        $scheduleId = $input->optionalPositiveInt('poll_schedule_id');
        $schedule = is_int($scheduleId) ? $this->campaigns->scheduledBroadcastForUser($scheduleId, $input->campaignId, $input->userId) : false;

        if (!InstallationPolicy::allows('campaigns')) {
            throw new LogicException(__('campaigns.detail.feedback.as_enquetes_estao_disponiveis_somente_no_plano_plus'));
        }
        if (($input->flag('schedule_edit_intent') && $scheduleId === null)
            || ($scheduleId !== null && (!is_array($schedule) || ($schedule['schedule_type'] ?? '') !== 'poll'))) {
            throw new LogicException(__('campaigns.detail.feedback.este_agendamento_de_enquete_nao_esta_mais_disponivel'));
        }
        if (!in_array($deliveryMode, ['now', 'scheduled'], true)) {
            throw new LogicException(__('campaigns.detail.feedback.escolha_quando_deseja_enviar_esta_enquete'));
        }
        if ($question === '' || mb_strlen($question) > 255 || preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', $question) === 1) {
            throw new LogicException(__('campaigns.detail.feedback.escreva_uma_pergunta_com_ate_255_caracteres'));
        }
        if ($invalidOption || count($options) < 2 || count($options) > 12) {
            throw new LogicException(__('campaigns.detail.feedback.adicione_de_2_a_12_opcoes_diferentes_com_ate_100_caracteres'));
        }
        $targets = $this->dispatcher->targets(
            $input,
            $input->positiveIntList('poll_community_ids'),
            'campaigns.detail.feedback.selecione_entre_1_e_100_comunidades_para_esta_enquete',
            'campaigns.detail.feedback.uma_ou_mais_comunidades_nao_estao_disponiveis_para_esta_enqu',
        );

        $scheduledAt = $deliveryMode === 'scheduled' ? $this->dates->parseBroadcastSchedule($input->text('poll_scheduled_at')) : null;
        if (is_array($schedule)) {
            CampaignScheduledReplacementService::production()->cancelForReplacement($schedule, true, $input->campaignId, $input->userId);
        }
        $broadcastId = $this->campaigns->createPollBroadcast(
            $input->campaignId,
            $input->userId,
            $question,
            $options,
            $selectableCount,
            $deliveryMode,
            'scheduled',
            $scheduledAt !== null ? $this->dates->campaignScheduleStorageDate($scheduledAt) : null,
            $targets,
        );
        $sender = $this->dispatcher->dispatch(
            $broadcastId,
            $input,
            $targets,
            fn (string $connectionId, array $communityIds, array $routes, string $operationId): ?array => $scheduledAt !== null
                ? $this->connector->scheduleCommunityPoll($connectionId, $communityIds, $question, $options, $selectableCount, BroadcastDispatcher::utc($scheduledAt), $routes, $operationId)
                : $this->connector->queueCommunityPoll($connectionId, $communityIds, $question, $options, $selectableCount, $routes, $operationId),
            __('campaigns.detail.feedback.poll_dispatch_uncertain'),
            __('campaigns.detail.feedback.nao_foi_possivel_registrar_esta_enquete_no_conector_do_whats'),
        );
        $this->audit->record($scheduledAt !== null ? 'campaign_poll_scheduled' : 'campaign_poll_queued', $input->userId, [
            'campaign_id' => $input->campaignId,
            'whatsapp_account_id' => (int) $sender['id'],
            'targets' => count($targets),
            'options' => count($options),
        ]);

        if ($scheduledAt !== null) {
            return CampaignActionResult::success(__('campaigns.detail.feedback.poll_scheduled', ['date' => BroadcastDispatcher::scheduledLabel($scheduledAt)]));
        }

        return CampaignActionResult::success(__('campaigns.detail.feedback.enquete_adicionada_a_fila_do_whatsapp'))
            ->withProgress('broadcast', (string) $broadcastId, 'poll');
    }

    /**
     * Opções preenchidas, sem repetição (sem diferenciar maiúsculas) e com até 100 caracteres.
     *
     * @param array<mixed>|null $raw
     * @return array{0: list<string>, 1: bool} as opções válidas e se alguma foi recusada
     */
    private function options(?array $raw): array
    {
        $options = [];
        $seen = [];
        $invalid = $raw === null;
        foreach ($raw ?? [] as $value) {
            $option = trim(is_scalar($value) ? (string) $value : '');
            $key = mb_strtolower($option, 'UTF-8');
            if ($option === '' || mb_strlen($option) > 100 || isset($seen[$key])) {
                $invalid = true;
                continue;
            }
            $seen[$key] = true;
            $options[] = $option;
        }

        return [$options, $invalid];
    }
}
