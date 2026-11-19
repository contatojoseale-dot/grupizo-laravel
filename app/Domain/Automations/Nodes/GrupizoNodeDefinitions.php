<?php

declare(strict_types=1);

namespace App\Domain\Automations\Nodes;

/** Nodes que reutilizam contatos, tags e Comunidades da Grupizo. */
final class GrupizoNodeDefinitions
{
    /** @return array<string,array<string,mixed>> */
    public static function all(): array
    {
        $node = [AutomationNodeDefinition::class, 'make'];
        return [
            'contact.save' => $node('Salvar contato', 'Grupizo', 'save', 'Cria ou atualiza um contato.', true, false, 'Grupizo', 'Contatos'),
            'contact.find' => $node('Buscar contato', 'Grupizo', 'search', 'Busca um contato cadastrado.', true, false, 'Grupizo', 'Contatos'),
            'tag.add' => $node('Adicionar tag', 'Grupizo', 'tag', 'Adiciona uma tag a um contato.', true, false, 'Grupizo', 'Contatos'),
            'tag.remove' => $node('Remover tag', 'Grupizo', 'tag-off', 'Remove uma tag de um contato.', true, false, 'Grupizo', 'Contatos'),
            'community.list_members' => $node('Listar membros', 'Grupizo', 'users', 'Lista membros de um grupo ou Comunidade.', true, false, 'Grupizo', 'Contatos'),
            'contact.exists' => $node('Verificar contato', 'Grupizo', 'contact-check', 'Verifica se um contato existe.', true, false, 'Grupizo', 'Verificações'),
            'community.member' => $node('Verificar membro', 'Grupizo', 'users-check', 'Verifica a participação em um grupo ou Comunidade.', true, false, 'Grupizo', 'Verificações'),
            'community.is_admin' => $node('Verificar administrador', 'Grupizo', 'shield-check', 'Verifica se uma pessoa é administradora.', true, false, 'Grupizo', 'Verificações'),
        ];
    }
}
