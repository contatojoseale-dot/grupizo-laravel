<?php

declare(strict_types=1);

namespace App\Domain\Automations\Nodes;

/** Nodes ligados ao ciclo de entrada e resposta de webhooks. */
final class WebhookNodeDefinitions
{
    /** @return array<string,array<string,mixed>> */
    public static function all(): array
    {
        $node = [AutomationNodeDefinition::class, 'make'];
        return [
            'webhook.respond' => $node('Responder ao Webhook', 'Legado', 'webhook-response', 'Node legado absorvido pelo Webhook.', true, false, '', '', [], true),
        ];
    }
}
