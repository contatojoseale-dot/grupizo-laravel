<?php

declare(strict_types=1);

use Nyholm\Psr7\Factory\Psr17Factory;
use Nyholm\Psr7Server\ServerRequestCreator;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

final class McpHttp
{
    public static function requireEnabled(): void
    {
        if (!Config::bool('MCP_ENABLED', false)) {
            http_response_code(404);
            exit;
        }
    }

    /** Path of the MCP endpoint (MCP_PATH, default /mcp). Changing it gives AI clients a URL they never cached. */
    public static function path(): string
    {
        $path = '/' . trim((string) (Config::get('MCP_PATH', '/mcp') ?? '/mcp'), '/');
        return preg_match('#^/mcp(?:/[a-z0-9-]{1,32})?$#D', $path) === 1 ? $path : '/mcp';
    }

    /** OAuth resource identifier and token audience. */
    public static function resourceUrl(): string
    {
        return rtrim(Config::appUrl(), '/') . self::path();
    }

    /** RFC 9728 protected resource metadata for the configured endpoint. */
    public static function resourceMetadataUrl(): string
    {
        return rtrim(Config::appUrl(), '/') . '/.well-known/oauth-protected-resource' . self::path();
    }

    public static function request(): ServerRequestInterface
    {
        $factory = new Psr17Factory();
        $request = (new ServerRequestCreator($factory, $factory, $factory, $factory))->fromGlobals();
        // Apache/PHP may expose Host both via getallheaders() and $_SERVER;
        // Nyholm then joins them, which fails the SDK's strict host allowlist.
        $host = $_SERVER['HTTP_HOST'] ?? null;
        return is_string($host) && $host !== '' ? $request->withHeader('Host', $host) : $request;
    }

    public static function send(ResponseInterface $response): never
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

    public static function withIssuer(ResponseInterface $response): ResponseInterface
    {
        if ($response->getStatusCode() !== 302 || !$response->hasHeader('Location')) {
            return $response;
        }
        $location = $response->getHeaderLine('Location');
        $separator = str_contains($location, '?') ? '&' : '?';
        return $response->withHeader('Location', $location . $separator . 'iss=' . rawurlencode(Config::appUrl()));
    }
}
