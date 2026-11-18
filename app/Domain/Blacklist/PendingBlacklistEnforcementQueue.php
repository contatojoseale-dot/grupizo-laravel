<?php

declare(strict_types=1);

namespace App\Domain\Blacklist;

/**
 * Sem conector do WhatsApp ainda (etapa 5): nenhum pedido é confirmado. A pessoa fica gravada na lista e a tela informa,
 * como o original quando o conector não confirma, que a regra vale para as próximas entradas.
 */
final class PendingBlacklistEnforcementQueue implements BlacklistEnforcementQueue
{
    public function queue(array $connectionIds, string $participantJid): ?array
    {
        return null;
    }
}
