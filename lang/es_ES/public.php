<?php

declare(strict_types=1);

return [
    'forbidden' => [
        'title' => 'Acceso restringido',
        'description' => 'Solo el propietario de la empresa puede modificar esta área.',
        'back' => 'Volver a Mi cuenta',
    ],
    'join' => [
        'not_found' => 'Enlace no encontrado',
        'invalid_address' => 'Comprueba la dirección recibida y vuelve a intentarlo.',
        'unpublished' => 'Esta dirección no pertenece a una campaña publicada.',
        'unavailable' => 'Campaña no disponible',
        'paused' => 'Esta campaña se ha pausado o finalizado. Contacta con la empresa que te ha enviado el enlace.',
        'capacity_unavailable' => 'Plazas temporalmente no disponibles',
        'capacity_full' => 'Las Comunidades de esta campaña han alcanzado su capacidad actual. Vuelve a intentarlo más tarde.',
        'invalid_link' => 'Comprueba el enlace recibido y vuelve a intentarlo.',
        'link_unavailable' => 'Enlace temporalmente no disponible',
        'preparing_group' => 'Este enlace aún está preparando un grupo. Vuelve a intentarlo dentro de unos instantes.',
        'preparing_invite' => 'Preparando invitación',
        'confirming_community' => 'La Comunidad aún se está confirmando en WhatsApp. Vuelve a intentarlo dentro de unos instantes.',
        'awaiting_invite' => 'WhatsApp aún no ha facilitado la invitación de esta Comunidad. Vuelve a intentarlo dentro de unos instantes.',
        'invite_unavailable' => 'Invitación temporalmente no disponible',
        'confirmation_failed' => 'No se ha podido confirmar la invitación de la Comunidad en WhatsApp. Vuelve a intentarlo dentro de unos instantes.',
        'preparing_next_group' => 'Preparando un nuevo grupo',
        'community_missing' => 'No se ha podido localizar la Comunidad de esta campaña. Vuelve a intentarlo dentro de unos instantes.',
        'previous_group_full' => 'El grupo anterior ha alcanzado su límite. Vuelve a probar este mismo enlace dentro de unos instantes.',
        'group_created' => 'El grupo se ha creado y la invitación se está preparando. Vuelve a intentarlo dentro de unos instantes.',
        'updating_group' => 'Este enlace se está actualizando para el siguiente grupo. Vuelve a intentarlo dentro de unos instantes.',
        'group_invite_pending' => 'El grupo ya se ha creado. La invitación estará disponible en este mismo enlace dentro de unos instantes.',
        'kicker' => 'Enlace de campaña',
    ],
    'support' => [
        'invalid_session' => 'Sesión de soporte no válida.',
        'confirm' => 'Confirma que los cambios se registrarán en la auditoría.',
        'write_enabled' => 'Cambios habilitados en modo soporte. Todas las acciones se registrarán en la auditoría.',
        'read_only' => 'El modo soporte ha vuelto a solo lectura.',
        'invalid_action' => 'Acción de soporte no válida.',
        'missing' => 'Acceso no encontrado.',
        'expired' => 'Este acceso de soporte ha caducado o ya se ha utilizado.',
        'unavailable_user' => 'El usuario seleccionado no está disponible.',
        'confirm_write' => 'Estás habilitando cambios durante una sesión de soporte. Todas las acciones se registrarán en la auditoría. ¿Quieres continuar?',
    ],
];
