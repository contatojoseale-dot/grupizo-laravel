<?php

declare(strict_types=1);

namespace App\Domain\Mcp;

use App\Support\LegacyConfig;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Nyholm\Psr7\Factory\Psr17Factory;
use Nyholm\Psr7Server\ServerRequestCreator;

final class McpHttp
{
    public function requireEnabled(): void
    {
        if (!LegacyConfig::bool('MCP_ENABLED', false)) {
            http_response_code(404);
            exit;
        }
    }

    /** Path of the MCP endpoint (MCP_PATH, default /mcp). Changing it gives AI clients a URL they never cached. */
    public function path(): string
    {
        $path = '/' . trim((string) (LegacyConfig::get('MCP_PATH', '/mcp') ?? '/mcp'), '/');
        return preg_match('#^/mcp(?:/[a-z0-9-]{1,32})?$#D', $path) === 1 ? $path : '/mcp';
    }

    /** OAuth resource identifier and token audience. */
    public function resourceUrl(): string
    {
        return rtrim(LegacyConfig::appUrl(), '/') . $this->path();
    }

    /** RFC 9728 protected resource metadata for the configured endpoint. */
    public function resourceMetadataUrl(): string
    {
        return rtrim(LegacyConfig::appUrl(), '/') . '/.well-known/oauth-protected-resource' . $this->path();
    }

    public function request(): ServerRequestInterface
    {
        $factory = new Psr17Factory();
        $request = (new ServerRequestCreator($factory, $factory, $factory, $factory))->fromGlobals();
        // Apache/PHP may expose Host both via getallheaders() and $_SERVER;
        // Nyholm then joins them, which fails the SDK's strict host allowlist.
        $host = $_SERVER['HTTP_HOST'] ?? null;
        return is_string($host) && $host !== '' ? $request->withHeader('Host', $host) : $request;
    }

    public function send(ResponseInterface $response): never
    {
        http_response_code($response->getStatusCode());
        foreach ($response->getHeaders() as $name => $values) {
            foreach ($values as $value) {
                header($name . ': ' . $value, false);
            }
        }
        header('Cache-Control: no-store');
        echo (string) $response->getBody();
        exit;
    }

    public function withIssuer(ResponseInterface $response): ResponseInterface
    {
        if ($response->getStatusCode() !== 302 || !$response->hasHeader('Location')) {
            return $response;
        }
        $location = $response->getHeaderLine('Location');
        $separator = str_contains($location, '?') ? '&' : '?';
        return $response->withHeader('Location', $location . $separator . 'iss=' . rawurlencode(LegacyConfig::appUrl()));
    }
}
