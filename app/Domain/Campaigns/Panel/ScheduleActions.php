<?php

declare(strict_types=1);

namespace App\Domain\Campaigns\Panel;

use App\Domain\Accounts\InstallationPolicy;
use App\Domain\Campaigns\CampaignModelWorkflow;
use App\Domain\Campaigns\CampaignRepository;
use App\Domain\Campaigns\CampaignScheduleDate;
use App\Domain\Mcp\McpScheduleEditTools;
use App\Domain\Mcp\McpScheduleRouteTools;
use App\Domain\Security\AuditLogger;
use App\Domain\WhatsApp\WhatsAppConnector;
use LogicException;

/**
 * Agendamentos de disparo, enquete e atualização do modelo: mudar a data ou cancelar (antes
 * includes/campaign/actions/schedules.php). Um agendamento com edição do MCP em andamento não é tocado.
 */
final class ScheduleActions implements CampaignPanelAction
{
    public function __construct(
        private readonly CampaignRepository $campaigns,
        private readonly CampaignScheduleDate $dates,
        private readonly WhatsAppConnector $connector,
        private readonly AuditLogger $audit,
    ) {
    }

    public function actions(): array
    {
        return ['reschedule_campaign_broadcast', 'reschedule_community_model_update', 'delete_campaign_schedule'];
    }

    public function handle(string $action, CampaignPanelInput $input): CampaignActionResult
    {
        return $action === 'delete_campaign_schedule' ? $this->delete($input) : $this->reschedule($action, $input);
    }

    private function reschedule(string $action, CampaignPanelInput $input): CampaignActionResult
    {
        if (!InstallationPolicy::allows('campaigns')) {
            throw new LogicException(__('campaigns.detail.feedback.o_agendamento_esta_disponivel_somente_no_plano_plus'));
        }
        $scheduleId = $input->positiveInt('schedule_id');
        if ($scheduleId === null) {
            throw new LogicException(__('campaigns.detail.feedback.agendamento_invalido'));
        }
        $scheduledAt = $this->dates->parseBroadcastSchedule($input->text('scheduled_at'));
        $isBroadcast = $action === 'reschedule_campaign_broadcast';
        $schedule = $isBroadcast
            ? $this->campaigns->scheduledBroadcastForUser($scheduleId, $input->campaignId, $input->userId)
            : $this->campaigns->scheduledCommunityTemplateUpdateForUser($scheduleId, $input->campaignId, $input->userId);
        if (!is_array($schedule)) {
            throw new LogicException(__('campaigns.detail.feedback.este_agendamento_nao_esta_mais_disponivel_para_edicao'));
        }
        if (!$isBroadcast) {
            CampaignModelWorkflow::submit($input->campaignId, $input->userId, [
                'name' => $schedule['model_name'], 'description' => $schedule['model_description'],
                'image_path' => $schedule['model_image_path'], 'mode' => 'scheduled', 'schedule_id' => $scheduleId,
                'scheduled_at' => $input->text('scheduled_at'),
            ], $input->operationId($action));

            return CampaignActionResult::success('Reagendamento do modelo registrado para processamento.');
        }

        [$connectionId, $jobId] = $this->connectorJob($schedule);
        if (!is_array($this->connector->rescheduleCommunityBroadcast($connectionId, $jobId, BroadcastDispatcher::utc($scheduledAt)))) {
            throw new LogicException(__('campaigns.detail.feedback.este_agendamento_ja_comecou_ou_nao_pode_ser_atualizado_no_co'));
        }
        if (!$this->campaigns->rescheduleBroadcastForUser($scheduleId, $input->campaignId, $input->userId, $this->dates->campaignScheduleStorageDate($scheduledAt))) {
            throw new LogicException(__('campaigns.detail.feedback.o_conector_foi_atualizado_mas_nao_foi_possivel_salvar_o_novo'));
        }
        $this->audit->record('campaign_broadcast_rescheduled', $input->userId, ['campaign_id' => $input->campaignId, 'schedule_id' => $scheduleId]);

        return CampaignActionResult::success(__('campaigns.detail.feedback.schedule_changed', [
            'type' => __('campaigns.detail.feedback.disparo_em_massa'),
            'date' => BroadcastDispatcher::scheduledLabel($scheduledAt),
        ]));
    }

    private function delete(CampaignPanelInput $input): CampaignActionResult
    {
        $scheduleId = $input->positiveInt('schedule_id');
        $type = $input->text('schedule_type');
        if ($scheduleId === null || !in_array($type, ['broadcast', 'poll', 'model_update'], true)) {
            throw new LogicException(__('campaigns.detail.feedback.agendamento_invalido'));
        }
        $isBroadcast = $type !== 'model_update';
        $schedule = $isBroadcast
            ? $this->campaigns->scheduledBroadcastForUser($scheduleId, $input->campaignId, $input->userId)
            : $this->campaigns->scheduledCommunityTemplateUpdateForUser($scheduleId, $input->campaignId, $input->userId);
        if (!is_array($schedule) || ($isBroadcast && ($schedule['schedule_type'] ?? '') !== $type)) {
            throw new LogicException(__('campaigns.detail.feedback.este_agendamento_nao_esta_mais_disponivel'));
        }
        if (!$isBroadcast) {
            CampaignModelWorkflow::submit($input->campaignId, $input->userId, [
                'name' => $schedule['model_name'], 'description' => $schedule['model_description'],
                'image_path' => $schedule['model_image_path'], 'mode' => 'cancel', 'schedule_id' => $scheduleId,
            ], $input->operationId('delete_campaign_schedule'));

            return CampaignActionResult::success('Cancelamento do modelo registrado. Aguarde a confirmação no histórico.');
        }

        [$connectionId, $jobId] = $this->connectorJob($schedule);
        $cancelled = $this->connector->cancelCommunityBroadcast($connectionId, $jobId);
        if (!is_array($cancelled) || ($cancelled['cancelled'] ?? false) !== true) {
            throw new LogicException(__('campaigns.detail.feedback.este_agendamento_ja_comecou_ou_nao_pode_ser_cancelado_no_con'));
        }
        if (!$this->campaigns->deleteScheduledBroadcastForUser($scheduleId, $input->campaignId, $input->userId)) {
            throw new LogicException(__('campaigns.detail.feedback.o_agendamento_foi_cancelado_no_conector_mas_nao_foi_possivel'));
        }
        $this->audit->record('campaign_broadcast_schedule_deleted', $input->userId, ['campaign_id' => $input->campaignId, 'schedule_id' => $scheduleId]);

        return CampaignActionResult::success(__('campaigns.detail.feedback.agendamento_cancelado_e_removido'));
    }

    /**
     * Conexão e job do agendamento no conector; recusa se uma edição pelo MCP estiver em andamento.
     *
     * @param array<mixed> $schedule
     * @return array{0: string, 1: string}
     */
    private function connectorJob(array $schedule): array
    {
        $connectionId = (string) ($schedule['connection_id'] ?? '');
        $jobId = (string) ($schedule['connector_job_id'] ?? '');
        if ($connectionId === '' || preg_match('/^[0-9a-f-]{36}$/i', $jobId) !== 1) {
            throw new LogicException(__('campaigns.detail.feedback.nao_foi_possivel_localizar_este_agendamento_no_conector_do_w'));
        }
        if (McpScheduleEditTools::hasBlockingIntent($connectionId, $jobId) || McpScheduleRouteTools::hasBlockingIntent($connectionId, $jobId)) {
            throw new LogicException(__('settings.mcp.schedule_edit_pending'));
        }

        return [$connectionId, $jobId];
    }
}
