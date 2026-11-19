<?php

declare(strict_types=1);

return [
    'greeting' => 'Olá, {{nome}}!',
    'help' => 'Se precisar de ajuda, fale com a gente em {{email_suporte}}.',
    'signature' => 'Equipe Grupizo',
    'categories' => [
        'account_security' => 'Conta e segurança',
        'team' => 'Equipe',
        'reports' => 'Relatórios',
    ],
    'templates' => [
        'account.email_confirmation' => [
            'name' => 'Confirmação de e-mail',
            'description' => 'Valida o endereço usado no cadastro.',
            'subject' => 'Confirme seu e-mail na Grupizo',
            'message' => 'Confirme seu e-mail para ativar a conta da {{empresa}}. Este link expira em {{expiration_hours}} horas.',
            'cta' => 'Confirmar meu e-mail',
        ],
        'account.welcome' => [
            'name' => 'Boas-vindas',
            'description' => 'Recebe o cliente depois da ativação da conta.',
            'subject' => 'Boas-vindas à Grupizo, {{nome}}!',
            'message' => 'Sua conta está pronta. Você já pode organizar clientes, conectar o WhatsApp e criar sua primeira campanha.',
            'cta' => 'Acessar minha conta',
        ],
        'account.password_recovery' => [
            'name' => 'Recuperação de senha',
            'description' => 'Envia o link seguro de redefinição.',
            'subject' => 'Redefina sua senha na Grupizo',
            'message' => 'Recebemos uma solicitação para redefinir sua senha. O link expira em {{expiration_hours}} hora. Se não foi você, ignore esta mensagem.',
            'cta' => 'Criar nova senha',
        ],
        'account.password_changed' => [
            'name' => 'Senha alterada',
            'description' => 'Confirma uma troca de senha concluída.',
            'subject' => 'Sua senha foi alterada',
            'message' => 'A senha da sua conta foi alterada em {{changed_at}}. Se você não reconhece essa ação, proteja sua conta imediatamente.',
            'cta' => 'Revisar segurança',
        ],
        'account.two_factor_code' => [
            'name' => 'Código de autenticação / 2FA',
            'description' => 'Entrega um código temporário de acesso.',
            'subject' => '{{code}} é seu código da Grupizo',
            'message' => 'Use o código {{code}} para continuar. Ele expira em {{expiration_minutes}} minutos e nunca deve ser compartilhado.',
        ],
        'account.suspicious_login' => [
            'name' => 'Novo login ou dispositivo',
            'description' => 'Alerta sobre um acesso que merece revisão.',
            'subject' => 'Novo acesso à sua conta Grupizo',
            'message' => 'Detectamos um acesso em {{login_at}}, usando {{device}} de {{location}}. Se foi você, nenhuma ação é necessária.',
            'cta' => 'Revisar acessos',
        ],
        'account.email_changed' => [
            'name' => 'E-mail da conta alterado',
            'description' => 'Confirma a troca do endereço principal.',
            'subject' => 'O e-mail da sua conta foi alterado',
            'message' => 'O e-mail de acesso mudou de {{old_email}} para {{new_email}} em {{changed_at}}. Se você não reconhece essa alteração, fale conosco agora.',
        ],
        'account.access_status' => [
            'name' => 'Conta bloqueada ou restaurada',
            'description' => 'Informa bloqueio ou liberação do acesso.',
            'subject' => 'Atualização importante sobre sua conta',
            'message' => 'O acesso à sua conta está {{access_status}}. Motivo: {{reason}}. {{next_step}}',
        ],
        'team.invitation' => [
            'name' => 'Convite para entrar na empresa',
            'description' => 'Convida uma pessoa para a equipe.',
            'subject' => 'Você foi convidado para a equipe da {{empresa}}',
            'message' => '{{inviter_name}} convidou você para colaborar na {{empresa}}. O convite expira em {{expiration_days}} dias.',
            'cta' => 'Aceitar convite',
        ],
        'team.invitation_accepted' => [
            'name' => 'Convite aceito',
            'description' => 'Avisa o responsável que uma pessoa entrou.',
            'subject' => '{{member_name}} entrou na equipe da {{empresa}}',
            'message' => '{{member_name}} ({{member_email}}) aceitou o convite e agora tem acesso à empresa.',
            'cta' => 'Gerenciar equipe',
        ],
        'team.member_removed' => [
            'name' => 'Usuário removido da empresa',
            'description' => 'Confirma a remoção de um acesso.',
            'subject' => 'Seu acesso à {{empresa}} foi removido',
            'message' => 'Seu acesso à empresa {{empresa}} foi removido por {{removed_by}} em {{changed_at}}. Sua conta pessoal permanece segura.',
        ],
        'team.permissions_changed' => [
            'name' => 'Permissões alteradas',
            'description' => 'Enviado somente em mudanças relevantes de acesso.',
            'subject' => 'Suas permissões na {{empresa}} foram alteradas',
            'message' => 'Suas permissões foram atualizadas por {{changed_by}}. Novo acesso: {{permission_summary}}.',
            'cta' => 'Ver meus acessos',
        ],
        'report.ready' => [
            'name' => 'Relatório solicitado pronto',
            'description' => 'Avisa quando a geração termina.',
            'subject' => 'Seu relatório {{report_name}} está pronto',
            'message' => 'O relatório da campanha {{campaign_name}}, referente a {{report_period}}, terminou de ser gerado.',
            'cta' => 'Abrir relatório',
        ],
        'report.delivered' => [
            'name' => 'Relatório enviado',
            'description' => 'Confirma a entrega ou o anexo solicitado.',
            'subject' => 'Relatório {{report_name}} enviado',
            'message' => 'O relatório da campanha {{campaign_name}} foi enviado para {{recipient_email}} em {{sent_at}}.',
        ],
        'report.monthly' => [
            'name' => 'Relatório mensal',
            'description' => 'Resumo mensal enviado apenas para clientes optantes.',
            'subject' => 'Resumo mensal da campanha {{campaign_name}}',
            'message' => 'Seu relatório de {{report_month}} está pronto: {{member_total}} membros atuais, {{growth_rate}} de crescimento e {{evasion_rate}} de evasão.',
            'cta' => 'Ver relatório completo',
        ],
    ],
];
