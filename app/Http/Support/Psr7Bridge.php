<?php

declare(strict_types=1);

namespace App\Http\Support;

use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Nyholm\Psr7\Factory\Psr17Factory;
use Nyholm\Psr7Server\ServerRequestCreator;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Converte o pedido do Laravel em PSR-7 (o formato do SDK do MCP e do servidor OAuth) e a resposta de volta. Faz o
 * papel de McpHttp::request() e McpHttp::send() do original, que liam variáveis globais e encerravam o processo.
 */
final class Psr7Bridge
{
    public function request(Request $request): ServerRequestInterface
    {
        $factory = new Psr17Factory();
        $headers = [];
        foreach ($request->headers->all() as $name => $values) {
            $headers[(string) $name] = $values;
        }
        // Nyholm derives Host from the URI. Replace it with Laravel's effective host after conversion.
        unset($headers['host']);

        return (new ServerRequestCreator($factory, $factory, $factory, $factory))->fromArrays(
            $request->server->all(),
            $headers,
            $request->cookies->all(),
            $request->query->all(),
            $request->request->all(),
            [],
            $request->getContent(),
        )->withHeader('Host', $request->getHttpHost());
    }

    public function response(ResponseInterface $response): Response
    {
        $converted = new Response((string) $response->getBody(), $response->getStatusCode());
        foreach ($response->getHeaders() as $name => $values) {
            $converted->headers->set((string) $name, $values);
        }
        $converted->headers->set('Cache-Control', 'no-store');

        return $converted;
    }
}
