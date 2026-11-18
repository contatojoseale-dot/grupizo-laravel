<?php

declare(strict_types=1);

namespace App\Domain\Automations\Nodes;

/**
 * Fábrica pequena e imutável para o catálogo de nodes.
 *
 * Definição visual/configurável e executor continuam desacoplados: estes
 * metadados podem ser enviados ao editor sem expor qualquer regra interna.
 */
final class AutomationNodeDefinition
{
    /**
     * @param list<string> $keywords
     * @return array{label:string,category:string,icon:string,description:string,executable:bool,trigger:bool,container:string,section:string,keywords:list<string>,hidden:bool}
     */
    public static function make(
        string $label,
        string $category,
        string $icon,
        string $description,
        bool $executable,
        bool $trigger = false,
        string $container = '',
        string $section = '',
        array $keywords = [],
        bool $hidden = false,
    ): array {
        return compact('label', 'category', 'icon', 'description', 'executable', 'trigger', 'container', 'section', 'keywords', 'hidden');
    }
}
