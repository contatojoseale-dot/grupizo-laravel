<?php

declare(strict_types=1);

return [
    'install_mode' => env('GRUPIZO_INSTALL_MODE', 'standard'),
    'support_email' => env('SUPPORT_EMAIL', ''),
    'personal_data_key' => env('PERSONAL_DATA_KEY', env('DATA_ENCRYPTION_KEY', '')),
    'trust_cloudflare_headers' => (bool) env('TRUST_CLOUDFLARE_HEADERS', false),
    'redis_throttles' => (bool) env(
        'GRUPIZO_REDIS_THROTTLES',
        env('CACHE_STORE') === 'redis' || env('SESSION_DRIVER') === 'redis'
    ),

    'passwords' => [
        'pwned_enabled' => (bool) env('PWNED_PASSWORDS_ENABLED', true),
        'pwned_fail_closed' => (bool) env('PWNED_PASSWORDS_FAIL_CLOSED', true),
        'argon_memory' => (int) env('PASSWORD_ARGON_MEMORY', 65536),
        'argon_time' => (int) env('PASSWORD_ARGON_TIME', 3),
        'bcrypt_cost' => (int) env('BCRYPT_ROUNDS', 12),
    ],

    'installation_owner' => [
        'email' => env('INSTALLATION_OWNER_EMAIL', ''),
        'password' => env('INSTALLATION_OWNER_PASSWORD', ''),
        'name' => env('INSTALLATION_OWNER_NAME', ''),
    ],

    'audit_retention' => [
        'access' => env('ACCESS_LOG_RETENTION', ''),
        'security' => env('SECURITY_LOG_RETENTION', ''),
        'audit' => env('AUDIT_LOG_RETENTION', ''),
        'automation' => env('AUTOMATION_LOG_RETENTION', ''),
        'error' => env('ERROR_LOG_RETENTION', ''),
    ],

    'whatsapp' => [
        'connector_url' => env('WHATSAPP_CONNECTOR_URL', 'http://127.0.0.1:3333'),
        'api_token' => env('WHATSAPP_CONNECTOR_API_TOKEN', ''),
        'callback_token' => env('WHATSAPP_CONNECTOR_CALLBACK_TOKEN', ''),
    ],

    'captcha' => [
        'provider' => env('ANTIAUTOMATION_PROVIDER', 'google'),
        'turnstile_enabled' => filter_var(
            env('TURNSTILE_ENABLED', env('CLOUDFLARE_TURNSTILE_ENABLED', env('APP_ENV') === 'production')),
            FILTER_VALIDATE_BOOL
        ),
        'turnstile_site_key' => env('TURNSTILE_SITE_KEY', env('CLOUDFLARE_TURNSTILE_SITE_KEY', '')),
        'turnstile_secret_key' => env('TURNSTILE_SECRET_KEY', env('CLOUDFLARE_TURNSTILE_SECRET_KEY', '')),
        'turnstile_expected_hostname' => env('TURNSTILE_EXPECTED_HOSTNAME', ''),
        'recaptcha_enabled' => filter_var(
            env('GOOGLE_RECAPTCHA_ENABLED', env('APP_ENV') === 'production'),
            FILTER_VALIDATE_BOOL
        ),
        'recaptcha_site_key' => env('GOOGLE_RECAPTCHA_SITE_KEY', ''),
        'recaptcha_secret_key' => env('GOOGLE_RECAPTCHA_SECRET_KEY', ''),
        'recaptcha_expected_hostname' => env('GOOGLE_RECAPTCHA_EXPECTED_HOSTNAME', ''),
    ],

    'pdf' => [
        'python_binary' => env('REPORT_PDF_PYTHON', PHP_OS_FAMILY === 'Windows' ? 'python' : 'python3'),
    ],

    'media' => [
        'storage_root' => env('GRUPIZO_MEDIA_STORAGE_ROOT', storage_path('app/managed-media')),
        'ffmpeg_binary' => env('FFMPEG_BINARY', 'ffmpeg'),
    ],

    'domains' => [
        'app_domain' => env('APP_DOMAIN', ''),
        'cloudflare_api_token' => env('CLOUDFLARE_API_TOKEN', ''),
        'cloudflare_zone_id' => env('CLOUDFLARE_ZONE_ID', ''),
        'cloudflare_saas_fallback_origin' => env('CLOUDFLARE_SAAS_FALLBACK_ORIGIN', ''),
        'campaign_cname_target' => env('CAMPAIGN_CNAME_TARGET', ''),
        'campaign_default_host' => env('CAMPAIGN_DEFAULT_HOST', ''),
    ],

    'workers' => [
        // Quanto tempo o long poll de /api/worker/claim.php espera por trabalho antes de responder 204.
        'claim_wait_seconds' => (int) env('GRUPIZO_WORKER_CLAIM_WAIT_SECONDS', 20),
    ],
];
