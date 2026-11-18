<?php

declare(strict_types=1);

namespace App\Domain\Automations\Nodes;

/** Transformações puras, sem chamadas externas. */
final class DataNodeDefinitions
{
    /** @return array<string,array<string,mixed>> */
    public static function all(): array
    {
        $node = [AutomationNodeDefinition::class, 'make'];
        return [
            'data.edit_fields' => $node('Edit Fields', 'Nativos', 'edit', 'Cria uma saída somente com os campos definidos.', true, false, '', 'Dados', ['editar campos']),
            'data.merge' => $node('Merge', 'Nativos', 'merge', 'Combina dados recebidos por duas entradas.', true, false, '', 'Dados'),
            'data.math' => $node('Math', 'Nativos', 'calculator', 'Executa operações numéricas.', true, false, '', 'Dados'),
            'data.json_parse' => $node('Parse JSON', 'Nativos', 'braces', 'Converte texto JSON em dados estruturados.', true, false, '', 'Dados'),
            'data.format_phone' => $node('Telefone', 'Formatar', 'phone', 'Normaliza um telefone.', true, false, 'Formatar', 'Operações'),
            'data.format_text' => $node('Texto', 'Formatar', 'text', 'Formata um texto.', true, false, 'Formatar', 'Operações'),
            'data.format_date' => $node('Data e hora', 'Formatar', 'calendar', 'Formata datas e fusos.', true, false, 'Formatar', 'Operações'),
            'data.format_number' => $node('Número', 'Formatar', 'calculator', 'Formata um valor numérico.', true, false, 'Formatar', 'Operações'),

            'data.set_variable' => $node('Set Variable', 'Legado', 'variable', 'Node legado absorvido por Edit Fields.', true, false, '', '', [], true),
            'data.unique_id' => $node('Gerar identificador', 'Legado', 'key', 'Node legado.', true, false, '', '', [], true),
        ];
    }
}
