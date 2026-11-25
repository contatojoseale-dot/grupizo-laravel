<?php

declare(strict_types=1);

namespace Tests\Support;

/**
 * Liga o MCP com um par de chaves RSA descartável, como o instalador gera para o servidor OAuth.
 */
trait McpOAuthKeys
{
    private ?string $mcpKeyDirectory = null;

    protected function enableMcpWithKeys(): void
    {
        $this->mcpKeyDirectory = sys_get_temp_dir() . '/grupizo-mcp-keys-' . bin2hex(random_bytes(6));
        mkdir($this->mcpKeyDirectory, 0700);
        $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        self::assertNotFalse($key);
        openssl_pkey_export_to_file($key, $this->mcpKeyDirectory . '/private.key');
        $details = openssl_pkey_get_details($key);
        self::assertIsArray($details);
        file_put_contents($this->mcpKeyDirectory . '/public.key', $details['key']);
        // A biblioteca OAuth recusa chaves legíveis por outros usuários.
        chmod($this->mcpKeyDirectory . '/private.key', 0600);
        chmod($this->mcpKeyDirectory . '/public.key', 0600);
        config([
            'app.url' => 'https://painel.example.test',
            'grupizo.legacy_env.MCP_ENABLED' => true,
            'grupizo.legacy_env.MCP_OAUTH_PRIVATE_KEY_PATH' => $this->mcpKeyDirectory . '/private.key',
            'grupizo.legacy_env.MCP_OAUTH_PUBLIC_KEY_PATH' => $this->mcpKeyDirectory . '/public.key',
            'grupizo.legacy_env.MCP_OAUTH_ENCRYPTION_KEY' => 'base64:' . base64_encode(random_bytes(32)),
        ]);
        $this->beforeApplicationDestroyed(function (): void {
            foreach (['private.key', 'public.key'] as $file) {
                @unlink($this->mcpKeyDirectory . '/' . $file);
            }
            @rmdir((string) $this->mcpKeyDirectory);
        });
    }
}
