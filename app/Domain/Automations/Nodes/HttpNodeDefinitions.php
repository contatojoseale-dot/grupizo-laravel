<?php

declare(strict_types=1);

namespace App\Domain\Automations\Nodes;

/** Integrações HTTP genéricas protegidas pelo cliente SSRF da plataforma. */
final class HttpNodeDefinitions
{
    /** @return array<string,array<string,mixed>> */
    public static function all(): array
    {
        $node = [AutomationNodeDefinition::class, 'make'];
        return [
            'http.request' => $node('HTTP Request', 'Nativos', 'globe', 'Executa uma requisição HTTP com proteção SSRF.', true, false, '', 'Integrações', ['api', 'webhook']),
            'webhook.send' => $node('Enviar Webhook', 'Legado', 'webhook', 'Node legado absorvido por HTTP Request.', true, false, '', '', [], true),
        ];
    }
}
