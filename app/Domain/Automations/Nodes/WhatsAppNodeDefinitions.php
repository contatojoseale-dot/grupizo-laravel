<?php

declare(strict_types=1);

namespace App\Domain\Automations\Nodes;

/** Nodes de operação do WhatsApp; não contém código do Baileys. */
final class WhatsAppNodeDefinitions
{
    /** @return array<string,array<string,mixed>> */
    public static function all(): array
    {
        $node = [AutomationNodeDefinition::class, 'make'];
        return [
            'whatsapp.send' => $node('Enviar mensagem', 'WhatsApp', 'message', 'Envia uma mensagem privada.', true, false, 'WhatsApp', 'Ações'),
            'whatsapp.send_group' => $node('Enviar mensagem em grupo', 'WhatsApp', 'message-group', 'Envia uma mensagem para um grupo.', true, false, 'WhatsApp', 'Ações'),
            'whatsapp.send_community' => $node('Enviar mensagem na comunidade', 'WhatsApp', 'community', 'Envia uma mensagem no canal de avisos.', true, false, 'WhatsApp', 'Ações'),
            'whatsapp.connected' => $node('Verificar conexão', 'WhatsApp', 'wifi', 'Verifica o estado de uma conexão.', true, false, 'WhatsApp', 'Verificações'),
        ];
    }
}
