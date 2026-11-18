<?php

declare(strict_types=1);

const APP_ROOT = __DIR__ . DIRECTORY_SEPARATOR . '..';

// Classes load on demand (Composer classmap in the image, scanned map in a bare checkout).
require_once __DIR__ . '/Autoload.php';
GrupizoAutoload::register(APP_ROOT);
require_once __DIR__ . '/Translation.php';

Config::boot(APP_ROOT);
// CLI starts in Portuguese; HTTP resolves preference after opening the session.
Translation::boot(APP_ROOT . '/resources/locales', Translation::DEFAULT_LOCALE);
if (PHP_SAPI !== 'cli') {
    // Endpoints públicos e assinados (como webhooks) não precisam criar uma
    // sessão PHP. Além de evitar cookies desnecessários, isso reduz contenção
    // de sessão em chamadas concorrentes do motor de automações.
    if (!defined('APP_STATELESS_REQUEST') || APP_STATELESS_REQUEST !== true) {
        Security::startSession();
    }
    LocaleResolver::initializeRequest();
    ThemeResolver::initializeRequest();
    Security::sendHeaders();
}
