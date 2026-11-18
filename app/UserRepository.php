<?php

declare(strict_types=1);

final class UserRepository
{
    public static function updateLocale(int $userId, string $locale): void
    {
        if (!LocaleResolver::enabled($locale)) {
            throw new InvalidArgumentException('Disabled locale.');
        }
        $statement = Database::connection()->prepare('UPDATE users SET locale = :locale WHERE id = :user_id');
        $statement->execute(['locale' => $locale, 'user_id' => $userId]);
    }

    /** @return array<string, mixed>|false */
    public static function findByEmail(string $email): array|false
    {
        $statement = Database::connection()->prepare('SELECT * FROM users WHERE email = :email LIMIT 1');
        $statement->execute(['email' => $email]);
        return $statement->fetch();
    }

    /** @return array<string, mixed>|false */
    public static function findById(int $id): array|false
    {
        $statement = Database::connection()->prepare('SELECT * FROM users WHERE id = :id LIMIT 1');
        $statement->execute(['id' => $id]);
        return $statement->fetch();
    }

    /**
     * @param array{person_type: string, first_name: ?string, last_name: ?string, company_name: ?string, document: string, acquisition_source: ?string, acquisition_other: ?string} $profile
     */
    public static function create(string $email, string $password, array $profile): int
    {
        $withLocale = Database::isPostgreSql();
        $statement = Database::connection()->prepare(
            'INSERT INTO users (email, password_hash, profile_type, first_name, last_name, company_name, '
            . 'document_hash, document_encrypted, acquisition_source, acquisition_other' . ($withLocale ? ', locale' : '') . ') '
            . 'VALUES (:email, :password_hash, :profile_type, :first_name, :last_name, :company_name, '
            . ':document_hash, :document_encrypted, :acquisition_source, :acquisition_other' . ($withLocale ? ', :locale' : '') . ')'
        );
        $statement->execute([
            'email' => $email,
            'password_hash' => Security::passwordHash($password),
            'profile_type' => $profile['person_type'],
            'first_name' => $profile['first_name'],
            'last_name' => $profile['last_name'],
            'company_name' => $profile['company_name'],
            'document_hash' => PersonalData::documentHash($profile['person_type'], $profile['document']),
            'document_encrypted' => PersonalData::encrypt($profile['document']),
            'acquisition_source' => $profile['acquisition_source'],
            'acquisition_other' => $profile['acquisition_other'],
        ] + ($withLocale ? ['locale' => LocaleResolver::resolve(null, Translation::locale())] : []));
        return (int) Database::lastInsertId();
    }

    /** @return array{selector: string, token: string} */
    public static function createEmailVerification(int $userId): array
    {
        $pdo = Database::connection();
        $selector = bin2hex(random_bytes(9));
        $token = bin2hex(random_bytes(32));
        $expiresAt = gmdate('Y-m-d H:i:s', time() + 86400);

        $pdo->beginTransaction();
        try {
            $remove = $pdo->prepare('DELETE FROM email_verifications WHERE user_id = :user_id');
            $remove->execute(['user_id' => $userId]);
            $insert = $pdo->prepare(
                'INSERT INTO email_verifications (user_id, selector, token_hash, expires_at) '
                . 'VALUES (:user_id, :selector, :token_hash, :expires_at)'
            );
            $insert->execute([
                'user_id' => $userId,
                'selector' => $selector,
                'token_hash' => hash('sha256', $token),
                'expires_at' => $expiresAt,
            ]);
            $pdo->commit();
        } catch (Throwable $exception) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $exception;
        }

        return compact('selector', 'token');
    }

    public static function confirmEmail(string $selector, string $token): bool
    {
        $pdo = Database::connection();
        $pdo->beginTransaction();
        try {
            $query = 'SELECT * FROM email_verifications WHERE selector = :selector LIMIT 1';
            if (Database::supportsForUpdate()) {
                $query .= ' FOR UPDATE';
            }
            $select = $pdo->prepare($query);
            $select->execute(['selector' => $selector]);
            $verification = $select->fetch();

            $valid = $verification
                && $verification['used_at'] === null
                && strtotime((string) $verification['expires_at']) > time()
                && hash_equals((string) $verification['token_hash'], hash('sha256', $token));

            if (!$valid) {
                $pdo->rollBack();
                return false;
            }

            $now = gmdate('Y-m-d H:i:s');
            $verified = $pdo->prepare('UPDATE users SET email_verified_at = :now WHERE id = :id');
            $verified->execute(['id' => $verification['user_id'], 'now' => $now]);
            $used = $pdo->prepare('UPDATE email_verifications SET used_at = :now WHERE id = :id');
            $used->execute(['id' => $verification['id'], 'now' => $now]);
            $pdo->commit();
            return true;
        } catch (Throwable $exception) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $exception;
        }
    }

    /** @return array{selector: string, token: string} */
    public static function createPasswordReset(int $userId): array
    {
        $pdo = Database::connection();
        $selector = bin2hex(random_bytes(9));
        $token = bin2hex(random_bytes(32));
        $expiresAt = gmdate('Y-m-d H:i:s', time() + 3600);

        $pdo->beginTransaction();
        try {
            $expireOld = $pdo->prepare(
                'UPDATE password_resets SET used_at = :now WHERE user_id = :user_id AND used_at IS NULL'
            );
            $expireOld->execute(['user_id' => $userId, 'now' => gmdate('Y-m-d H:i:s')]);
            $insert = $pdo->prepare(
                'INSERT INTO password_resets (user_id, selector, token_hash, expires_at) '
                . 'VALUES (:user_id, :selector, :token_hash, :expires_at)'
            );
            $insert->execute([
                'user_id' => $userId,
                'selector' => $selector,
                'token_hash' => hash('sha256', $token),
                'expires_at' => $expiresAt,
            ]);
            $pdo->commit();
        } catch (Throwable $exception) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $exception;
        }

        return compact('selector', 'token');
    }

    public static function resetPassword(string $selector, string $token, string $password): ?int
    {
        $pdo = Database::connection();
        $pdo->beginTransaction();
        try {
            $query = 'SELECT * FROM password_resets WHERE selector = :selector LIMIT 1';
            if (Database::supportsForUpdate()) {
                $query .= ' FOR UPDATE';
            }
            $select = $pdo->prepare($query);
            $select->execute(['selector' => $selector]);
            $reset = $select->fetch();

            $valid = $reset
                && $reset['used_at'] === null
                && strtotime((string) $reset['expires_at']) > time()
                && hash_equals((string) $reset['token_hash'], hash('sha256', $token));
            if (!$valid) {
                $pdo->rollBack();
                return null;
            }

            $updateUser = $pdo->prepare(
                'UPDATE users SET password_hash = :password_hash, session_version = session_version + 1 WHERE id = :id'
            );
            $updateUser->execute(['password_hash' => Security::passwordHash($password), 'id' => $reset['user_id']]);
            $useToken = $pdo->prepare('UPDATE password_resets SET used_at = :now WHERE id = :id');
            $useToken->execute(['id' => $reset['id'], 'now' => gmdate('Y-m-d H:i:s')]);
            $pdo->commit();
            return (int) $reset['user_id'];
        } catch (Throwable $exception) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $exception;
        }
    }

    public static function updatePasswordHash(int $id, string $passwordHash): void
    {
        $statement = Database::connection()->prepare('UPDATE users SET password_hash = :hash WHERE id = :id');
        $statement->execute(['hash' => $passwordHash, 'id' => $id]);
    }

    public static function changePassword(int $id, string $passwordHash): int
    {
        $statement = Database::connection()->prepare(
            'UPDATE users SET password_hash = :hash, session_version = session_version + 1 WHERE id = :id'
        );
        $statement->execute(['hash' => $passwordHash, 'id' => $id]);
        $version = Database::connection()->prepare('SELECT session_version FROM users WHERE id = :id');
        $version->execute(['id' => $id]);
        return (int) $version->fetchColumn();
    }

    public static function createInvited(string $email, string $password, string $firstName, string $lastName): int
    {
        $statement = Database::connection()->prepare(
            'INSERT INTO users (email, password_hash, first_name, last_name, email_verified_at) '
            . 'VALUES (:email, :password_hash, :first_name, :last_name, :verified_at)'
        );
        $statement->execute([
            'email' => $email,
            'password_hash' => Security::passwordHash($password),
            'first_name' => $firstName,
            'last_name' => $lastName,
            'verified_at' => gmdate('Y-m-d H:i:s'),
        ]);
        return (int) Database::lastInsertId();
    }
}
