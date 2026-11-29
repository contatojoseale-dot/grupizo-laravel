<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Domain\Mcp\McpOAuthMaterial;
use App\Support\LegacyConfig;
use Illuminate\Console\Command;
use RuntimeException;

final class ProvisionMcpOAuthCommand extends Command
{
    protected $signature = 'grupizo:provision-mcp-oauth';
    protected $description = 'Prepare private OAuth files for an enabled MCP server';

    public function handle(McpOAuthMaterial $material): int
    {
        if (!LegacyConfig::bool('MCP_ENABLED', false)) {
            return self::SUCCESS;
        }
        try {
            $material->provision();
        } catch (RuntimeException $error) {
            $this->error($error->getMessage());

            return self::FAILURE;
        }

        return self::SUCCESS;
    }
}
