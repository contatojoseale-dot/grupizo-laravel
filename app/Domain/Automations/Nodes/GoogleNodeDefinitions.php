<?php

declare(strict_types=1);

namespace App\Domain\Automations\Nodes;

/**
 * Integrações Google ficam isoladas neste arquivo. OAuth, tokens e chamadas
 * REST vivem em Automation/Integrations/Google para facilitar manutenção.
 */
final class GoogleNodeDefinitions
{
    /** @return array<string,array<string,mixed>> */
    public static function all(): array
    {
        $node = [AutomationNodeDefinition::class, 'make'];
        return [
            'google.sheets_add_row' => $node('Adicionar linha', 'Google Sheets', 'sheets', 'Adiciona uma linha em uma planilha.', true, false, 'Google Sheets', 'Ações', ['planilha', 'sheets']),
            'google.calendar_create_event' => $node('Criar evento', 'Google Calendar', 'calendar', 'Cria um evento no calendário conectado.', true, false, 'Google Calendar', 'Ações', ['agenda', 'calendar']),
        ];
    }
}
