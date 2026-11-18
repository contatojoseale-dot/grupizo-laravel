<?php

declare(strict_types=1);

namespace App\Domain\Contacts;

use LogicException;

/**
 * Disparo de uma mensagem para contatos escolhidos na tela de Contatos, por um número do WhatsApp conectado do cliente.
 * A implementação real chega com o conector (etapa 5); até lá vale UnavailableContactBroadcastSender.
 */
interface ContactBroadcastSender
{
    /**
     * Números conectados do cliente que podem enviar o disparo.
     *
     * @return list<array{id: int, label: string}>
     */
    public function connectedAccounts(int $clientId, int $userId): array;

    /**
     * Coloca o disparo na fila do conector. A mesma operação repetida mantém a mesma identidade no conector.
     *
     * @param list<string> $phones telefones normalizados
     * @return array{id: string}|null null quando o conector não confirmou o recebimento
     * @throws LogicException quando o número não pertence ao cliente ou não está conectado
     */
    public function queue(int $clientId, int $userId, int $accountId, array $phones, string $message, string $operationId): ?array;
}
