<?php

declare(strict_types=1);

namespace App\Domain\Automations\Nodes;

/** Gatilhos internos, recorrentes e de integração. */
final class TriggerNodeDefinitions
{
    /** @return array<string,array<string,mixed>> */
    public static function all(): array
    {
        $node = [AutomationNodeDefinition::class, 'make'];
        return [
            'trigger.manual' => $node('Manual Trigger', 'Nativos', 'play', 'Inicia uma execução manual.', true, true, '', 'Gatilhos', ['manual', 'teste']),
            'trigger.schedule' => $node('Schedule', 'Nativos', 'calendar', 'Inicia automaticamente em horários definidos.', true, true, '', 'Gatilhos', ['agenda', 'horário', 'cron']),
            'trigger.webhook' => $node('Webhook', 'Nativos', 'webhook', 'Recebe dados de outro sistema.', true, true, '', 'Gatilhos', ['api', 'http', 'entrada']),
            'trigger.whatsapp_message_received' => $node('Mensagem recebida', 'WhatsApp', 'message', 'Inicia quando uma mensagem é recebida.', true, true, 'WhatsApp', 'Gatilhos', ['mensagem', 'recebida']),
            'trigger.community_member_joined' => $node('Membro entrou', 'WhatsApp', 'users', 'Inicia quando um membro entra.', true, true, 'WhatsApp', 'Gatilhos', ['grupo', 'comunidade', 'entrada']),
            'trigger.community_member_left' => $node('Membro saiu', 'WhatsApp', 'user-minus', 'Inicia quando um membro sai.', true, true, 'WhatsApp', 'Gatilhos', ['grupo', 'comunidade', 'saída']),

            // Compatibilidade com automações publicadas antes do catálogo definitivo.
            'trigger.contact_created' => $node('Contato criado', 'Legado', 'contact', 'Gatilho legado.', true, true, '', '', [], true),
            'trigger.whatsapp_disconnected' => $node('Número desconectado', 'Legado', 'wifi-off', 'Gatilho legado.', true, true, '', '', [], true),
        ];
    }
}
