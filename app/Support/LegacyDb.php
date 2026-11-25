<?php

declare(strict_types=1);

namespace App\Support;

use Illuminate\Database\DatabaseManager;
use PDO;
use PDOException;
use Throwable;

/**
 * Acesso PDO usado pelos domínios portados do original (antes a classe Database), sobre a conexão do Laravel.
 *
 * O domínio portado faz consultas SQL diretas com transações e travas (FOR UPDATE) finas; por isso continua em PDO.
 * Como no original, as linhas voltam como arrays associativos.
 */
final class LegacyDb
{
    public static function pdo(): PDO
    {
        $pdo = app(DatabaseManager::class)->connection()->getPdo();
        // O Query Builder do Laravel define o modo em cada consulta; isto vale só para as consultas PDO diretas.
        $pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);

        return $pdo;
    }

    /**
     * Abre uma transação pelo Laravel, e não direto no PDO: assim o Laravel conta a transação aberta, e um
     * DB::transaction() de um repositório no estilo Laravel chamado lá dentro vira savepoint, em vez de tentar abrir
     * uma segunda transação no mesmo PDO ("There is already an active transaction").
     */
    public static function begin(): void
    {
        app(DatabaseManager::class)->connection()->beginTransaction();
    }

    public static function commit(): void
    {
        app(DatabaseManager::class)->connection()->commit();
    }

    public static function rollBack(): void
    {
        $connection = app(DatabaseManager::class)->connection();
        if ($connection->transactionLevel() > 0) {
            $connection->rollBack();
        } elseif (self::pdo()->inTransaction()) {
            self::pdo()->rollBack();
        }
    }

    /** Mesmo nome do original, para o código portado continuar legível. */
    public static function connection(): PDO
    {
        return self::pdo();
    }

    public static function driver(): string
    {
        return (string) self::pdo()->getAttribute(PDO::ATTR_DRIVER_NAME);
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
        return self::driver() === 'pgsql';
    }

    public static function lastInsertId(?PDO $pdo = null): int
    {
        $pdo ??= self::pdo();
        if ((string) $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'pgsql') {
            $statement = $pdo->query('SELECT LASTVAL()');

            return $statement === false ? 0 : (int) $statement->fetchColumn();
        }

        return (int) $pdo->lastInsertId();
    }

    public static function isUniqueViolation(Throwable $exception): bool
    {
        return $exception instanceof PDOException
            && in_array((string) $exception->getCode(), ['23000', '23505'], true);
    }
}
