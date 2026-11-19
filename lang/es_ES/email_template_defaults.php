<?php

declare(strict_types=1);

return [
    'greeting' => '¡Hola, {{nome}}!',
    'help' => 'Si necesitas ayuda, escríbenos a {{email_suporte}}.',
    'signature' => 'El equipo de Grupizo',
    'categories' => [
        'account_security' => 'Cuenta y seguridad',
        'team' => 'Equipo',
        'reports' => 'Informes',
    ],
    'templates' => [
        'account.email_confirmation' => [
            'name' => 'Confirmación de correo',
            'description' => 'Verifica la dirección usada en el registro.',
            'subject' => 'Confirma tu correo en Grupizo',
            'message' => 'Confirma tu correo para activar la cuenta de {{empresa}}. El enlace caduca en {{expiration_hours}} horas.',
            'cta' => 'Confirmar mi correo',
        ],
        'account.welcome' => [
            'name' => 'Bienvenida',
            'description' => 'Da la bienvenida tras activar la cuenta.',
            'subject' => '¡Te damos la bienvenida a Grupizo, {{nome}}!',
            'message' => 'Tu cuenta está lista. Ya puedes organizar clientes, conectar WhatsApp y crear tu primera campaña.',
            'cta' => 'Acceder a mi cuenta',
        ],
        'account.password_recovery' => [
            'name' => 'Recuperación de contraseña',
            'description' => 'Envía el enlace seguro de restablecimiento.',
            'subject' => 'Restablece tu contraseña en Grupizo',
            'message' => 'Recibimos una solicitud para restablecer tu contraseña. El enlace caduca en {{expiration_hours}} hora(s). Si no la solicitaste, ignora este mensaje.',
            'cta' => 'Crear una contraseña nueva',
        ],
        'account.password_changed' => [
            'name' => 'Contraseña cambiada',
            'description' => 'Confirma un cambio de contraseña.',
            'subject' => 'Se cambió tu contraseña',
            'message' => 'La contraseña de tu cuenta se cambió el {{changed_at}}. Si no reconoces el cambio, protege tu cuenta de inmediato.',
            'cta' => 'Revisar la seguridad',
        ],
        'account.two_factor_code' => [
            'name' => 'Código de autenticación en dos pasos',
            'description' => 'Entrega un código temporal de acceso.',
            'subject' => '{{code}} es tu código de Grupizo',
            'message' => 'Usa el código {{code}} para continuar. Caduca en {{expiration_minutes}} minutos. No lo compartas.',
        ],
        'account.suspicious_login' => [
            'name' => 'Nuevo acceso o dispositivo',
            'description' => 'Avisa de un acceso que puede requerir revisión.',
            'subject' => 'Nuevo acceso a tu cuenta de Grupizo',
            'message' => 'Detectamos un acceso el {{login_at}} desde {{location}} con {{device}}. Si fuiste tú, no tienes que hacer nada.',
            'cta' => 'Revisar accesos',
        ],
        'account.email_changed' => [
            'name' => 'Se cambió el correo de la cuenta',
            'description' => 'Confirma el cambio de la dirección principal.',
            'subject' => 'Se cambió el correo de tu cuenta',
            'message' => 'Tu correo de acceso cambió de {{old_email}} a {{new_email}} el {{changed_at}}. Si no reconoces el cambio, contáctanos.',
        ],
        'account.access_status' => [
            'name' => 'Cuenta bloqueada o restaurada',
            'description' => 'Notifica un bloqueo o una restauración de acceso.',
            'subject' => 'Actualización importante sobre tu cuenta',
            'message' => 'El acceso a tu cuenta está {{access_status}}. Motivo: {{reason}}. {{next_step}}',
        ],
        'team.invitation' => [
            'name' => 'Invitación al equipo',
            'description' => 'Invita a una persona a unirse al equipo.',
            'subject' => 'Te han invitado al equipo de {{empresa}}',
            'message' => '{{inviter_name}} te invitó a colaborar en {{empresa}}. La invitación caduca en {{expiration_days}} días.',
            'cta' => 'Aceptar invitación',
        ],
        'team.invitation_accepted' => [
            'name' => 'Invitación aceptada',
            'description' => 'Avisa al responsable que alguien se unió.',
            'subject' => '{{member_name}} se unió al equipo de {{empresa}}',
            'message' => '{{member_name}} ({{member_email}}) aceptó la invitación y ya tiene acceso a la empresa.',
            'cta' => 'Gestionar equipo',
        ],
        'team.member_removed' => [
            'name' => 'Miembro eliminado',
            'description' => 'Confirma la retirada de un acceso.',
            'subject' => 'Se retiró tu acceso a {{empresa}}',
            'message' => '{{removed_by}} retiró tu acceso a {{empresa}} el {{changed_at}}. Tu cuenta personal sigue protegida.',
        ],
        'team.permissions_changed' => [
            'name' => 'Permisos modificados',
            'description' => 'Notifica cambios relevantes de acceso.',
            'subject' => 'Tus permisos en {{empresa}} han cambiado',
            'message' => '{{changed_by}} actualizó tus permisos. Nuevo acceso: {{permission_summary}}.',
            'cta' => 'Revisar mis accesos',
        ],
        'report.ready' => [
            'name' => 'Informe solicitado listo',
            'description' => 'Avisa cuando termina la generación.',
            'subject' => 'Tu informe {{report_name}} está listo',
            'message' => 'El informe de la campaña {{campaign_name}} correspondiente a {{report_period}} está listo.',
            'cta' => 'Abrir informe',
        ],
        'report.delivered' => [
            'name' => 'Informe enviado',
            'description' => 'Confirma la entrega del informe solicitado.',
            'subject' => 'Se envió el informe {{report_name}}',
            'message' => 'El informe de la campaña {{campaign_name}} se envió a {{recipient_email}} el {{sent_at}}.',
        ],
        'report.monthly' => [
            'name' => 'Informe mensual',
            'description' => 'Resumen mensual para clientes que lo solicitan.',
            'subject' => 'Resumen mensual de la campaña {{campaign_name}}',
            'message' => 'Tu informe de {{report_month}} está listo: {{member_total}} miembros actuales, {{growth_rate}} de crecimiento y {{evasion_rate}} de bajas.',
            'cta' => 'Ver el informe completo',
        ],
    ],
];
