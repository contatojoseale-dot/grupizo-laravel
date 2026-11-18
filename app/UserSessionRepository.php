<?php

declare(strict_types=1);

/** Persiste sessões web sem armazenar o identificador sensível do cookie. */
final class UserSessionRepository
{
    private const ACTIVE_WINDOW_DAYS = 30;
    private const TOUCH_INTERVAL_SECONDS = 60;
    private static ?bool $databaseAvailable = null;

    public static function registerCurrent(int $userId): void
    {
        $sessionHash = self::currentHash();
        if ($sessionHash === null) {
            return;
        }
        $data = [
            'user_id' => $userId,
            'session_hash' => $sessionHash,
            'user_agent' => substr((string) ($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 500),
            'ip_hash' => Security::ipHash(),
            'now' => gmdate('Y-m-d H:i:s'),
        ];

        if (self::databaseAvailable()) {
            $sql = Database::isMySql()
                ? 'INSERT INTO user_sessions (user_id, session_hash, user_agent, ip_hash, created_at, last_seen_at, revoked_at) '
                    . 'VALUES (:user_id, :session_hash, :user_agent, :ip_hash, :now, :now, NULL) '
                    . 'ON DUPLICATE KEY UPDATE user_id = VALUES(user_id), user_agent = VALUES(user_agent), '
                    . 'ip_hash = VALUES(ip_hash), last_seen_at = VALUES(last_seen_at), revoked_at = NULL'
                : 'INSERT INTO user_sessions (user_id, session_hash, user_agent, ip_hash, created_at, last_seen_at, revoked_at) '
                    . 'VALUES (:user_id, :session_hash, :user_agent, :ip_hash, :now, :now, NULL) '
                    . 'ON CONFLICT(session_hash) DO UPDATE SET user_id = excluded.user_id, user_agent = excluded.user_agent, '
                    . 'ip_hash = excluded.ip_hash, last_seen_at = excluded.last_seen_at, revoked_at = NULL';
            Database::connection()->prepare($sql)->execute($data);
        } else {
            self::fileTransaction(static function (array $state) use ($data): array {
                foreach ($state['sessions'] as &$session) {
                    if (hash_equals((string) $session['session_hash'], $data['session_hash'])) {
                        $session['user_id'] = $data['user_id'];
                        $session['user_agent'] = $data['user_agent'];
                        $session['ip_hash'] = $data['ip_hash'];
                        $session['last_seen_at'] = $data['now'];
                        $session['revoked_at'] = null;
                        return [$state, null];
                    }
                }
                unset($session);
                $state['sessions'][] = [
                    'id' => $state['next_id']++,
                    'user_id' => $data['user_id'],
                    'session_hash' => $data['session_hash'],
                    'user_agent' => $data['user_agent'],
                    'ip_hash' => $data['ip_hash'],
                    'created_at' => $data['now'],
                    'last_seen_at' => $data['now'],
                    'revoked_at' => null,
                ];
                return [$state, null];
            });
        }
        $_SESSION['_session_touch_at'] = time();
    }

    /** Valida revogação e atualiza a atividade da sessão no máximo uma vez por minuto. */
    public static function validateCurrent(int $userId): bool
    {
        $sessionHash = self::currentHash();
        if ($sessionHash === null) {
            return false;
        }
        $shouldTouch = time() - (int) ($_SESSION['_session_touch_at'] ?? 0) >= self::TOUCH_INTERVAL_SECONDS;
        $now = gmdate('Y-m-d H:i:s');

        if (self::databaseAvailable()) {
            $statement = Database::connection()->prepare('SELECT user_id, revoked_at FROM user_sessions WHERE session_hash = :session_hash LIMIT 1');
            $statement->execute(['session_hash' => $sessionHash]);
            $session = $statement->fetch();
            if (!is_array($session)) {
                self::registerCurrent($userId);
                return true;
            }
            if ((int) $session['user_id'] !== $userId || $session['revoked_at'] !== null) {
                return false;
            }
            if ($shouldTouch) {
                $touch = Database::connection()->prepare('UPDATE user_sessions SET last_seen_at = :now WHERE session_hash = :session_hash AND revoked_at IS NULL');
                $touch->execute(['now' => $now, 'session_hash' => $sessionHash]);
            }
        } else {
            $valid = self::fileTransaction(static function (array $state) use ($userId, $sessionHash, $shouldTouch, $now): array {
                foreach ($state['sessions'] as &$session) {
                    if (!hash_equals((string) $session['session_hash'], $sessionHash)) {
                        continue;
                    }
                    $valid = (int) $session['user_id'] === $userId && $session['revoked_at'] === null;
                    if ($valid && $shouldTouch) {
                        $session['last_seen_at'] = $now;
                    }
                    unset($session);
                    return [$state, $valid];
                }
                unset($session);
                $state['sessions'][] = [
                    'id' => $state['next_id']++,
                    'user_id' => $userId,
                    'session_hash' => $sessionHash,
                    'user_agent' => substr((string) ($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 500),
                    'ip_hash' => Security::ipHash(),
                    'created_at' => $now,
                    'last_seen_at' => $now,
                    'revoked_at' => null,
                ];
                return [$state, true];
            });
            if ($valid !== true) {
                return false;
            }
        }

        if ($shouldTouch) {
            $_SESSION['_session_touch_at'] = time();
        }
        return true;
    }

    /** @return list<array<string,mixed>> */
    public static function activeForUser(int $userId): array
    {
        $cutoff = gmdate('Y-m-d H:i:s', time() - self::ACTIVE_WINDOW_DAYS * 86400);
        if (self::databaseAvailable()) {
            $statement = Database::connection()->prepare(
                'SELECT id, session_hash, user_agent, created_at, last_seen_at FROM user_sessions '
                . 'WHERE user_id = :user_id AND revoked_at IS NULL AND last_seen_at >= :cutoff ORDER BY last_seen_at DESC'
            );
            $statement->execute(['user_id' => $userId, 'cutoff' => $cutoff]);
            $sessions = $statement->fetchAll();
        } else {
            $sessions = self::fileTransaction(static function (array $state) use ($userId, $cutoff): array {
                $active = array_values(array_filter(
                    $state['sessions'],
                    static fn (array $session): bool =>
                    (int) $session['user_id'] === $userId
                    && $session['revoked_at'] === null
                    && (string) $session['last_seen_at'] >= $cutoff
                ));
                usort($active, static fn (array $left, array $right): int => strcmp((string) $right['last_seen_at'], (string) $left['last_seen_at']));
                return [$state, $active];
            });
        }

        $currentHash = self::currentHash();
        foreach ($sessions as &$session) {
            $session['is_current'] = is_string($currentHash) && hash_equals($currentHash, (string) $session['session_hash']);
            unset($session['session_hash'], $session['ip_hash'], $session['revoked_at']);
        }
        unset($session);
        usort($sessions, static fn (array $left, array $right): int => ((int) $right['is_current']) <=> ((int) $left['is_current']));
        return $sessions;
    }

    /** @return array{revoked:bool,current:bool} */
    public static function revokeById(int $userId, int $sessionId): array
    {
        $currentHash = self::currentHash();
        $now = gmdate('Y-m-d H:i:s');
        if (self::databaseAvailable()) {
            $lookup = Database::connection()->prepare('SELECT session_hash, revoked_at FROM user_sessions WHERE id = :id AND user_id = :user_id LIMIT 1');
            $lookup->execute(['id' => $sessionId, 'user_id' => $userId]);
            $session = $lookup->fetch();
            if (!is_array($session) || $session['revoked_at'] !== null) {
                return ['revoked' => false, 'current' => false];
            }
            $statement = Database::connection()->prepare('UPDATE user_sessions SET revoked_at = :now WHERE id = :id AND user_id = :user_id AND revoked_at IS NULL');
            $statement->execute(['now' => $now, 'id' => $sessionId, 'user_id' => $userId]);
            return ['revoked' => $statement->rowCount() === 1, 'current' => is_string($currentHash) && hash_equals($currentHash, (string) $session['session_hash'])];
        }

        return self::fileTransaction(static function (array $state) use ($userId, $sessionId, $currentHash, $now): array {
            foreach ($state['sessions'] as &$session) {
                if ((int) $session['id'] !== $sessionId || (int) $session['user_id'] !== $userId || $session['revoked_at'] !== null) {
                    continue;
                }
                $session['revoked_at'] = $now;
                $isCurrent = is_string($currentHash) && hash_equals($currentHash, (string) $session['session_hash']);
                unset($session);
                return [$state, ['revoked' => true, 'current' => $isCurrent]];
            }
            unset($session);
            return [$state, ['revoked' => false, 'current' => false]];
        });
    }

    public static function revokeOthers(int $userId): int
    {
        $currentHash = self::currentHash();
        if ($currentHash === null) {
            return 0;
        }
        $now = gmdate('Y-m-d H:i:s');
        if (self::databaseAvailable()) {
            $statement = Database::connection()->prepare(
                'UPDATE user_sessions SET revoked_at = :now WHERE user_id = :user_id AND session_hash <> :session_hash AND revoked_at IS NULL'
            );
            $statement->execute(['now' => $now, 'user_id' => $userId, 'session_hash' => $currentHash]);
            return $statement->rowCount();
        }
        return self::fileTransaction(static function (array $state) use ($userId, $currentHash, $now): array {
            $count = 0;
            foreach ($state['sessions'] as &$session) {
                if ((int) $session['user_id'] === $userId && $session['revoked_at'] === null && !hash_equals((string) $session['session_hash'], $currentHash)) {
                    $session['revoked_at'] = $now;
                    $count++;
                }
            }
            unset($session);
            return [$state, $count];
        });
    }

    public static function revokeCurrent(int $userId): void
    {
        $currentHash = self::currentHash();
        if ($currentHash === null) {
            return;
        }
        $now = gmdate('Y-m-d H:i:s');
        if (self::databaseAvailable()) {
            $statement = Database::connection()->prepare(
                'UPDATE user_sessions SET revoked_at = :now WHERE user_id = :user_id AND session_hash = :session_hash AND revoked_at IS NULL'
            );
            $statement->execute(['now' => $now, 'user_id' => $userId, 'session_hash' => $currentHash]);
            return;
        }
        self::fileTransaction(static function (array $state) use ($userId, $currentHash, $now): array {
            foreach ($state['sessions'] as &$session) {
                if ((int) $session['user_id'] === $userId && $session['revoked_at'] === null && hash_equals((string) $session['session_hash'], $currentHash)) {
                    $session['revoked_at'] = $now;
                }
            }
            unset($session);
            return [$state, null];
        });
    }

    private static function databaseAvailable(): bool
    {
        if (self::$databaseAvailable !== null) {
            return self::$databaseAvailable;
        }
        try {
            Database::connection()->query('SELECT 1 FROM user_sessions LIMIT 1');
            self::$databaseAvailable = true;
        } catch (PDOException) {
            self::$databaseAvailable = false;
        }
        return self::$databaseAvailable;
    }

    /** @return mixed */
    private static function fileTransaction(callable $callback): mixed
    {
        $directory = APP_ROOT . DIRECTORY_SEPARATOR . 'storage' . DIRECTORY_SEPARATOR . 'security';
        if (!is_dir($directory) && !mkdir($directory, 0770, true) && !is_dir($directory)) {
            throw new RuntimeException('Não foi possível preparar o armazenamento seguro de sessões.');
        }
        $path = $directory . DIRECTORY_SEPARATOR . 'user-sessions.json';
        $handle = fopen($path, 'c+');
        if (!is_resource($handle)) {
            throw new RuntimeException('Não foi possível abrir o armazenamento seguro de sessões.');
        }
        try {
            if (!flock($handle, LOCK_EX)) {
                throw new RuntimeException('Não foi possível bloquear o armazenamento de sessões.');
            }
            rewind($handle);
            $raw = stream_get_contents($handle);
            $decoded = is_string($raw) && $raw !== '' ? json_decode($raw, true) : null;
            $state = is_array($decoded) ? $decoded : ['next_id' => 1, 'sessions' => []];
            $state['next_id'] = max(1, (int) ($state['next_id'] ?? 1));
            $state['sessions'] = is_array($state['sessions'] ?? null) ? array_values($state['sessions']) : [];
            [$updatedState, $result] = $callback($state);
            $retentionCutoff = gmdate('Y-m-d H:i:s', time() - 90 * 86400);
            $updatedState['sessions'] = array_values(array_filter(
                $updatedState['sessions'],
                static fn (array $session): bool =>
                $session['revoked_at'] === null || (string) $session['revoked_at'] >= $retentionCutoff
            ));
            $encoded = json_encode($updatedState, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
            rewind($handle);
            ftruncate($handle, 0);
            fwrite($handle, $encoded);
            fflush($handle);
            flock($handle, LOCK_UN);
            return $result;
        } finally {
            fclose($handle);
        }
    }

    private static function currentHash(): ?string
    {
        if (session_status() !== PHP_SESSION_ACTIVE || session_id() === '') {
            return null;
        }
        return hash_hmac('sha256', session_id(), Config::appKey());
    }
}
