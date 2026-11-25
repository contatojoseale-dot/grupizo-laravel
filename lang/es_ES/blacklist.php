<?php

declare(strict_types=1);

return [
    'title' => 'Lista de bloqueo',
    'header' => [
        'description_before_emphasis' => 'Bloquea a una persona una sola vez. Se eliminará automáticamente de los grupos y Comunidades de',
        'description_emphasis' => 'todos tus clientes',
        'add_person' => 'Añadir persona',
    ],
    'protection' => [
        'label' => 'Cómo funciona la protección',
        'title' => 'Protección entre clientes',
        'description' => 'Al detectar una incorporación, Grupizo comprueba la lista de bloqueo de la cuenta y solicita la eliminación en todos los números conectados que administras.',
        'count' => [
            'one' => ':count persona protegida',
            'other' => ':count personas protegidas',
        ],
    ],
    'search' => [
        'placeholder' => 'Buscar por nombre, teléfono o motivo',
        'action' => 'Buscar',
        'clear' => 'Limpiar',
    ],
    'empty' => [
        'list_title' => 'Tu lista de bloqueo está vacía',
        'search_title' => 'No se han encontrado resultados',
        'list_description' => 'Añade un teléfono para activar la protección global.',
        'search_description' => 'Prueba a buscar otro nombre o teléfono.',
    ],
    'list' => [
        'person' => 'Persona',
        'reason' => 'Motivo',
        'added_at' => 'Añadido el',
        'action' => 'Acción',
        'unnamed' => 'Sin nombre indicado',
        'no_reason' => 'Sin motivo indicado',
        'remove' => 'Eliminar',
    ],
    'pagination' => [
        'label' => 'Paginación',
        'previous' => 'Anterior',
        'next' => 'Siguiente',
        'page_of' => 'Página :page de :total',
    ],
    'add' => [
        'heading' => 'Añadir a la lista de bloqueo',
        'description' => 'El teléfono quedará bloqueado en todos los clientes y números conectados de esta cuenta.',
        'phone' => 'Teléfono',
        'phone_example' => '+55 11 99999-9999',
        'name' => 'Nombre',
        'name_hint' => 'Cómo identificas a esta persona',
        'reason' => 'Motivo',
        'reason_example' => 'Ej.: spam recurrente',
        'global_title' => 'Aplicación global',
        'global_description' => 'No importa qué cliente esté activo: la regla pertenece a tu cuenta.',
        'button' => 'Añadir a la lista',
    ],
    'remove' => [
        'kicker' => 'Eliminar protección',
        'heading' => '¿Retirar de la lista de bloqueo?',
        'description_after_name' => 'podrá volver a entrar en los grupos y Comunidades de tu cuenta.',
        'fallback_person' => 'Esta persona',
    ],
    'success' => [
        'added_no_connection' => 'Persona añadida a la lista de bloqueo. La protección se aplicará en cuanto se conecte un WhatsApp.',
        'added_queued' => 'Persona añadida a la lista de bloqueo. La solicitud de eliminación preventiva se ha enviado a todos tus números conectados.',
        'added_rule_active' => 'Persona añadida a la lista de bloqueo. La regla ya está activa para las próximas incorporaciones.',
        'removed' => 'Persona retirada de la lista de bloqueo.',
    ],
    'errors' => [
        'phone_invalid' => 'Introduce un número de teléfono válido con prefijo y código de país.',
        'phone_lookup_invalid' => 'Número de teléfono no válido.',
        'name_too_long' => 'El nombre puede tener como máximo 120 caracteres.',
        'reason_too_long' => 'El motivo puede tener como máximo 240 caracteres.',
        'confirm_failed' => 'No se pudo confirmar la lista de bloqueo.',
        'not_found' => 'No se ha encontrado esta entrada en tu lista de bloqueo.',
        'unknown_action' => 'Acción no reconocida.',
        'action_failed' => 'No se ha podido completar esta acción en este momento. Vuelve a intentarlo dentro de unos instantes.',
    ],
];
