<?php

declare(strict_types=1);

return [
    'title' => 'Lista de Bloqueio',
    'header' => [
        'description_before_emphasis' => 'Bloqueie uma pessoa uma única vez. Ela será removida automaticamente dos grupos e Comunidades de',
        'description_emphasis' => 'todos os seus clientes',
        'add_person' => 'Adicionar pessoa',
    ],
    'protection' => [
        'label' => 'Como a proteção funciona',
        'title' => 'Proteção entre clientes',
        'description' => 'Ao detectar uma entrada, o Grupizo verifica a lista de bloqueio da conta e solicita a remoção em todos os números conectados que você administra.',
        'count' => [
            'one' => ':count pessoa protegida',
            'other' => ':count pessoas protegidas',
        ],
    ],
    'search' => [
        'placeholder' => 'Buscar por nome, telefone ou motivo',
        'action' => 'Buscar',
        'clear' => 'Limpar',
    ],
    'empty' => [
        'list_title' => 'Sua lista de bloqueio está vazia',
        'search_title' => 'Nenhum resultado encontrado',
        'list_description' => 'Adicione um telefone para ativar a proteção global.',
        'search_description' => 'Tente buscar por outro nome ou telefone.',
    ],
    'list' => [
        'person' => 'Pessoa',
        'reason' => 'Motivo',
        'added_at' => 'Adicionado em',
        'action' => 'Ação',
        'unnamed' => 'Sem nome informado',
        'no_reason' => 'Sem motivo informado',
        'remove' => 'Remover',
    ],
    'pagination' => [
        'label' => 'Paginação',
        'previous' => 'Anterior',
        'next' => 'Próxima',
        'page_of' => 'Página :page de :total',
    ],
    'add' => [
        'heading' => 'Adicionar à lista de bloqueio',
        'description' => 'O telefone será bloqueado em todos os clientes e números conectados desta conta.',
        'phone' => 'Telefone',
        'phone_example' => '+55 11 99999-9999',
        'name' => 'Nome',
        'name_hint' => 'Como você identifica esta pessoa',
        'reason' => 'Motivo',
        'reason_example' => 'Ex.: spam recorrente',
        'global_title' => 'Aplicação global',
        'global_description' => 'Não importa qual cliente esteja ativo: a regra pertence à sua conta.',
        'button' => 'Adicionar à lista',
    ],
    'remove' => [
        'kicker' => 'Remover proteção',
        'heading' => 'Retirar da lista de bloqueio?',
        'description_after_name' => 'poderá entrar novamente nos grupos e Comunidades da sua conta.',
        'fallback_person' => 'Esta pessoa',
    ],
    'success' => [
        'added_no_connection' => 'Pessoa adicionada à lista de bloqueio. A proteção será aplicada assim que um WhatsApp for conectado.',
        'added_queued' => 'Pessoa adicionada à lista de bloqueio. A remoção preventiva foi enviada para todos os seus números conectados.',
        'added_rule_active' => 'Pessoa adicionada à lista de bloqueio. A regra já está ativa para as próximas entradas.',
        'removed' => 'Pessoa removida da lista de bloqueio.',
    ],
    'errors' => [
        'phone_invalid' => 'Informe um telefone válido com DDD e código do país.',
        'phone_lookup_invalid' => 'Telefone inválido.',
        'name_too_long' => 'O nome pode ter no máximo 120 caracteres.',
        'reason_too_long' => 'O motivo pode ter no máximo 240 caracteres.',
        'confirm_failed' => 'Não foi possível confirmar a lista de bloqueio.',
        'not_found' => 'Esta entrada não foi encontrada na sua lista de bloqueio.',
        'unknown_action' => 'Ação não reconhecida.',
        'action_failed' => 'Não foi possível concluir esta ação agora. Tente novamente em instantes.',
    ],
];
