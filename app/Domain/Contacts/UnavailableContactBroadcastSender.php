<?php

declare(strict_types=1);

namespace App\Domain\Contacts;

use LogicException;

/**
 * Sem conector do WhatsApp ainda (etapa 5): nenhum número aparece como conectado e o disparo responde como o sistema
 * original responde quando o número escolhido não está disponível.
 */
final class UnavailableContactBroadcastSender implements ContactBroadcastSender
{
    public function connectedAccounts(int $clientId, int $userId): array
    {
        return [];
    }

    public function queue(int $clientId, int $userId, int $accountId, array $phones, string $message, string $operationId): ?array
    {
        throw new LogicException(__('contacts.errors.account_unavailable'));
    }
}
