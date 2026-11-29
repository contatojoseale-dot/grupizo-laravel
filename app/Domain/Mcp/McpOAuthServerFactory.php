<?php

declare(strict_types=1);

namespace App\Domain\Mcp;

use DateInterval;
use PDO;
use League\OAuth2\Server\AuthorizationServer;
use League\OAuth2\Server\ResourceServer;

final class McpOAuthServerFactory
{
    private PDO $pdo;
    private McpOAuthAccessTokens $tokens;
    private McpOAuthAuthCodes $codes;
    private McpCimdClients $clients;
    private McpOAuthScopes $scopes;

    public function __construct(PDO $pdo)
    {
        $this->pdo = $pdo;
        $this->tokens = new McpOAuthAccessTokens($pdo);
        $this->codes = new McpOAuthAuthCodes($pdo);
        $this->clients = app(McpCimdClients::class);
        $this->scopes = new McpOAuthScopes($pdo, new McpAuthorizationRepository($pdo));
    }

    public function authorizationServer(): AuthorizationServer
    {
        $material = app(McpOAuthMaterial::class);
        $settings = $material->settings();
        $privateKey = $settings['encryption'] === null ? $material->readManagedSigningKey(true) : $settings['private'];
        $encryptionKey = $material->encryptionKey($settings['encryption']);
        $server = new AuthorizationServer($this->clients, $this->tokens, $this->scopes, $privateKey, $encryptionKey);
        $server->enableGrantType(
            new McpOAuthAuthCodeGrant($this->pdo, $this->codes, app(McpOAuthNoRefreshTokens::class), new DateInterval('PT5M')),
            new DateInterval('PT1H')
        );
        return $server;
    }

    public function resourceServer(): ResourceServer
    {
        $material = app(McpOAuthMaterial::class);
        $settings = $material->settings();
        $publicKey = $settings['encryption'] === null ? $material->readManagedSigningKey(false) : $settings['public'];

        return new ResourceServer($this->tokens, $publicKey);
    }
}
