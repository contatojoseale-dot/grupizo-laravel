<?php

declare(strict_types=1);

return [
    'catalog' => [
        'invalid_locale' => 'Invalid locale. Use pt-BR, en-US or es-ES.',
        'provisioned' => 'Templates added: :count. Locale: :locale.',
    ],
    'errors' => [
        'template_missing' => 'Email template not found.',
        'revision_missing' => 'Email template revision not found.',
        'duplicate_write' => 'This change has already been processed.',
        'mode' => 'Select Text or HTML mode.',
        'subject' => 'The subject must be between 3 and 200 characters.',
        'text' => 'Text content must be between 20 and 12,000 characters.',
        'html' => 'HTML content must be between 20 and 60,000 characters.',
        'unknown_variable' => 'Variable not allowed: {{:variable}}.',
        'missing_variable' => 'The {{:variable}} variable is required for this email.',
        'render' => 'The email template could not be processed.',
    ],
];
