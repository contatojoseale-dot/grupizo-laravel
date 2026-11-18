<?php

declare(strict_types=1);

final class RateLimiter
{
    public static function key(string $action, string $identifier): string
    {
        return hash_hmac('sha256', $action . '|' . $identifier . '|' . Security::requestIp(), Config::appKey());
    }

    public static function isAllowed(string $action, string $key): bool
    {
        $redis = RedisClient::connectConfigured();
        if ($redis !== null) {
            try {
                if ((int) $redis->command('EXISTS', [self::redisLockKey($action, $key)]) === 1) {
                    return false;
                }
            } catch (Throwable) {
                // O registro durável abaixo continua protegendo o endpoint.
            }
        }
        $statement = Database::connection()->prepare(
            'SELECT locked_until FROM auth_throttles WHERE action_name = :action AND identifier_hash = :key'
        );
        $statement->execute(['action' => $action, 'key' => $key]);
        $row = $statement->fetch();

        return !$row || $row['locked_until'] === null || strtotime((string) $row['locked_until']) <= time();
    }

    public static function registerFailure(string $action, string $key, int $limit, int $windowSeconds, int $lockSeconds): void
    {
        $redis = RedisClient::connectConfigured();
        if ($redis !== null) {
            try {
                $attemptKey = self::redisAttemptKey($action, $key);
                $attempts = (int) $redis->command('INCR', [$attemptKey]);
                if ($attempts === 1) {
                    $redis->command('EXPIRE', [$attemptKey, max(1, $windowSeconds)]);
                }
                if ($attempts >= $limit) {
                    $redis->command('SET', [self::redisLockKey($action, $key), '1', 'EX', max(1, $lockSeconds)]);
                }
            } catch (Throwable) {
                // Redis acelera e distribui; PostgreSQL permanece o fallback.
            }
        }
        $pdo = Database::connection();
        $now = new DateTimeImmutable('now', new DateTimeZone('UTC'));
        $nowValue = $now->format('Y-m-d H:i:s');

        $pdo->beginTransaction();
        try {
            $query = 'SELECT attempts, first_attempt_at FROM auth_throttles '
                . 'WHERE action_name = :action AND identifier_hash = :key';
            if (Database::supportsForUpdate()) {
                $query .= ' FOR UPDATE';
            }

            $select = $pdo->prepare($query);
            $select->execute(['action' => $action, 'key' => $key]);
            $existing = $select->fetch();

            if ($existing) {
                $firstAttempt = new DateTimeImmutable((string) $existing['first_attempt_at'], new DateTimeZone('UTC'));
                $inWindow = $firstAttempt->getTimestamp() + $windowSeconds >= $now->getTimestamp();
                $attempts = $inWindow ? ((int) $existing['attempts'] + 1) : 1;
                $firstAttemptValue = $inWindow ? $existing['first_attempt_at'] : $nowValue;
                $lockedUntil = $attempts >= $limit
                    ? $now->modify('+' . $lockSeconds . ' seconds')->format('Y-m-d H:i:s')
                    : null;

                $update = $pdo->prepare(
                    'UPDATE auth_throttles SET attempts = :attempts, first_attempt_at = :first_attempt_at, '
                    . 'locked_until = :locked_until, updated_at = :updated_at '
                    . 'WHERE action_name = :action AND identifier_hash = :key'
                );
                $update->execute([
                    'attempts' => $attempts,
                    'first_attempt_at' => $firstAttemptValue,
                    'locked_until' => $lockedUntil,
                    'updated_at' => $nowValue,
                    'action' => $action,
                    'key' => $key,
                ]);
            } else {
                $insert = $pdo->prepare(
                    'INSERT INTO auth_throttles (action_name, identifier_hash, attempts, first_attempt_at, locked_until) '
                    . 'VALUES (:action, :key, 1, :first_attempt_at, NULL)'
                );
                $insert->execute(['action' => $action, 'key' => $key, 'first_attempt_at' => $nowValue]);
            }

            $pdo->commit();
        } catch (Throwable $exception) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $exception;
        }
    }

    /**
     * Escalating lockout (like Amazon Cognito and Microsoft Entra smart lockout): from the $threshold-th failure,
     * every further failure locks again with the next duration of $ladder (the last one repeats). The counter
     * only resets after $quietSeconds without failures, or on clear().
     * @param list<int> $ladder lock durations in seconds
     */
    public static function registerEscalatingFailure(string $action, string $key, int $threshold, array $ladder, int $quietSeconds): void
    {
        $pdo = Database::connection();
        $now = time();
        $nowValue = gmdate('Y-m-d H:i:s', $now);
        $pdo->beginTransaction();
        try {
            $select = $pdo->prepare('SELECT attempts, lock_level, updated_at FROM auth_throttles WHERE action_name = :action AND identifier_hash = :key'
                . (Database::supportsForUpdate() ? ' FOR UPDATE' : ''));
            $select->execute(['action' => $action, 'key' => $key]);
            $row = $select->fetch();
            $quiet = !$row || self::timestamp((string) $row['updated_at']) + $quietSeconds < $now;
            $attempts = $quiet ? 1 : min(30000, (int) $row['attempts'] + 1);
            $level = $quiet ? 0 : (int) $row['lock_level'];
            $lockedUntil = null;
            if ($attempts >= $threshold && $ladder !== []) {
                $lockedUntil = gmdate('Y-m-d H:i:s', $now + $ladder[min($level, count($ladder) - 1)]);
                $level = min(100, $level + 1);
            }
            $values = ['action' => $action, 'key' => $key, 'attempts' => $attempts, 'level' => $level, 'locked' => $lockedUntil, 'now' => $nowValue];
            if ($row) {
                $pdo->prepare('UPDATE auth_throttles SET attempts = :attempts, lock_level = :level, locked_until = :locked, updated_at = :now'
                    . ($quiet ? ', first_attempt_at = :now' : '') . ' WHERE action_name = :action AND identifier_hash = :key')->execute($values);
            } else {
                $pdo->prepare('INSERT INTO auth_throttles (action_name, identifier_hash, attempts, lock_level, first_attempt_at, locked_until, updated_at) '
                    . 'VALUES (:action, :key, :attempts, :level, :now, :locked, :now)')->execute($values);
            }
            $pdo->commit();
        } catch (Throwable $exception) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $exception;
        }
    }

    /** Seconds until the lock ends (0 when not locked). */
    public static function lockRemaining(string $action, string $key): int
    {
        $statement = Database::connection()->prepare('SELECT locked_until FROM auth_throttles WHERE action_name = :action AND identifier_hash = :key');
        $statement->execute(['action' => $action, 'key' => $key]);
        $lockedUntil = $statement->fetchColumn();
        return is_string($lockedUntil) && $lockedUntil !== '' ? max(0, self::timestamp($lockedUntil) - time()) : 0;
    }

    private static function timestamp(string $value): int
    {
        $hasZone = preg_match('/(?:Z|[+-]\d{2}(?::?\d{2})?)$/', trim($value)) === 1;
        return (int) strtotime($value . ($hasZone ? '' : ' UTC'));
    }

    public static function clear(string $action, string $key): void
    {
        $redis = RedisClient::connectConfigured();
        if ($redis !== null) {
            try {
                $redis->command('DEL', [self::redisAttemptKey($action, $key), self::redisLockKey($action, $key)]);
            } catch (Throwable) {
            }
        }
        $statement = Database::connection()->prepare(
            'DELETE FROM auth_throttles WHERE action_name = :action AND identifier_hash = :key'
        );
        $statement->execute(['action' => $action, 'key' => $key]);
    }

    private static function redisAttemptKey(string $action, string $key): string
    {
        return RedisClient::key('rate:' . hash('sha256', $action . '|' . $key));
    }

    private static function redisLockKey(string $action, string $key): string
    {
        return RedisClient::key('rate-lock:' . hash('sha256', $action . '|' . $key));
    }
}
