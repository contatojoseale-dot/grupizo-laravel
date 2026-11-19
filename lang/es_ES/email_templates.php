<?php

declare(strict_types=1);

return [
    'document' => [
        'notice' => 'Este es un mensaje automático de Grupizo.',
        'support' => '¿Necesitas ayuda? Escribe a',
        'support_fallback' => '¿Necesitas ayuda? Contacta con el soporte de Grupizo.',
        'copyright' => '© :year Grupizo. Todos los derechos reservados.',
        'automatic' => 'Grupizo envió este correo de forma automática.',
    ],
    'catalog' => [
        'invalid_locale' => 'Idioma no válido. Usa pt-BR, en-US o es-ES.',
        'provisioned' => 'Plantillas añadidas: :count. Idioma: :locale.',
    ],
    'errors' => [
        'template_missing' => 'No se encontró la plantilla de correo.',
        'revision_missing' => 'No se encontró la revisión de la plantilla de correo.',
        'duplicate_write' => 'Este cambio ya se procesó.',
        'mode' => 'Selecciona el modo Texto o HTML.',
        'subject' => 'El asunto debe tener entre 3 y 200 caracteres.',
        'text' => 'El texto debe tener entre 20 y 12.000 caracteres.',
        'html' => 'El HTML debe tener entre 20 y 60.000 caracteres.',
        'unknown_variable' => 'Variable no permitida: {{:variable}}.',
        'missing_variable' => 'Falta la variable {{:variable}} para este correo.',
        'render' => 'No se pudo procesar la plantilla de correo.',
    ],
];
