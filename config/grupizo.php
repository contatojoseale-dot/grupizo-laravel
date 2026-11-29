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

    'outbound_mail' => [
        'enabled' => (bool) env('GRUPIZO_OUTBOUND_MAIL_ENABLED', false),
        'from' => env('GRUPIZO_MAIL_FROM'),
        'invite_recipient_limit' => (int) env('GRUPIZO_INVITE_EMAIL_RECIPIENT_LIMIT', 3),
        'invite_organization_limit' => (int) env('GRUPIZO_INVITE_EMAIL_ORGANIZATION_LIMIT', 20),
        'invite_window_seconds' => (int) env('GRUPIZO_INVITE_EMAIL_WINDOW_SECONDS', 3600),
    ],

    'workers' => [
        // Quanto tempo o long poll de /api/worker/claim.php espera por trabalho antes de responder 204.
        'claim_wait_seconds' => (int) env('GRUPIZO_WORKER_CLAIM_WAIT_SECONDS', 20),
    ],

    // Chaves do .env que os domínios portados do original leem por App\Support\LegacyConfig (antes a classe Config).
    'legacy_env' => [
        'GOOGLE_CLIENT_ID' => env('GOOGLE_CLIENT_ID'),
        'GOOGLE_CLIENT_SECRET' => env('GOOGLE_CLIENT_SECRET'),
        'GOOGLE_REDIRECT_URI' => env('GOOGLE_REDIRECT_URI'),
        'MCP_AUTO_EXECUTE_APPROVALS_ENABLED' => env('MCP_AUTO_EXECUTE_APPROVALS_ENABLED'),
        'MCP_ENABLED' => env('MCP_ENABLED'),
        'MCP_OAUTH_ENCRYPTION_KEY' => env('MCP_OAUTH_ENCRYPTION_KEY'),
        'MCP_OAUTH_PRIVATE_KEY_PATH' => env('MCP_OAUTH_PRIVATE_KEY_PATH'),
        'MCP_OAUTH_PUBLIC_KEY_PATH' => env('MCP_OAUTH_PUBLIC_KEY_PATH'),
        'MCP_PATH' => env('MCP_PATH'),
        'MCP_WRITE_APPROVALS_ENABLED' => env('MCP_WRITE_APPROVALS_ENABLED'),
        'MCP_WRITE_AUTOMATIONS_ENABLED' => env('MCP_WRITE_AUTOMATIONS_ENABLED'),
        'MCP_WRITE_BLOCKLIST_ADD_ENABLED' => env('MCP_WRITE_BLOCKLIST_ADD_ENABLED'),
        'MCP_WRITE_BLOCKLIST_EDIT_ENABLED' => env('MCP_WRITE_BLOCKLIST_EDIT_ENABLED'),
        'MCP_WRITE_BLOCKLIST_REMOVE_ENABLED' => env('MCP_WRITE_BLOCKLIST_REMOVE_ENABLED'),
        'MCP_WRITE_BROADCAST_SEND_ENABLED' => env('MCP_WRITE_BROADCAST_SEND_ENABLED'),
        'MCP_WRITE_CAMPAIGNS_ENABLED' => env('MCP_WRITE_CAMPAIGNS_ENABLED'),
        'MCP_WRITE_CAMPAIGN_COVER_ENABLED' => env('MCP_WRITE_CAMPAIGN_COVER_ENABLED'),
        'MCP_WRITE_CAMPAIGN_CREATE_ENABLED' => env('MCP_WRITE_CAMPAIGN_CREATE_ENABLED'),
        'MCP_WRITE_CAMPAIGN_DELETE_ENABLED' => env('MCP_WRITE_CAMPAIGN_DELETE_ENABLED'),
        'MCP_WRITE_CAMPAIGN_LINKS_ENABLED' => env('MCP_WRITE_CAMPAIGN_LINKS_ENABLED'),
        'MCP_WRITE_CAMPAIGN_MODEL_ENABLED' => env('MCP_WRITE_CAMPAIGN_MODEL_ENABLED'),
        'MCP_WRITE_CAMPAIGN_NUMBERS_ENABLED' => env('MCP_WRITE_CAMPAIGN_NUMBERS_ENABLED'),
        'MCP_WRITE_CAMPAIGN_NUMBER_ASSIGN_ENABLED' => env('MCP_WRITE_CAMPAIGN_NUMBER_ASSIGN_ENABLED'),
        'MCP_WRITE_CAMPAIGN_NUMBER_REMOVE_ENABLED' => env('MCP_WRITE_CAMPAIGN_NUMBER_REMOVE_ENABLED'),
        'MCP_WRITE_COMMUNITY_CONFIGURATION_ENABLED' => env('MCP_WRITE_COMMUNITY_CONFIGURATION_ENABLED'),
        'MCP_WRITE_COMMUNITY_CREATE_ENABLED' => env('MCP_WRITE_COMMUNITY_CREATE_ENABLED'),
        'MCP_WRITE_COMMUNITY_IMPORT_ENABLED' => env('MCP_WRITE_COMMUNITY_IMPORT_ENABLED'),
        'MCP_WRITE_COMMUNITY_PERMISSIONS_ENABLED' => env('MCP_WRITE_COMMUNITY_PERMISSIONS_ENABLED'),
        'MCP_WRITE_COMMUNITY_TEXT_SEND_ENABLED' => env('MCP_WRITE_COMMUNITY_TEXT_SEND_ENABLED'),
        'MCP_WRITE_COMMUNITY_UNLINK_ENABLED' => env('MCP_WRITE_COMMUNITY_UNLINK_ENABLED'),
        'MCP_WRITE_CONTACTS_ENABLED' => env('MCP_WRITE_CONTACTS_ENABLED'),
        'MCP_WRITE_CONTACT_CAPTURE_ENABLED' => env('MCP_WRITE_CONTACT_CAPTURE_ENABLED'),
        'MCP_WRITE_CONTACT_CREATE_ENABLED' => env('MCP_WRITE_CONTACT_CREATE_ENABLED'),
        'MCP_WRITE_CONTACT_DELETE_ENABLED' => env('MCP_WRITE_CONTACT_DELETE_ENABLED'),
        'MCP_WRITE_CONTACT_IMPORT_ENABLED' => env('MCP_WRITE_CONTACT_IMPORT_ENABLED'),
        'MCP_WRITE_CONTACT_MESSAGE_ENABLED' => env('MCP_WRITE_CONTACT_MESSAGE_ENABLED'),
        'MCP_WRITE_CONTACT_SYNC_ENABLED' => env('MCP_WRITE_CONTACT_SYNC_ENABLED'),
        'MCP_WRITE_CONTACT_TAGS_ENABLED' => env('MCP_WRITE_CONTACT_TAGS_ENABLED'),
        'MCP_WRITE_DRAFTS_ENABLED' => env('MCP_WRITE_DRAFTS_ENABLED'),
        'MCP_WRITE_DRAFT_DELETE_ENABLED' => env('MCP_WRITE_DRAFT_DELETE_ENABLED'),
        'MCP_WRITE_GROUP_CREATE_ENABLED' => env('MCP_WRITE_GROUP_CREATE_ENABLED'),
        'MCP_WRITE_GROUP_IMPORT_ENABLED' => env('MCP_WRITE_GROUP_IMPORT_ENABLED'),
        'MCP_WRITE_GROUP_MESSAGE_ENABLED' => env('MCP_WRITE_GROUP_MESSAGE_ENABLED'),
        'MCP_WRITE_GROUP_METADATA_ENABLED' => env('MCP_WRITE_GROUP_METADATA_ENABLED'),
        'MCP_WRITE_GROUP_PHOTO_ENABLED' => env('MCP_WRITE_GROUP_PHOTO_ENABLED'),
        'MCP_WRITE_GROUP_SYNC_ENABLED' => env('MCP_WRITE_GROUP_SYNC_ENABLED'),
        'MCP_WRITE_POLLS_PREPARE_ENABLED' => env('MCP_WRITE_POLLS_PREPARE_ENABLED'),
        'MCP_WRITE_POLLS_SEND_ENABLED' => env('MCP_WRITE_POLLS_SEND_ENABLED'),
        'MCP_WRITE_REPORTS_ENABLED' => env('MCP_WRITE_REPORTS_ENABLED'),
        'MCP_WRITE_SCHEDULES_ENABLED' => env('MCP_WRITE_SCHEDULES_ENABLED'),
        'MCP_WRITE_SCHEDULE_CANCEL_ENABLED' => env('MCP_WRITE_SCHEDULE_CANCEL_ENABLED'),
        'MCP_WRITE_SCHEDULE_CREATE_ENABLED' => env('MCP_WRITE_SCHEDULE_CREATE_ENABLED'),
        'MCP_WRITE_SCHEDULE_EDIT_ENABLED' => env('MCP_WRITE_SCHEDULE_EDIT_ENABLED'),
        'MCP_WRITE_SCHEDULE_ROUTING_ENABLED' => env('MCP_WRITE_SCHEDULE_ROUTING_ENABLED'),
        'MCP_WRITE_TAG_BULK_ENABLED' => env('MCP_WRITE_TAG_BULK_ENABLED'),
        'MCP_WRITE_TAG_CREATE_ENABLED' => env('MCP_WRITE_TAG_CREATE_ENABLED'),
        'MCP_WRITE_WELCOME_ACTIVATE_ENABLED' => env('MCP_WRITE_WELCOME_ACTIVATE_ENABLED'),
        'MCP_WRITE_WELCOME_ENABLED' => env('MCP_WRITE_WELCOME_ENABLED'),
        'REDIS_URL' => env('REDIS_URL'),
    ],
];
