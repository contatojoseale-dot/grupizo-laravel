<?php

declare(strict_types=1);

return [
    'document' => [
        'notice' => 'Esta é uma comunicação automática da Grupizo.',
        'support' => 'Precisa de ajuda? Entre em contato com',
        'support_fallback' => 'Precisa de ajuda? Entre em contato com o suporte da Grupizo.',
        'copyright' => '© :year Grupizo. Todos os direitos reservados.',
        'automatic' => 'Este é um e-mail automático enviado pela Grupizo.',
    ],
    'catalog' => [
        'invalid_locale' => 'Idioma inválido. Use pt-BR, en-US ou es-ES.',
        'provisioned' => 'Modelos adicionados: :count. Idioma: :locale.',
    ],
    'errors' => [
        'template_missing' => 'Modelo de e-mail não encontrado.',
        'revision_missing' => 'Versão do modelo de e-mail não encontrada.',
        'duplicate_write' => 'Esta alteração já foi processada.',
        'mode' => 'Selecione o modo Texto ou HTML.',
        'subject' => 'O assunto deve ter entre 3 e 200 caracteres.',
        'text' => 'O conteúdo em texto deve ter entre 20 e 12.000 caracteres.',
        'html' => 'O conteúdo HTML deve ter entre 20 e 60.000 caracteres.',
        'unknown_variable' => 'Variável não permitida: {{:variable}}.',
        'missing_variable' => 'Falta informar a variável {{:variable}} para este e-mail.',
        'render' => 'Não foi possível processar o template de e-mail.',
    ],
];
