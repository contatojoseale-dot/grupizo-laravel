<?php

declare(strict_types=1);

namespace App\Console\Commands;

use Illuminate\Console\Command;

final class RenderApacheHostCommand extends Command
{
    protected $signature = 'grupizo:render-apache-host';

    protected $description = 'Renderiza as diretivas Apache de hostname e túnel WebSocket do conector.';

    public function handle(): int
    {
        $appUrl = (string) config('app.url', 'http://localhost');
        $parsedApp = parse_url($appUrl);
        $host = strtolower(trim((string) ($parsedApp['host'] ?? 'localhost')));

        if ($host === '' || strlen($host) > 253 || preg_match('/^(?:[a-z0-9](?:[a-z0-9.-]*[a-z0-9])?)$/D', $host) !== 1) {
            $this->error('APP_URL possui hostname inválido para o Apache.');

            return self::FAILURE;
        }

        $this->line('Define GRUPIZO_APP_HOST_REGEX "' . str_replace('.', '\\.', $host) . '"');

        $connectorUrl = (string) config('grupizo.whatsapp.connector_url', 'http://127.0.0.1:3333');
        $connector = parse_url($connectorUrl);
        $connectorHost = strtolower((string) ($connector['host'] ?? '127.0.0.1'));
        $connectorPort = (int) ($connector['port'] ?? 3333);

        if (preg_match('/^[a-z0-9](?:[a-z0-9.-]*[a-z0-9])?$/D', $connectorHost) !== 1 || $connectorPort < 1 || $connectorPort > 65535) {
            $connectorHost = '127.0.0.1';
            $connectorPort = 3333;
        }

        $this->line('Define GRUPIZO_CONNECTOR_TUNNEL "ws://' . $connectorHost . ':' . $connectorPort . '/worker/tunnel"');

        return self::SUCCESS;
    }
}
