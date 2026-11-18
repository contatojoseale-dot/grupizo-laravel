<?php

declare(strict_types=1);

namespace App\Domain\Blacklist;

use App\Domain\WhatsApp\WhatsAppConnector;

/**
 * Pede ao conector do WhatsApp que tire dos grupos uma pessoa recém-bloqueada, em cada número conectado.
 */
final class WhatsAppBlacklistEnforcementQueue implements BlacklistEnforcementQueue
{
    public function __construct(
        private readonly WhatsAppConnector $connector,
    ) {
    }

    public function queue(array $connectionIds, string $participantJid): ?array
    {
        return $this->connector->queueBlacklistEnforcement($connectionIds, $participantJid);
    }
}
