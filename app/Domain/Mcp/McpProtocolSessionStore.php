<?php

declare(strict_types=1);

namespace App\Domain\Mcp;

use Illuminate\Redis\Connections\Connection as RedisConnection;
use Illuminate\Support\Facades\Redis;
use Mcp\Server\Session\SessionStoreInterface;
use Symfony\Component\Uid\Uuid;

/**
 * Metadados do handshake do protocolo MCP (nunca credenciais OAuth nem resultados de ferramentas), no Redis do Laravel.
 * Antes usava o RedisClient próprio do original.
 */
final class McpProtocolSessionStore implements SessionStoreInterface
{
    public function __construct(private RedisConnection $redis, private string $namespace, private int $ttl = 3600)
    {
    }

    public static function forContext(McpTokenContext $context): self
    {
        // A autenticação e a revogação são conferidas ANTES de criar este armazenamento, a cada requisição.
        $namespace = hash('sha256', json_encode([$context->userId(), $context->authorizationId(), $context->oauthClientId()], JSON_THROW_ON_ERROR));

        return new self(Redis::connection(), $namespace);
    }

    public function exists(Uuid $id): bool
    {
        return (int) $this->redis->command('exists', [$this->key($id)]) === 1;
    }

    public function read(Uuid $id): string|false
    {
        $value = $this->redis->command('get', [$this->key($id)]);

        return is_string($value) ? $value : false;
    }

    public function write(Uuid $id, string $data): bool
    {
        $result = $this->redis->command('set', [$this->key($id), $data, 'EX', $this->ttl]);
        if (is_object($result) && method_exists($result, '__toString')) {
            $result = (string) $result;
        }

        return $result === true || $result === 'OK';
    }

    public function destroy(Uuid $id): bool
    {
        $this->redis->command('del', [$this->key($id)]);

        return true;
    }

    /** @return array<mixed> */
    public function gc(): array
    {
        // O Redis expira as chaves; nenhuma varredura em produção.
        return [];
    }

    private function key(Uuid $id): string
    {
        return 'mcp:protocol:' . $this->namespace . ':' . $id->toRfc4122();
    }
}
