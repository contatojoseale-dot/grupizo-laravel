<?php

declare(strict_types=1);

namespace App\Domain\Campaigns\Panel;

use App\Domain\Campaigns\CampaignWhatsAppAccountRepository;
use App\Domain\WhatsApp\WhatsAppAccountRepository;
use App\Domain\WhatsApp\WhatsAppConnectionSynchronizer;
use App\Domain\WhatsApp\WhatsAppConnector;
use LogicException;

/**
 * Conexão do WhatsApp que executa uma ação da campanha (connectedCampaignConnection e afins do original): se o
 * número consta como conectado mas o conector o perdeu, tenta reconectar por até dois segundos antes de recusar.
 */
final class CampaignPanelConnections
{
    private const RECONNECT_ATTEMPTS = 8;
    private const RECONNECT_WAIT_MICROSECONDS = 250_000;

    public function __construct(
        private readonly WhatsAppConnector $connector,
        private readonly WhatsAppAccountRepository $accounts,
        private readonly WhatsAppConnectionSynchronizer $synchronizer,
        private readonly CampaignWhatsAppAccountRepository $campaignAccounts,
    ) {
    }

    /** @param array<string, mixed> $campaign */
    public function forCampaign(array $campaign, int $userId): string
    {
        return $this->connected((string) ($campaign['whatsapp_connection_id'] ?? ''), $userId);
    }

    /** @param array<string, mixed> $account */
    public function forAccount(array $account, int $userId): string
    {
        return $this->connected((string) ($account['connection_id'] ?? ''), $userId);
    }

    public function synchronizeSenders(int $campaignId, int $userId): void
    {
        $this->synchronizer->synchronize($this->campaignAccounts->allForCampaign($campaignId, $userId));
    }

    private function connected(string $connectionId, int $userId): string
    {
        if ($connectionId === '') {
            throw new LogicException(__('campaigns.detail.feedback.o_whatsapp_desta_campanha_nao_esta_disponivel'));
        }
        $liveStatus = $this->status($this->connector->connectionStatus($connectionId));
        $account = $this->accounts->findOwnedByConnectionId($connectionId, $userId);
        if ($liveStatus !== 'connected' && is_array($account) && (string) ($account['connection_status'] ?? '') === 'connected') {
            $liveStatus = $this->status($this->connector->startConnection($connectionId));
            for ($attempt = 0; $liveStatus !== 'connected' && $attempt < self::RECONNECT_ATTEMPTS; $attempt++) {
                usleep(self::RECONNECT_WAIT_MICROSECONDS);
                $liveStatus = $this->status($this->connector->connectionStatus($connectionId));
            }
        }
        if ($liveStatus !== 'connected') {
            throw new LogicException(__('campaigns.detail.feedback.o_whatsapp_desta_campanha_esta_desconectado_reconecte_o_nume'));
        }

        return $connectionId;
    }

    /** @param array<mixed>|null $connection */
    private function status(?array $connection): string
    {
        return is_array($connection) && is_string($connection['status'] ?? null) ? $connection['status'] : '';
    }
}
