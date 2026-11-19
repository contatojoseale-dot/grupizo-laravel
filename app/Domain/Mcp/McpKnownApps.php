<?php

declare(strict_types=1);

namespace App\Domain\Mcp;

/** Identidades visuais verificadas por identificador CIMD e retorno OAuth exatos. */
final class McpKnownApps
{
    private const APPS = [
        'https://claude.ai/oauth/mcp-oauth-client-metadata' => [
            'redirect_uri' => 'https://claude.ai/api/mcp/auth_callback',
            'name' => 'Claude',
            'developer' => 'Anthropic',
            'logo' => '/assets/brand/mcp-claude-ai.svg',
            'home' => 'https://claude.ai/',
        ],
    ];

    /** @return array{name:string,developer:string,logo:string}|null */
    public function verified(string $clientId, ?string $redirectUri): ?array
    {
        $app = self::APPS[$clientId] ?? null;
        if ($app === null || $redirectUri !== $app['redirect_uri']) {
            return null;
        }
        return [
            'name' => $app['name'],
            'developer' => $app['developer'],
            'logo' => $app['logo'],
        ];
    }

    /** Home page of a verified app, for the "back to the app" button. */
    public function home(string $clientId): ?string
    {
        $home = self::APPS[$clientId]['home'] ?? null;
        return is_string($home) ? $home : null;
    }

    /**
     * Where "back to the app" goes: verified app home, then the client_uri the app declared (same domain,
     * checked at authorization), then the origin of its client id.
     */
    public function returnUrl(string $clientId, ?string $clientUri): ?string
    {
        $known = $this->home($clientId);
        if ($known !== null) {
            return $known;
        }
        if ($clientUri !== null && app(McpCimdClients::class)->clientUri($clientId, $clientUri) !== null) {
            return $clientUri;
        }
        $parts = parse_url($clientId);
        return is_array($parts) && ($parts['scheme'] ?? '') === 'https' && is_string($parts['host'] ?? null)
            ? 'https://' . $parts['host'] . '/' : null;
    }

    /**
     * Identidade para autorizações já emitidas; nunca usa o nome declarado pelo cliente.
     * @return null|array<mixed>
     */
    public function forAuthorizedClient(string $clientId): ?array
    {
        $app = self::APPS[$clientId] ?? null;
        if ($app === null) {
            return null;
        }
        return [
            'name' => $app['name'],
            'developer' => $app['developer'],
            'logo' => $app['logo'],
        ];
    }
}
