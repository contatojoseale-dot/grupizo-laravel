<?php

declare(strict_types=1);

namespace App\Domain\Blacklist;

/**
 * Pede ao conector que remova dos grupos uma pessoa recém-adicionada à Lista de Bloqueio, em cada número conectado.
 * A implementação real chega com o conector (etapa 5); até lá vale PendingBlacklistEnforcementQueue.
 */
interface BlacklistEnforcementQueue
{
    /**
     * @param list<string> $connectionIds
     * @return array<string, mixed>|null null quando o conector não confirmou o pedido; a regra continua valendo para
     *                                   novas entradas nos grupos
     */
    public function queue(array $connectionIds, string $participantJid): ?array;
}
