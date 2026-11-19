<?php

declare(strict_types=1);

namespace App\Domain\Automations;

/** Templates iniciais separados do catálogo de nodes. */
final class AutomationTemplates
{
    /** @return array<string,array<string,mixed>> */
    public function all(): array
    {
        return [
            'blank' => [
                'name' => 'Criar do zero', 'description' => 'Comece com um gatilho manual.', 'icon' => 'plus', 'available' => true,
                'workflow' => $this->workflow([$this->node('trigger_1', 'trigger.manual', 'Execução manual', [], 120, 180)], []),
            ],
            'welcome' => [
                'name' => 'Boas-vindas', 'description' => 'Novo membro → salvar → esperar → mensagem.', 'icon' => 'wave', 'available' => true,
                'workflow' => $this->workflow([
                    $this->node('trigger_1', 'trigger.community_member_joined', 'Membro entrou', [], 120, 180),
                    $this->node('node_1', 'contact.save', 'Salvar contato', ['phone' => '{{event.participant_phone}}', 'name' => '{{event.participant_name}}'], 420, 180),
                    $this->node('node_2', 'logic.wait', 'Esperar 2 minutos', ['seconds' => 120], 720, 180),
                    $this->node('node_3', 'whatsapp.send', 'Enviar boas-vindas', ['recipient' => '{{contact.phone}}', 'message' => 'Olá, {{contact.name}}! Seja bem-vindo 👋'], 1020, 180),
                ], $this->linear(['trigger_1', 'node_1', 'node_2', 'node_3'])),
            ],
            'monitor' => [
                'name' => 'Monitorar número', 'description' => 'Número desconectado → registrar alerta.', 'icon' => 'monitor', 'available' => true,
                'workflow' => $this->workflow([
                    $this->node('trigger_1', 'trigger.whatsapp_disconnected', 'Número desconectado', [], 120, 180),
                    $this->node('node_1', 'data.edit_fields', 'Preparar alerta', ['fields' => ['alerta' => 'O número {{event.number_name}} foi desconectado.']], 420, 180),
                    $this->node('node_2', 'logic.stop', 'Aguardar reconexão', ['reason' => 'Alerta interno preparado'], 720, 180),
                ], $this->linear(['trigger_1', 'node_1', 'node_2'])),
            ],
            'blacklist' => [
                'name' => 'Verificação de bloqueio', 'description' => 'Novo membro → evitar duplicidade → salvar contato.', 'icon' => 'shield', 'available' => true,
                'workflow' => $this->workflow([
                    $this->node('trigger_1', 'trigger.community_member_joined', 'Membro entrou', [], 120, 180),
                    $this->node('node_1', 'logic.deduplicate', 'Evitar evento duplicado', ['key' => '{{event.participant_phone}}', 'ttl_seconds' => 86400], 420, 180),
                    $this->node('node_2', 'contact.save', 'Salvar contato', ['phone' => '{{event.participant_phone}}', 'name' => '{{event.participant_name}}'], 720, 180),
                ], $this->linear(['trigger_1', 'node_1', 'node_2'])),
            ],
            'sheets' => [
                'name' => 'Salvar no Google Sheets', 'description' => 'Adicione cada novo membro em uma planilha.', 'icon' => 'sheets', 'available' => true,
                'workflow' => $this->workflow([
                    $this->node('trigger_1', 'trigger.community_member_joined', 'Membro entrou', [], 120, 180),
                    $this->node('node_1', 'google.sheets_add_row', 'Adicionar linha no Sheets', ['connection_id' => '', 'spreadsheet_id' => '', 'range' => 'Página1!A:Z', 'values_json' => '["{{event.participant_name}}", "{{event.participant_phone}}"]'], 420, 180),
                ], $this->linear(['trigger_1', 'node_1'])),
            ],
            'google_calendar' => [
                'name' => 'Criar evento no Google Calendar', 'description' => 'Transforme um evento recebido em compromisso.', 'icon' => 'calendar', 'available' => true,
                'workflow' => $this->workflow([
                    $this->node('trigger_1', 'trigger.webhook', 'Webhook recebido', [], 120, 180),
                    $this->node('node_1', 'google.calendar_create_event', 'Criar evento no Calendar', ['connection_id' => '', 'calendar_id' => 'primary', 'summary' => '{{event.summary}}', 'description' => '{{event.description}}', 'location' => '', 'start' => '{{event.start}}', 'end' => '{{event.end}}', 'timezone' => 'America/Sao_Paulo'], 420, 180),
                ], $this->linear(['trigger_1', 'node_1'])),
            ],
            'calendar' => [
                'name' => 'Rotina programada', 'description' => 'Execute um fluxo em dias e horários definidos.', 'icon' => 'calendar', 'available' => true,
                'workflow' => $this->workflow([
                    $this->node('trigger_1', 'trigger.schedule', 'Horário programado', ['cron' => '0 9 * * *', 'timezone' => 'America/Sao_Paulo'], 120, 180),
                    $this->node('node_1', 'logic.stop', 'Rotina concluída', ['reason' => 'Adicione as ações desta rotina'], 420, 180),
                ], $this->linear(['trigger_1', 'node_1'])),
            ],
            'webhook' => [
                'name' => 'Receber webhook', 'description' => 'Inicie o fluxo a partir de outro sistema.', 'icon' => 'webhook', 'available' => true,
                'workflow' => $this->workflow([
                    $this->node('trigger_1', 'trigger.webhook', 'Webhook recebido', [], 120, 180),
                    $this->node('node_1', 'logic.stop', 'Evento recebido', ['reason' => 'Adicione as ações do webhook'], 420, 180),
                ], $this->linear(['trigger_1', 'node_1'])),
            ],
        ];
    }

    /**
     * @param list<array<string,mixed>> $nodes
     * @param array<mixed> $edges
     * @return array<mixed>
     */
    private function workflow(array $nodes, array $edges): array
    {
        return ['schemaVersion' => AutomationCatalog::SCHEMA_VERSION, 'nodes' => $nodes, 'edges' => $edges];
    }

    /**
     * @param array<string,mixed> $config
     * @return array<mixed>
     */
    private function node(string $id, string $type, string $name, array $config, int $x, int $y): array
    {
        return ['id' => $id, 'type' => $type, 'name' => $name, 'config' => $config, 'position' => compact('x', 'y')];
    }

    /**
     * @param list<string> $ids
     * @return array<mixed>
     */
    private function linear(array $ids): array
    {
        $edges = [];
        for ($index = 0; $index < count($ids) - 1; $index++) {
            $edges[] = ['source' => $ids[$index], 'target' => $ids[$index + 1], 'branch' => 'default'];
        }
        return $edges;
    }
}
