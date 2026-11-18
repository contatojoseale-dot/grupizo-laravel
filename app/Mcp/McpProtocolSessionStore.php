<?php

declare(strict_types=1);

use Mcp\Server\Session\SessionStoreInterface;
use Symfony\Component\Uid\Uuid;

/** Legacy MCP handshake metadata only; never stores OAuth credentials or tool results. */
final class McpProtocolSessionStore implements SessionStoreInterface
{
    public function __construct(private RedisClient $redis, private string $namespace, private int $ttl = 3600)
    {
    }

    public static function forContext(McpTokenContext $context): self
    {
        // Authentication/revocation is checked BEFORE this store is constructed, on every request.
        $namespace = hash('sha256', json_encode([$context->userId(), $context->authorizationId(), $context->oauthClientId()], JSON_THROW_ON_ERROR));
        return new self(new RedisClient((string) Config::get('REDIS_URL')), $namespace);
    }

    public function exists(Uuid $id): bool
    {
        return $this->redis->command('EXISTS', [$this->key($id)]) === 1;
    }
    public function read(Uuid $id): string|false
    {
        $value = $this->redis->command('GET', [$this->key($id)]);
        return is_string($value) ? $value : false;
    }
    public function write(Uuid $id, string $data): bool
    {
        return $this->redis->command('SET', [$this->key($id), $data, 'EX', $this->ttl]) === 'OK';
    }
    public function destroy(Uuid $id): bool
    {
        $this->redis->command('DEL', [$this->key($id)]);
        return true;
    }
    public function gc(): array
    {
        return [];
    } // Redis expires keys; no production-wide scans.
    private function key(Uuid $id): string
    {
        return RedisClient::key('mcp:protocol:' . $this->namespace . ':' . $id->toRfc4122());
    }
}
