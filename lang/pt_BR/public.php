<?php

declare(strict_types=1);

return [
    'forbidden' => [
        'title' => 'Acesso restrito',
        'description' => 'Esta área pode ser alterada somente pelo proprietário da empresa.',
        'back' => 'Voltar para Minha conta',
    ],
    'join' => [
        'not_found' => 'Link não encontrado',
        'invalid_address' => 'Confira o endereço recebido e tente novamente.',
        'unpublished' => 'Este endereço não pertence a uma campanha publicada.',
        'unavailable' => 'Campanha indisponível',
        'paused' => 'Esta campanha foi pausada ou encerrada. Fale com a empresa que enviou o link.',
        'capacity_unavailable' => 'Vagas temporariamente indisponíveis',
        'capacity_full' => 'As Comunidades desta campanha atingiram a capacidade atual. Tente novamente mais tarde.',
        'invalid_link' => 'Confira o link recebido e tente novamente.',
        'link_unavailable' => 'Link temporariamente indisponível',
        'preparing_group' => 'Este link ainda está preparando um grupo. Tente novamente em alguns instantes.',
        'preparing_invite' => 'Convite sendo preparado',
        'confirming_community' => 'A Comunidade ainda está sendo confirmada no WhatsApp. Tente novamente em alguns instantes.',
        'awaiting_invite' => 'O WhatsApp ainda não disponibilizou o convite desta Comunidade. Tente novamente em alguns instantes.',
        'invite_unavailable' => 'Convite temporariamente indisponível',
        'confirmation_failed' => 'Não foi possível confirmar o convite da Comunidade no WhatsApp. Tente novamente em alguns instantes.',
        'preparing_next_group' => 'Novo grupo sendo preparado',
        'community_missing' => 'Não foi possível localizar a Comunidade desta campanha. Tente novamente em alguns instantes.',
        'previous_group_full' => 'O grupo anterior chegou ao limite. Tente este mesmo link novamente em alguns instantes.',
        'group_created' => 'O grupo foi criado e o convite está sendo preparado. Tente novamente em alguns instantes.',
        'updating_group' => 'Este link está sendo atualizado para o próximo grupo. Tente novamente em alguns instantes.',
        'group_invite_pending' => 'O grupo já foi criado. O convite estará disponível por este mesmo link em alguns instantes.',
        'kicker' => 'Link de campanha',
    ],
    'support' => [
        'invalid_session' => 'Sessão de suporte inválida.',
        'confirm' => 'Confirme que as alterações serão auditadas.',
        'write_enabled' => 'Alterações habilitadas no modo suporte. Todas as ações serão auditadas.',
        'read_only' => 'O modo suporte voltou para somente leitura.',
        'invalid_action' => 'Ação de suporte inválida.',
        'missing' => 'Acesso não encontrado.',
        'expired' => 'Este acesso de suporte expirou ou já foi utilizado.',
        'unavailable_user' => 'O usuário selecionado não está disponível.',
        'confirm_write' => 'Você está habilitando alterações durante uma sessão de suporte. Todas as ações serão registradas na auditoria. Deseja continuar?',
    ],
];
