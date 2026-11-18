<?php

declare(strict_types=1);

namespace App\Domain\Contacts;

use App\Domain\WhatsApp\WhatsAppAccountRepository;
use App\Domain\WhatsApp\WhatsAppConnectionSynchronizer;
use App\Domain\WhatsApp\WhatsAppConnector;
use LogicException;

/**
 * Disparo para contatos pelo conector do WhatsApp, com as mesmas verificações do sistema original
 * (public/contacts.php, ação contact_broadcast).
 */
final class WhatsAppContactBroadcastSender implements ContactBroadcastSender
{
    public function __construct(
        private readonly WhatsAppAccountRepository $accounts,
        private readonly WhatsAppConnectionSynchronizer $synchronizer,
        private readonly WhatsAppConnector $connector,
    ) {
    }

    public function connectedAccounts(int $clientId, int $userId): array
    {
        $connected = [];
        foreach ($this->synchronizer->synchronize($this->accounts->allForClientOwned($clientId, $userId)) as $account) {
            if ((string) ($account['connection_status'] ?? '') !== 'connected') {
                continue;
            }
            $displayName = trim((string) ($account['display_name'] ?? ''));
            $connected[] = [
                'id' => (int) $account['id'],
                'label' => $displayName !== '' ? $displayName : (string) ($account['phone_number'] ?? ''),
            ];
        }

        return $connected;
    }

    public function queue(int $clientId, int $userId, int $accountId, array $phones, string $message, string $operationId): ?array
    {
        $account = $this->accounts->findOwned($accountId, $userId);
        if (
            !is_array($account)
            || (int) ($account['client_id'] ?? 0) !== $clientId
            || (string) ($account['connection_status'] ?? '') !== 'connected'
        ) {
            throw new LogicException(__('contacts.errors.account_unavailable'));
        }

        $delivery = $this->connector->queueContactBroadcast(rtrim((string) $account['connection_id']), $phones, $message, $operationId);

        return is_array($delivery) ? ['id' => (string) ($delivery['id'] ?? '')] : null;
    }
}
