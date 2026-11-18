<?php

declare(strict_types=1);

final class CampaignScheduledReplacementService
{
    public function __construct(
        private readonly Closure $cancelBroadcast,
        private readonly Closure $cancelModelUpdate,
        private readonly Closure $deleteBroadcast,
        private readonly Closure $deleteModelUpdate,
        private readonly ?Closure $hasPendingMcpEdit = null,
    ) {
    }

    public static function production(): self
    {
        return new self(
            static fn (string $connectionId, string $jobId): ?array => WhatsAppConnector::cancelCommunityBroadcast($connectionId, $jobId),
            static fn (string $connectionId, string $jobId): ?array => WhatsAppConnector::cancelCommunityModelUpdate($connectionId, $jobId),
            static fn (int $scheduleId, int $campaignId, int $userId): bool => CampaignRepository::deleteScheduledBroadcastForUser($scheduleId, $campaignId, $userId),
            static fn (int $scheduleId, int $campaignId, int $userId): bool => CampaignRepository::deleteScheduledCommunityTemplateUpdateForUser($scheduleId, $campaignId, $userId),
            static function (string $connectionId, string $jobId): bool {
                require_once APP_ROOT . '/app/Mcp/McpScheduleEditTools.php';
                require_once APP_ROOT . '/app/Mcp/McpScheduleRouteTools.php';
                return McpScheduleEditTools::hasBlockingIntent($connectionId, $jobId)
                    || McpScheduleRouteTools::hasBlockingIntent($connectionId, $jobId);
            },
        );
    }

    /** @param array<string, mixed> $schedule */
    public function cancelForReplacement(array $schedule, bool $isBroadcast, int $campaignId, int $userId): void
    {
        $scheduleId = (int) ($schedule['id'] ?? 0);
        $connectionId = (string) ($schedule['connection_id'] ?? '');
        $connectorJobId = (string) ($schedule['connector_job_id'] ?? '');
        if ($scheduleId < 1 || $connectionId === '' || !preg_match('/^[0-9a-f-]{36}$/i', $connectorJobId)) {
            throw new LogicException(__('campaigns.detail.feedback.nao_foi_possivel_localizar_o_agendamento_original_no_conecto'));
        }
        if ($isBroadcast && $this->hasPendingMcpEdit !== null
            && ($this->hasPendingMcpEdit)($connectionId, $connectorJobId)) {
            throw new LogicException(__('settings.mcp.schedule_edit_pending'));
        }

        $cancelled = $isBroadcast
            ? ($this->cancelBroadcast)($connectionId, $connectorJobId)
            : ($this->cancelModelUpdate)($connectionId, $connectorJobId);
        if (!is_array($cancelled) || ($cancelled['cancelled'] ?? false) !== true) {
            throw new LogicException(__('campaigns.detail.feedback.este_agendamento_ja_comecou_ou_nao_pode_ser_substituido_atua'));
        }

        $removed = $isBroadcast
            ? ($this->deleteBroadcast)($scheduleId, $campaignId, $userId)
            : ($this->deleteModelUpdate)($scheduleId, $campaignId, $userId);
        if (!$removed) {
            throw new LogicException(__('campaigns.detail.feedback.o_agendamento_antigo_foi_cancelado_mas_nao_foi_possivel_atua'));
        }
    }
}
