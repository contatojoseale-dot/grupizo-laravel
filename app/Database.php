<?php

declare(strict_types=1);

final class Database
{
    private static ?PDO $connection = null;

    public static function connection(): PDO
    {
        if (self::$connection instanceof PDO) {
            return self::$connection;
        }

        [$dsn, $user, $password] = self::configuration();

        if ($dsn === null || $dsn === '') {
            throw new RuntimeException('Banco de dados não configurado.');
        }

        $options = [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
            PDO::ATTR_STRINGIFY_FETCHES => false,
        ];
        if (Config::bool('DB_PERSISTENT', false)) {
            $options[PDO::ATTR_PERSISTENT] = true;
        }
        self::$connection = new PDO($dsn, $user, $password, $options);

        if (self::driver() === 'sqlite') {
            self::$connection->exec('PRAGMA foreign_keys = ON');
        } elseif (self::driver() === 'pgsql') {
            self::$connection->exec("SET TIME ZONE 'UTC'");
            self::$connection->exec("SET application_name = 'grupizo-web'");
        }

        return self::$connection;
    }

    private static ?PDO $independent = null;

    /**
     * A second connection whose writes commit on their own, even while the main connection is inside a
     * transaction: a hand-off to another process (external workers) must be visible to it right away.
     * SQLite (tests, in memory) has no shared database across connections, so it reuses the main one.
     */
    public static function independentConnection(): PDO
    {
        if (self::driver() === 'sqlite') {
            return self::connection();
        }
        if (self::$independent instanceof PDO) {
            return self::$independent;
        }
        [$dsn, $user, $password] = self::configuration();
        self::$independent = new PDO((string) $dsn, $user, $password, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
            PDO::ATTR_STRINGIFY_FETCHES => false,
        ]);
        if (self::driver() === 'pgsql') {
            self::$independent->exec("SET TIME ZONE 'UTC'");
            self::$independent->exec("SET application_name = 'grupizo-egress'");
        }
        return self::$independent;
    }

    public static function isMySql(): bool
    {
        return self::driver() === 'mysql';
    }

    public static function isPostgreSql(): bool
    {
        return self::driver() === 'pgsql';
    }

    public static function isSqlite(): bool
    {
        return self::driver() === 'sqlite';
    }

    public static function supportsForUpdate(): bool
    {
        return in_array(self::driver(), ['mysql', 'pgsql'], true);
    }

    public static function driver(): string
    {
        return (string) self::connection()->getAttribute(PDO::ATTR_DRIVER_NAME);
    }

    public static function lastInsertId(?PDO $pdo = null): int
    {
        $pdo ??= self::connection();
        if ((string) $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'pgsql') {
            return (int) $pdo->query('SELECT LASTVAL()')->fetchColumn();
        }
        return (int) $pdo->lastInsertId();
    }

    public static function isUniqueViolation(Throwable $exception): bool
    {
        return $exception instanceof PDOException
            && in_array((string) $exception->getCode(), ['23000', '23505'], true);
    }

    /** @return array{string,string,string} */
    private static function configuration(): array
    {
        $databaseUrl = trim((string) (Config::get('DATABASE_URL', '') ?? ''));
        if ($databaseUrl === '') {
            return [
                (string) (Config::get('DB_DSN', '') ?? ''),
                (string) (Config::get('DB_USER', '') ?? ''),
                (string) (Config::get('DB_PASS', '') ?? ''),
            ];
        }

        $parts = parse_url($databaseUrl);
        if (!is_array($parts) || !in_array(strtolower((string) ($parts['scheme'] ?? '')), ['postgres', 'postgresql'], true)) {
            throw new RuntimeException('DATABASE_URL inválida. Utilize uma URL postgresql:// válida.');
        }
        $host = (string) ($parts['host'] ?? 'localhost');
        $port = (int) ($parts['port'] ?? 5432);
        $database = ltrim((string) ($parts['path'] ?? ''), '/');
        if ($database === '') {
            throw new RuntimeException('DATABASE_URL não informa o banco PostgreSQL.');
        }
        parse_str((string) ($parts['query'] ?? ''), $query);
        $sslMode = preg_match('/^[a-z-]+$/', (string) ($query['sslmode'] ?? 'prefer')) === 1 ? (string) ($query['sslmode'] ?? 'prefer') : 'prefer';
        $dsn = sprintf('pgsql:host=%s;port=%d;dbname=%s;sslmode=%s', $host, $port, $database, $sslMode);
        return [
            $dsn,
            rawurldecode((string) ($parts['user'] ?? '')),
            rawurldecode((string) ($parts['pass'] ?? '')),
        ];
    }
}
