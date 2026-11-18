<?php

declare(strict_types=1);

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
    public static function nodes(): array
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
    public static function templates(): array
    {
        return AutomationTemplates::all();
    }
}
