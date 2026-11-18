<?php

declare(strict_types=1);

/** Explicit installation-level authority; an organization owner is not implicitly a system administrator. */
final class InstallationAdministration
{
    public static function isAdministrator(int $userId): bool
    {
        try {
            $q = Database::connection()->prepare('SELECT user_id FROM installation_administrators WHERE user_id=?');
            $q->execute([$userId]);
            return $q->fetchColumn() !== false;
        } catch (PDOException) {
            return false;
        } // Fail closed before the additive migration.
    }
    public static function requireAdministrator(array $user): void
    {
        if (self::isAdministrator((int)$user['id'])) {
            return;
        }
        http_response_code(403);
        require APP_ROOT.'/public/forbidden.php';
        exit;
    }
    /** Internal bootstrap primitive for the future installer. No HTTP bootstrap route is exposed in phase 1. */
    public static function createFirstOwner(string $email, string $password, string $name): int
    {
        if (PHP_SAPI !== 'cli') {
            throw new LogicException('installation_bootstrap_cli_only');
        }
        $email = Security::normalizeEmail($email);
        $name = trim($name);
        if (!Security::isValidEmail($email) || Security::stringLength($name) < 2 || Security::stringLength($name) > 200) {
            throw new LogicException('invalid_bootstrap_identity');
        }
        if (Security::passwordError($password, $email) !== null) {
            throw new LogicException('invalid_bootstrap_password');
        }
        $pdo = Database::connection();
        $pdo->beginTransaction();
        try {
            if (Database::isPostgreSql()) {
                $pdo->query("SELECT pg_advisory_xact_lock(hashtext('grupizo:initial-installation-owner'))")->fetchColumn();
            }
            if ((int)$pdo->query('SELECT count(*) FROM installation_administrators')->fetchColumn() > 0) {
                throw new LogicException('installation_already_initialized');
            }
            if (UserRepository::findByEmail($email)) {
                throw new LogicException('bootstrap_email_already_exists');
            }
            $parts = preg_split('/\s+/', $name, 2);
            $id = UserRepository::createInvited($email, $password, $parts[0], $parts[1] ?? '');
            AccountRepository::ensureForUser(UserRepository::findById($id));
            $q = $pdo->prepare('INSERT INTO installation_administrators(user_id) VALUES(?)');
            $q->execute([$id]);
            Audit::recordStrict('installation.initial_owner_created', $id, ['resource_type' => 'installation']);
            $pdo->commit();
            return $id;
        } catch (Throwable $error) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }throw $error;
        }
    }
}
