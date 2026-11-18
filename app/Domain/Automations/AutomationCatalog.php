<?php

declare(strict_types=1);

namespace App\Domain\Automations;

use App\Domain\Automations\Nodes\DataNodeDefinitions;
use App\Domain\Automations\Nodes\GoogleNodeDefinitions;
use App\Domain\Automations\Nodes\GrupizoNodeDefinitions;
use App\Domain\Automations\Nodes\HttpNodeDefinitions;
use App\Domain\Automations\Nodes\LogicNodeDefinitions;
use App\Domain\Automations\Nodes\TriggerNodeDefinitions;
use App\Domain\Automations\Nodes\WebhookNodeDefinitions;
use App\Domain\Automations\Nodes\WhatsAppNodeDefinitions;

/**
 * Fachada do catálogo consumida pelo editor e pelo validador.
 *
 * Cada domínio vive em `app/Automation/Nodes`; assim, uma integração nova
 * não transforma este arquivo em um registro monolítico.
 */
final class AutomationCatalog
{
    public const SCHEMA_VERSION = 1;

    /** @return array<string,array<string,mixed>> */
    public function nodes(): array
    {
        return array_merge(
            TriggerNodeDefinitions::all(),
            GrupizoNodeDefinitions::all(),
            WhatsAppNodeDefinitions::all(),
            LogicNodeDefinitions::all(),
            DataNodeDefinitions::all(),
            HttpNodeDefinitions::all(),
            WebhookNodeDefinitions::all(),
            GoogleNodeDefinitions::all(),
        );
    }

    /** @return array<string,array<string,mixed>> */
    public function templates(): array
    {
        return app(AutomationTemplates::class)->all();
    }
}
