<?php

declare(strict_types=1);

/** Armazena sessões temporárias no Redis para permitir múltiplas instâncias web. */
final class RedisSessionHandler implements SessionHandlerInterface, SessionUpdateTimestampHandlerInterface
{
    private ?string $lockedSessionId = null;
    private ?string $lockToken = null;

    public function __construct(
        private readonly RedisClient $redis,
        private readonly string $namespace,
        private readonly int $ttlSeconds,
        private readonly int $lockSeconds = 10,
        private readonly int $lockWaitMilliseconds = 1_500,
    ) {
    }

    public static function registerConfigured(): void
    {
        $redis = RedisClient::connectConfigured();
        if (!$redis instanceof RedisClient) {
            if (Config::bool('SESSION_REDIS_REQUIRED', Config::isProduction())) {
                throw new RuntimeException('O armazenamento compartilhado de sessões está indisponível.');
            }
            return;
        }

        $ttl = max(300, min(2_592_000, (int) (Config::get('SESSION_TTL_SECONDS', '28800') ?? '28800')));
        $namespace = preg_replace('/[^a-zA-Z0-9_-]/', '-', session_name()) ?: 'grupizo-session';
        session_set_save_handler(new self($redis, $namespace, $ttl), true);
        ini_set('session.gc_maxlifetime', (string) $ttl);
    }

    public function open(string $path, string $name): bool
    {
        return true;
    }

    public function close(): bool
    {
        $this->releaseLock();
        return true;
    }

    public function read(string $id): string|false
    {
        if (!$this->acquireLock($id)) {
            return false;
        }

        try {
            $value = $this->redis->command('GET', [$this->sessionKey($id)]);
            return is_string($value) ? $value : '';
        } catch (Throwable) {
            $this->releaseLock();
            return false;
        }
    }

    public function write(string $id, string $data): bool
    {
        try {
            $result = $this->redis->command('SET', [$this->sessionKey($id), $data, 'EX', $this->ttlSeconds]);
            return $result === 'OK';
        } catch (Throwable) {
            return false;
        } finally {
            $this->releaseLock();
        }
    }

    public function destroy(string $id): bool
    {
        try {
            $this->redis->command('DEL', [$this->sessionKey($id)]);
            return true;
        } catch (Throwable) {
            return false;
        } finally {
            $this->releaseLock();
        }
    }

    public function gc(int $max_lifetime): int|false
    {
        return 0;
    }

    public function validateId(string $id): bool
    {
        try {
            return (int) $this->redis->command('EXISTS', [$this->sessionKey($id)]) === 1;
        } catch (Throwable) {
            return false;
        }
    }

    public function updateTimestamp(string $id, string $data): bool
    {
        try {
            return (int) $this->redis->command('EXPIRE', [$this->sessionKey($id), $this->ttlSeconds]) === 1;
        } catch (Throwable) {
            return false;
        } finally {
            $this->releaseLock();
        }
    }

    private function acquireLock(string $id): bool
    {
        if ($this->lockedSessionId === $id && $this->lockToken !== null) {
            return true;
        }
        $this->releaseLock();

        $token = bin2hex(random_bytes(24));
        $deadline = microtime(true) + ($this->lockWaitMilliseconds / 1000);
        do {
            try {
                if ($this->redis->command('SET', [$this->lockKey($id), $token, 'NX', 'EX', $this->lockSeconds]) === 'OK') {
                    $this->lockedSessionId = $id;
                    $this->lockToken = $token;
                    return true;
                }
            } catch (Throwable) {
                return false;
            }
            usleep(50_000);
        } while (microtime(true) < $deadline);

        return false;
    }

    private function releaseLock(): void
    {
        if ($this->lockedSessionId === null || $this->lockToken === null) {
            return;
        }
        $script = "if redis.call('GET', KEYS[1]) == ARGV[1] then return redis.call('DEL', KEYS[1]) else return 0 end";
        try {
            $this->redis->command('EVAL', [$script, 1, $this->lockKey($this->lockedSessionId), $this->lockToken]);
        } catch (Throwable) {
            // O TTL curto libera o lock mesmo se o Redis cair durante o fechamento.
        }
        $this->lockedSessionId = null;
        $this->lockToken = null;
    }

    private function sessionKey(string $id): string
    {
        return RedisClient::key('session:' . $this->namespace . ':data:' . hash('sha256', $id));
    }

    private function lockKey(string $id): string
    {
        return RedisClient::key('session:' . $this->namespace . ':lock:' . hash('sha256', $id));
    }
}
