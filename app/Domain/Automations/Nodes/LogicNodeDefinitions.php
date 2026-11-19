<?php

declare(strict_types=1);

namespace App\Domain\Automations\Nodes;

/** Controle de fluxo, espera, velocidade e idempotência. */
final class LogicNodeDefinitions
{
    /** @return array<string,array<string,mixed>> */
    public static function all(): array
    {
        $node = [AutomationNodeDefinition::class, 'make'];
        return [
            'logic.if' => $node('IF', 'Nativos', 'split', 'Direciona itens pelos caminhos SIM ou NÃO.', true, false, '', 'Lógica'),
            'logic.switch' => $node('Switch', 'Nativos', 'route', 'Direciona itens entre múltiplas saídas.', true, false, '', 'Lógica'),
            'logic.filter' => $node('Filter', 'Nativos', 'filter', 'Mantém apenas itens que atendem às condições.', true, false, '', 'Lógica'),
            'logic.loop' => $node('Loop', 'Nativos', 'repeat', 'Percorre uma coleção de itens.', true, false, '', 'Lógica'),
            'logic.wait' => $node('Wait', 'Nativos', 'clock', 'Pausa por um período ou até uma data.', true, false, '', 'Controle'),
            'logic.rate_limit' => $node('Rate Limit', 'Nativos', 'gauge', 'Limita a velocidade de processamento.', true, false, '', 'Controle'),
            'logic.deduplicate' => $node('Deduplicate', 'Nativos', 'fingerprint', 'Impede o processamento repetido.', true, false, '', 'Controle'),
            'logic.noop' => $node('No Operation', 'Nativos', 'noop', 'Mantém os dados sem modificá-los.', true, false, '', 'Controle'),
            'logic.stop' => $node('Stop Workflow', 'Nativos', 'stop', 'Encerra o caminho atual.', true, false, '', 'Controle'),

            'logic.wait_until' => $node('Wait Until', 'Legado', 'calendar-clock', 'Node legado absorvido pelo Wait.', true, false, '', '', [], true),
        ];
    }
}
