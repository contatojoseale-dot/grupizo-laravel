<?php

declare(strict_types=1);

use Laravel\Boost\Mcp\Tools\BrowserLogs;
use Laravel\Boost\Mcp\Tools\DatabaseConnections;
use Laravel\Boost\Mcp\Tools\DatabaseQuery;
use Laravel\Boost\Mcp\Tools\DatabaseSchema;
use Laravel\Boost\Mcp\Tools\GetAbsoluteUrl;
use Laravel\Boost\Mcp\Tools\LastError;
use Laravel\Boost\Mcp\Tools\ReadLogEntries;
use Laravel\Boost\Mcp\Tools\RecordRule;
use Laravel\Boost\Mcp\Tools\Tinker;

return [
    'enabled' => env('APP_ENV') === 'local' && (bool) env('BOOST_ENABLED', false),
    // O script inline do watcher não tem o nonce exigido pelo CSP.
    'browser_logs_watcher' => false,
    'rules' => ['enabled' => false],
    'mcp' => [
        'tools' => [
            'exclude' => [
                BrowserLogs::class, DatabaseConnections::class, DatabaseQuery::class, DatabaseSchema::class,
                GetAbsoluteUrl::class, LastError::class, ReadLogEntries::class, RecordRule::class, Tinker::class,
            ],
        ],
    ],
];
