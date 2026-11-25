<?php

declare(strict_types=1);

/*
 * Ajustes do Laravel Boost (ferramenta de desenvolvimento). O Laravel junta estas chaves com a configuração do pacote.
 *
 * O vigia de logs do navegador injeta um <script> inline sem nonce, que o CSP do painel bloqueia
 * (App\Http\Middleware\SecurityHeaders). Fica desligado por padrão para o console não acusar a violação.
 */
return [
    'browser_logs_watcher' => env('BOOST_BROWSER_LOGS_WATCHER', false),
];
