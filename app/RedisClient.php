<?php

declare(strict_types=1);

/** Cliente RESP mínimo, sem extensão nativa obrigatória. */
final class RedisClient
{
    /** @var resource|null */
    private $socket = null;
    private string $host;
    private int $port;
    private string $scheme;
    private ?string $username;
    private ?string $password;
    private int $database;
    private float $timeout;

    public function __construct(string $url)
    {
        $parts = parse_url($url);
        if (!is_array($parts) || !in_array(strtolower((string) ($parts['scheme'] ?? '')), ['redis', 'rediss'], true)) {
            throw new InvalidArgumentException('REDIS_URL inválida.');
        }
        $this->scheme = strtolower((string) $parts['scheme']) === 'rediss' ? 'tls' : 'tcp';
        $this->host = (string) ($parts['host'] ?? '127.0.0.1');
        $this->port = (int) ($parts['port'] ?? 6379);
        $this->username = isset($parts['user']) && $parts['user'] !== '' ? rawurldecode((string) $parts['user']) : null;
        $this->password = isset($parts['pass']) && $parts['pass'] !== '' ? rawurldecode((string) $parts['pass']) : null;
        $this->database = max(0, (int) trim((string) ($parts['path'] ?? '0'), '/'));
        $this->timeout = max(0.1, min(10.0, ((int) (Config::get('REDIS_CONNECT_TIMEOUT_MS', '800') ?? '800')) / 1000));
    }

    public static function configured(): bool
    {
        return trim((string) (Config::get('REDIS_URL', '') ?? '')) !== '';
    }

    public static function connectConfigured(): ?self
    {
        if (!self::configured()) {
            return null;
        }
        try {
            $client = new self((string) Config::get('REDIS_URL'));
            $client->command('PING');
            return $client;
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * Retorna somente métricas operacionais; nunca inclui URL ou credenciais.
     *
     * @return array{configured:bool,available:bool,latency_ms:float,used_memory_bytes:?int,connected_clients:?int,error:?string}
     */
    public static function health(): array
    {
        if (!self::configured()) {
            return ['configured' => false, 'available' => false, 'latency_ms' => 0.0, 'used_memory_bytes' => null, 'connected_clients' => null, 'error' => null];
        }

        $started = hrtime(true);
        try {
            $client = new self((string) Config::get('REDIS_URL'));
            if ($client->command('PING') !== 'PONG') {
                throw new RuntimeException('O Redis não respondeu ao healthcheck.');
            }
            $latency = (hrtime(true) - $started) / 1_000_000;
            $info = $client->command('INFO', ['memory']);
            $clients = $client->command('INFO', ['clients']);
            return [
                'configured' => true,
                'available' => true,
                'latency_ms' => round($latency, 2),
                'used_memory_bytes' => self::infoInteger($info, 'used_memory'),
                'connected_clients' => self::infoInteger($clients, 'connected_clients'),
                'error' => null,
            ];
        } catch (Throwable $exception) {
            return [
                'configured' => true,
                'available' => false,
                'latency_ms' => round((hrtime(true) - $started) / 1_000_000, 2),
                'used_memory_bytes' => null,
                'connected_clients' => null,
                'error' => get_class($exception),
            ];
        }
    }

    public static function key(string $key): string
    {
        return (string) (Config::get('REDIS_PREFIX', 'grupizo:') ?? 'grupizo:') . ltrim($key, ':');
    }

    /** @param list<string|int|float> $arguments */
    public function command(string $command, array $arguments = []): mixed
    {
        $this->open();
        $parts = [strtoupper($command), ...array_map('strval', $arguments)];
        $request = '*' . count($parts) . "\r\n";
        foreach ($parts as $part) {
            $request .= '$' . strlen($part) . "\r\n" . $part . "\r\n";
        }
        $written = 0;
        while ($written < strlen($request)) {
            $result = fwrite($this->socket, substr($request, $written));
            if ($result === false || $result === 0) {
                throw new RuntimeException('Redis indisponível para escrita.');
            }
            $written += $result;
        }
        return $this->readResponse();
    }

    public function close(): void
    {
        if (is_resource($this->socket)) {
            fclose($this->socket);
        }
        $this->socket = null;
    }

    public function __destruct()
    {
        $this->close();
    }

    private function open(): void
    {
        if (is_resource($this->socket)) {
            return;
        }
        $errno = 0;
        $error = '';
        $socket = @stream_socket_client($this->scheme . '://' . $this->host . ':' . $this->port, $errno, $error, $this->timeout, STREAM_CLIENT_CONNECT);
        if (!is_resource($socket)) {
            throw new RuntimeException('Redis indisponível.');
        }
        stream_set_timeout($socket, max(1, (int) ceil($this->timeout)));
        $this->socket = $socket;
        if ($this->password !== null) {
            $this->command('AUTH', $this->username === null ? [$this->password] : [$this->username, $this->password]);
        }
        if ($this->database > 0) {
            $this->command('SELECT', [$this->database]);
        }
    }

    private function readResponse(): mixed
    {
        $line = fgets($this->socket);
        if (!is_string($line) || $line === '') {
            throw new RuntimeException('Resposta Redis incompleta.');
        }
        $type = $line[0];
        $payload = rtrim(substr($line, 1), "\r\n");
        if ($type === '+') {
            return $payload;
        }
        if ($type === '-') {
            throw new RuntimeException('Redis recusou o comando: ' . $payload);
        }
        if ($type === ':') {
            return (int) $payload;
        }
        if ($type === '$') {
            $length = (int) $payload;
            if ($length < 0) {
                return null;
            }
            $value = '';
            while (strlen($value) < $length + 2) {
                $chunk = fread($this->socket, $length + 2 - strlen($value));
                if (!is_string($chunk) || $chunk === '') {
                    throw new RuntimeException('Resposta Redis incompleta.');
                }
                $value .= $chunk;
            }
            return substr($value, 0, $length);
        }
        if ($type === '*') {
            $length = (int) $payload;
            if ($length < 0) {
                return null;
            }
            $items = [];
            for ($i = 0; $i < $length; $i++) {
                $items[] = $this->readResponse();
            }
            return $items;
        }
        throw new RuntimeException('Resposta Redis desconhecida.');
    }

    private static function infoInteger(mixed $info, string $field): ?int
    {
        if (!is_string($info) || preg_match('/^' . preg_quote($field, '/') . ':(\d+)\r?$/m', $info, $match) !== 1) {
            return null;
        }
        return (int) $match[1];
    }
}
