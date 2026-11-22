<?php

declare(strict_types=1);

namespace App\Domain\Campaigns\Panel;

use App\Domain\Accounts\InstallationPolicy;
use App\Domain\Campaigns\CampaignRepository;
use App\Domain\Campaigns\CampaignScheduleDate;
use App\Domain\Campaigns\CampaignScheduledReplacementService;
use App\Domain\Security\AuditLogger;
use App\Domain\WhatsApp\WhatsAppConnector;
use DateTimeImmutable;
use LogicException;

/**
 * Disparo em massa para as Comunidades: enviar agora, agendar ou salvar rascunho, e enviar ou excluir um rascunho
 * (antes includes/campaign/actions/broadcasts.php).
 */
final class BroadcastActions implements CampaignPanelAction
{
    private const CONTROL_CHARACTERS = '/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u';

    public function __construct(
        private readonly CampaignRepository $campaigns,
        private readonly CampaignPanelMedia $media,
        private readonly BroadcastDispatcher $dispatcher,
        private readonly CampaignScheduleDate $dates,
        private readonly WhatsAppConnector $connector,
        private readonly AuditLogger $audit,
    ) {
    }

    public function actions(): array
    {
        return ['create_campaign_broadcast', 'execute_campaign_broadcast_draft', 'delete_campaign_broadcast_draft'];
    }

    public function handle(string $action, CampaignPanelInput $input): CampaignActionResult
    {
        return match ($action) {
            'execute_campaign_broadcast_draft' => $this->executeDraft($input),
            'delete_campaign_broadcast_draft' => $this->deleteDraft($input),
            default => $this->create($input),
        };
    }

    private function create(CampaignPanelInput $input): CampaignActionResult
    {
        $message = $input->trimmed('broadcast_message');
        $disableReplies = $input->flag('broadcast_disable_replies');
        $removeAudio = $input->flag('broadcast_remove_audio');
        $draftId = $input->optionalPositiveInt('broadcast_draft_id');
        $draft = is_int($draftId) ? $this->campaigns->draftBroadcastForUser($draftId, $input->campaignId, $input->userId) : false;
        $scheduleId = $input->optionalPositiveInt('broadcast_schedule_id');
        $schedule = is_int($scheduleId) ? $this->campaigns->scheduledBroadcastForUser($scheduleId, $input->campaignId, $input->userId) : false;
        // A edição de um rascunho ou agendamento reaproveita a mídia já salva, salvo pedido para remover o áudio.
        $reusableImage = $this->storedPath(is_array($draft) ? $draft['image_path'] ?? null : null)
            ?? $this->storedPath(is_array($schedule) ? $schedule['image_path'] ?? null : null);
        $reusableAudio = $removeAudio ? null : ($this->storedPath(is_array($draft) ? $draft['audio_path'] ?? null : null)
            ?? $this->storedPath(is_array($schedule) ? $schedule['audio_path'] ?? null : null));
        $hasImage = $input->hasFile('broadcast_image') || $reusableImage !== null;
        $hasAudio = $input->hasFile('broadcast_audio') || $reusableAudio !== null;
        $deliveryMode = $input->text('broadcast_delivery_mode');
        $requestedIds = $input->positiveIntList('community_ids');

        if (!InstallationPolicy::allows('campaigns')) {
            throw new LogicException(__('campaigns.detail.feedback.os_disparos_em_massa_estao_disponiveis_somente_no_plano_plus'));
        }
        if ($draftId !== null && !is_array($draft)) {
            throw new LogicException(__('campaigns.detail.feedback.este_rascunho_de_disparo_nao_esta_mais_disponivel'));
        }
        if (($input->flag('schedule_edit_intent') && $scheduleId === null) || ($scheduleId !== null && !is_array($schedule))) {
            throw new LogicException(__('campaigns.detail.feedback.este_agendamento_de_disparo_nao_esta_mais_disponivel'));
        }
        if ($draftId !== null && $scheduleId !== null) {
            throw new LogicException(__('campaigns.detail.feedback.nao_foi_possivel_identificar_a_origem_deste_disparo_atualize'));
        }
        if (!in_array($deliveryMode, ['now', 'scheduled', 'draft'], true)) {
            throw new LogicException(__('campaigns.detail.feedback.escolha_quando_deseja_enviar_esta_mensagem'));
        }
        if ($hasAudio && ($message !== '' || $hasImage)) {
            throw new LogicException(__('campaigns.detail.feedback.a_mensagem_de_voz_deve_ser_enviada_sozinha_remova_o_texto_e'));
        }
        if (($message === '' && !$hasImage && !$hasAudio) || mb_strlen($message) > 4_000 || preg_match(self::CONTROL_CHARACTERS, $message) === 1) {
            throw new LogicException(__('campaigns.detail.feedback.escreva_uma_mensagem_envie_uma_imagem_ou_adicione_uma_mensag'));
        }
        $targets = $this->dispatcher->targets($input, $requestedIds, 'campaigns.detail.feedback.selecione_entre_1_e_100_comunidades_para_este_disparo', 'campaigns.detail.feedback.uma_ou_mais_comunidades_nao_estao_disponiveis_para_este_disp');

        $imagePath = $this->media->messageImage($input->file('broadcast_image')) ?? $reusableImage;
        $audioPath = $this->media->voiceNote($input->file('broadcast_audio')) ?? $reusableAudio;
        $scheduledAt = $deliveryMode === 'scheduled' ? $this->dates->parseBroadcastSchedule($input->text('broadcast_scheduled_at')) : null;
        if (is_array($schedule)) {
            CampaignScheduledReplacementService::production()->cancelForReplacement($schedule, true, $input->campaignId, $input->userId);
        }
        $broadcastId = $this->campaigns->createBroadcast(
            $input->campaignId,
            $input->userId,
            $message,
            $imagePath,
            $deliveryMode,
            $deliveryMode === 'draft' ? 'draft' : 'scheduled',
            $scheduledAt !== null ? $this->dates->campaignScheduleStorageDate($scheduledAt) : null,
            $targets,
            $disableReplies,
            null,
            null,
            $audioPath,
        );
        if ($deliveryMode === 'draft') {
            $this->replaceDraft($draftId, $broadcastId, $input);
            $this->audit->record('campaign_broadcast_draft_saved', $input->userId, ['campaign_id' => $input->campaignId, 'targets' => count($targets)]);

            return CampaignActionResult::success(trans_choice('campaigns.detail.feedback.draft_saved', count($targets)));
        }

        $sender = $this->dispatcher->dispatch(
            $broadcastId,
            $input,
            $targets,
            fn (string $connectionId, array $communityIds, array $routes, string $operationId): ?array => $scheduledAt !== null
                ? $this->connector->scheduleCommunityBroadcast($connectionId, $communityIds, $message, $imagePath, BroadcastDispatcher::utc($scheduledAt), $disableReplies, $audioPath, $routes, $operationId)
                : $this->connector->queueCommunityBroadcast($connectionId, $communityIds, $message, $imagePath, $disableReplies, $audioPath, $routes, $operationId),
            __('campaigns.detail.feedback.broadcast_dispatch_uncertain'),
            __('campaigns.detail.feedback.nao_foi_possivel_registrar_este_disparo_no_conector_do_whats'),
        );
        $this->replaceDraft($draftId, $broadcastId, $input);
        $this->audit->record($scheduledAt !== null ? 'campaign_broadcast_scheduled' : 'campaign_broadcast_queued', $input->userId, [
            'campaign_id' => $input->campaignId,
            'whatsapp_account_id' => (int) $sender['id'],
            'targets' => count($targets),
        ]);

        return $this->sentResult($scheduledAt, $broadcastId);
    }

    private function executeDraft(CampaignPanelInput $input): CampaignActionResult
    {
        if (!InstallationPolicy::allows('campaigns')) {
            throw new LogicException(__('campaigns.detail.feedback.os_disparos_em_massa_estao_disponiveis_somente_no_plano_plus'));
        }
        $draftId = $input->positiveInt('draft_id');
        if ($draftId === null) {
            throw new LogicException(__('campaigns.detail.feedback.nao_foi_possivel_localizar_este_rascunho'));
        }
        $draft = $this->campaigns->draftBroadcastForUser($draftId, $input->campaignId, $input->userId);
        if (!is_array($draft) || $draft['community_instance_ids'] === []) {
            throw new LogicException(__('campaigns.detail.feedback.este_rascunho_nao_esta_mais_disponivel'));
        }
        $targets = $this->campaigns->activeCommunityInstancesForBroadcast($input->campaignId, $input->userId, $draft['community_instance_ids']);
        if (count($targets) !== count($draft['community_instance_ids'])) {
            throw new LogicException(__('campaigns.detail.feedback.uma_ou_mais_comunidades_deste_rascunho_nao_estao_mais_dispon'));
        }
        $imagePath = $this->storedPath($draft['image_path'] ?? null);
        $audioPath = $this->storedPath($draft['audio_path'] ?? null);
        $disableReplies = (int) ($draft['disable_replies'] ?? 0) === 1;
        $sender = $this->dispatcher->dispatch(
            $draftId,
            $input,
            $targets,
            fn (string $connectionId, array $communityIds, array $routes, string $operationId): ?array => $this->connector->queueCommunityBroadcast(
                $connectionId,
                $communityIds,
                (string) $draft['message_text'],
                $imagePath,
                $disableReplies,
                $audioPath,
                $routes,
                $operationId,
            ),
            __('campaigns.detail.feedback.draft_dispatch_uncertain'),
            __('campaigns.detail.feedback.nao_foi_possivel_adicionar_este_rascunho_a_fila_do_whatsapp'),
        );
        $this->audit->record('campaign_broadcast_draft_queued', $input->userId, [
            'campaign_id' => $input->campaignId,
            'whatsapp_account_id' => (int) $sender['id'],
            'draft_id' => $draftId,
            'targets' => count($targets),
        ]);

        return CampaignActionResult::success(__('campaigns.detail.feedback.rascunho_adicionado_a_fila_o_whatsapp_confirmara_cada_comuni'))
            ->withProgress('broadcast', (string) $draftId, 'broadcast');
    }

    private function deleteDraft(CampaignPanelInput $input): CampaignActionResult
    {
        $draftId = $input->positiveInt('draft_id');
        if ($draftId === null || !$this->campaigns->deleteDraftBroadcastForUser($draftId, $input->campaignId, $input->userId)) {
            throw new LogicException(__('campaigns.detail.feedback.este_rascunho_nao_esta_mais_disponivel'));
        }
        $this->audit->record('campaign_broadcast_draft_deleted', $input->userId, ['campaign_id' => $input->campaignId, 'draft_id' => $draftId]);

        return CampaignActionResult::success(__('campaigns.detail.feedback.rascunho_removido'));
    }


    private function sentResult(?DateTimeImmutable $scheduledAt, int $broadcastId): CampaignActionResult
    {
        if ($scheduledAt !== null) {
            return CampaignActionResult::success(__('campaigns.detail.feedback.broadcast_scheduled', ['date' => BroadcastDispatcher::scheduledLabel($scheduledAt)]));
        }

        return CampaignActionResult::success(__('campaigns.detail.feedback.disparo_adicionado_a_fila_o_whatsapp_confirmara_cada_comunid'))
            ->withProgress('broadcast', (string) $broadcastId, 'broadcast');
    }

    /** O rascunho de origem sai depois que a nova versão foi gravada. */
    private function replaceDraft(int|false|null $draftId, int $broadcastId, CampaignPanelInput $input): void
    {
        if (is_int($draftId) && $draftId !== $broadcastId) {
            $this->campaigns->deleteDraftBroadcastForUser($draftId, $input->campaignId, $input->userId);
        }
    }

    private function storedPath(mixed $path): ?string
    {
        return is_string($path) && $path !== '' ? $path : null;
    }
}
