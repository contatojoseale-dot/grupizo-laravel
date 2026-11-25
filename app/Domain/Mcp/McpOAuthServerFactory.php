<?php

declare(strict_types=1);

namespace App\Domain\Mcp;

use App\Support\LegacyConfig;
use DateInterval;
use PDO;
use RuntimeException;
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
        $privateKey = LegacyConfig::get('MCP_OAUTH_PRIVATE_KEY_PATH');
        $encryptionKey = self::encryptionKey();
        if (!is_string($privateKey) || $privateKey === '' || !is_readable($privateKey)) {
            throw new RuntimeException('Chave privada OAuth MCP indisponível.');
        }
        $server = new AuthorizationServer($this->clients, $this->tokens, $this->scopes, $privateKey, $encryptionKey);
        $server->enableGrantType(
            new McpOAuthAuthCodeGrant($this->pdo, $this->codes, app(McpOAuthNoRefreshTokens::class), new DateInterval('PT5M')),
            new DateInterval('PT1H')
        );
        return $server;
    }

    public function resourceServer(): ResourceServer
    {
        $publicKey = LegacyConfig::get('MCP_OAUTH_PUBLIC_KEY_PATH');
        if (!is_string($publicKey) || $publicKey === '' || !is_readable($publicKey)) {
            throw new RuntimeException('Chave pública OAuth MCP indisponível.');
        }
        return new ResourceServer($this->tokens, $publicKey);
    }

    private static function encryptionKey(): string
    {
        $value = LegacyConfig::get('MCP_OAUTH_ENCRYPTION_KEY');
        // The installer writes it like APP_KEY ("base64:..."); accept the bare form too.
        if (is_string($value) && str_starts_with($value, 'base64:')) {
            $value = substr($value, 7);
        }
        $key = is_string($value) ? base64_decode($value, true) : false;
        if (!is_string($key) || strlen($key) !== 32) {
            throw new RuntimeException('Chave de criptografia OAuth MCP indisponível.');
        }
        return $key;
    }
}
