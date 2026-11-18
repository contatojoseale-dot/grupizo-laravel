<?php

declare(strict_types=1);

namespace App\Domain\Blacklist;

/**
 * Pede ao conector que remova dos grupos uma pessoa recém-adicionada à Lista de Bloqueio, em cada número conectado.
 * Implementação: WhatsAppBlacklistEnforcementQueue. A interface permite trocar o pedido nos testes.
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
