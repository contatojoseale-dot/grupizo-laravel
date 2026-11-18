<?php

declare(strict_types=1);

return [
    'install_mode' => env('GRUPIZO_INSTALL_MODE', 'standard'),
    'support_email' => env('SUPPORT_EMAIL', ''),
    'personal_data_key' => env('PERSONAL_DATA_KEY', ''),
    'trust_cloudflare_headers' => (bool) env('TRUST_CLOUDFLARE_HEADERS', false),

    'whatsapp' => [
        'connector_url' => env('WHATSAPP_CONNECTOR_URL', 'http://127.0.0.1:3333'),
        'api_token' => env('WHATSAPP_CONNECTOR_API_TOKEN', ''),
        'callback_token' => env('WHATSAPP_CONNECTOR_CALLBACK_TOKEN', ''),
    ],

    'captcha' => [
        'turnstile_enabled' => (bool) env('CLOUDFLARE_TURNSTILE_ENABLED', false),
        'turnstile_site_key' => env('CLOUDFLARE_TURNSTILE_SITE_KEY', ''),
        'turnstile_secret_key' => env('CLOUDFLARE_TURNSTILE_SECRET_KEY', ''),
        'recaptcha_enabled' => (bool) env('GOOGLE_RECAPTCHA_ENABLED', false),
        'recaptcha_site_key' => env('GOOGLE_RECAPTCHA_SITE_KEY', ''),
        'recaptcha_secret_key' => env('GOOGLE_RECAPTCHA_SECRET_KEY', ''),
    ],

    'pdf' => [
        'python_binary' => env('REPORT_PDF_PYTHON', PHP_OS_FAMILY === 'Windows' ? 'python' : 'python3'),
    ],
];
