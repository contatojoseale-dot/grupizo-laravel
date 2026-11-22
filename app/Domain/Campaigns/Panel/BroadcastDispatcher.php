<?php

declare(strict_types=1);

namespace App\Domain\Campaigns\Panel;

use App\Domain\Campaigns\CampaignRepository;
use App\Domain\Campaigns\CampaignWhatsAppAccountRepository;
use App\Domain\WhatsApp\WhatsAppConnector;
use DateTimeImmutable;
use DateTimeZone;
use LogicException;

/**
 * Entrega de um disparo ou enquete já gravado ao conector, como nas ações de disparo do original: distribui as
 * Comunidades entre os números da campanha, envia (fila ou agendamento) e registra o job. Se o conector não
 * confirmar, o disparo fica com estado desconhecido, para nunca ser reenviado às cegas.
 */
final class BroadcastDispatcher
{
    public function __construct(
        private readonly CampaignRepository $campaigns,
        private readonly CampaignWhatsAppAccountRepository $campaignAccounts,
        private readonly CampaignPanelConnections $connections,
        private readonly WhatsAppConnector $connector,
    ) {
    }

    /**
     * @param list<array<string, mixed>> $targetInstances
     * @param callable(string, list<string>, array<mixed>, string): (array<mixed>|null) $send recebe conexão, Comunidades, rotas e operação
     * @return array<string, mixed> o número que coordena o envio
     */
    public function dispatch(int $broadcastId, CampaignPanelInput $input, array $targetInstances, callable $send, string $uncertainMessage, string $unregisteredMessage): array
    {
        $this->connections->synchronizeSenders($input->campaignId, $input->userId);
        $assignment = $this->campaignAccounts->assignBroadcastTargets($broadcastId, $input->campaignId, $input->userId);
        $sender = $assignment['coordinator'];
        $connectionId = $this->connections->forAccount($sender, $input->userId);
        $communityIds = array_values(array_map(static fn (array $instance): string => (string) $instance['community_jid'], $targetInstances));
        $operationId = 'campaign-broadcast-' . $broadcastId;
        $job = $send($connectionId, $communityIds, $assignment['routes'], $operationId);
        if (!is_array($job)) {
            $job = $this->connector->broadcastOperationStatus($connectionId, $operationId);
        }
        $jobId = is_array($job) ? (string) ($job['jobId'] ?? $job['id'] ?? '') : '';
        if ($jobId === '') {
            $this->campaigns->markBroadcastUnknown($broadcastId, $input->campaignId, $input->userId);
            throw new LogicException($uncertainMessage);
        }
        if (!$this->campaigns->markBroadcastScheduled($broadcastId, $input->campaignId, $input->userId, $jobId)) {
            throw new LogicException($unregisteredMessage);
        }

        return $sender;
    }

    /**
     * Comunidades ativas escolhidas (de 1 a 100); recusa se alguma não estiver mais disponível.
     *
     * @param list<int> $requestedIds
     * @return list<array<string, mixed>>
     */
    public function targets(CampaignPanelInput $input, array $requestedIds, string $countMessage, string $unavailableMessage): array
    {
        if ($requestedIds === [] || count($requestedIds) > 100) {
            throw new LogicException(__($countMessage));
        }
        $targets = array_values($this->campaigns->activeCommunityInstancesForBroadcast($input->campaignId, $input->userId, $requestedIds));
        if (count($targets) !== count($requestedIds)) {
            throw new LogicException(__($unavailableMessage));
        }

        return $targets;
    }

    public static function utc(DateTimeImmutable $scheduledAt): string
    {
        return $scheduledAt->setTimezone(new DateTimeZone('UTC'))->format(DATE_ATOM);
    }

    public static function scheduledLabel(DateTimeImmutable $scheduledAt): string
    {
        return __('campaigns.detail.feedback.scheduled_datetime', ['date' => $scheduledAt->format('d/m/Y'), 'time' => $scheduledAt->format('H:i:s')]);
    }
}
