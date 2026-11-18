<?php

declare(strict_types=1);

/**
 * Centraliza o contexto da empresa, preferências pessoais e equipe.
 *
 * O login continua pertencendo a users. A empresa e os acessos vivem nas
 * tabelas de relacionamento, evitando duplicar credenciais por organização.
 */
final class AccountRepository
{
    /** @param array<string,mixed> $user @return array<string,mixed> */
    public static function ensureForUser(array $user): array
    {
        $userId = (int) $user['id'];
        $member = self::membershipForUser($userId);
        if (is_array($member)) {
            self::attachPendingAudit($userId, (int) $member['organization_id']);
            return $member;
        }

        $pdo = Database::connection();
        $ownsTransaction = !$pdo->inTransaction();
        if ($ownsTransaction) {
            $pdo->beginTransaction();
        }
        try {
            $organization = $pdo->prepare('SELECT * FROM organizations WHERE owner_user_id = :user_id LIMIT 1');
            $organization->execute(['user_id' => $userId]);
            $organizationRow = $organization->fetch();
            if (!is_array($organizationRow)) {
                $displayName = trim((string) ($user['company_name'] ?? ''));
                if ($displayName === '') {
                    $displayName = trim((string) ($user['first_name'] ?? '') . ' ' . (string) ($user['last_name'] ?? ''));
                }
                if ($displayName === '') {
                    $displayName = (string) $user['email'];
                }
                $insertOrganization = $pdo->prepare(
                    'INSERT INTO organizations (owner_user_id, name, legal_name, document_hash, document_encrypted, admin_email) '
                    . 'VALUES (:owner_user_id, :name, :legal_name, :document_hash, :document_encrypted, :admin_email)'
                );
                $insertOrganization->execute([
                    'owner_user_id' => $userId,
                    'name' => $displayName,
                    'legal_name' => ($user['company_name'] ?? null) ?: null,
                    'document_hash' => $user['document_hash'] ?? null,
                    'document_encrypted' => $user['document_encrypted'] ?? null,
                    'admin_email' => (string) $user['email'],
                ]);
                $organizationId = (int) Database::lastInsertId($pdo);
            } else {
                $organizationId = (int) $organizationRow['id'];
            }

            $displayName = trim((string) ($user['first_name'] ?? '') . ' ' . (string) ($user['last_name'] ?? ''));
            if ($displayName === '') {
                $displayName = ($user['company_name'] ?? null) ?: (string) $user['email'];
            }
            $insertMember = $pdo->prepare(
                'INSERT INTO organization_members (organization_id, user_id, invited_name, email, role, all_clients, status, accepted_at) '
                . "VALUES (:organization_id, :user_id, :name, :email, 'owner', TRUE, 'active', :accepted_at)"
            );
            $insertMember->execute([
                'organization_id' => $organizationId,
                'user_id' => $userId,
                'name' => $displayName,
                'email' => (string) $user['email'],
                'accepted_at' => gmdate('Y-m-d H:i:s'),
            ]);
            if ($ownsTransaction) {
                $pdo->commit();
            }
        } catch (Throwable $exception) {
            if ($ownsTransaction && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            // Duas requisições iniciais podem tentar criar a mesma relação.
            $member = self::membershipForUser($userId);
            if (is_array($member)) {
                return $member;
            }
            throw $exception;
        }

        $member = self::membershipForUser($userId);
        if (!is_array($member)) {
            throw new RuntimeException('Não foi possível preparar a empresa deste usuário.');
        }
        self::attachPendingAudit($userId, (int) $member['organization_id']);
        return $member;
    }

    private static function attachPendingAudit(int $userId, int $organizationId): void
    {
        try {
            $statement = Database::connection()->prepare(
                'UPDATE security_audit_log SET organization_id = :organization_id WHERE user_id = :user_id AND organization_id IS NULL'
            );
            $statement->execute(['organization_id' => $organizationId, 'user_id' => $userId]);
        } catch (PDOException) {
            // Compatibilidade durante uma implantação em que a migration ainda
            // não tenha terminado; a auditoria nunca bloqueia o acesso principal.
        }
    }

    /** @return array<string,mixed>|false */
    public static function membershipForUser(int $userId): array|false
    {
        $statement = Database::connection()->prepare(
            'SELECT organization_members.*, organizations.owner_user_id, organizations.name AS organization_name, '
            . 'owner.plan_code AS owner_plan_code '
            . 'FROM organization_members INNER JOIN organizations ON organizations.id = organization_members.organization_id '
            . 'INNER JOIN users AS owner ON owner.id = organizations.owner_user_id '
            . 'WHERE organization_members.user_id = :user_id '
            . "ORDER BY CASE WHEN organization_members.status = 'active' THEN 0 ELSE 1 END, "
            . "CASE WHEN organization_members.role = 'owner' THEN 0 ELSE 1 END, organization_members.id ASC LIMIT 1"
        );
        $statement->execute(['user_id' => $userId]);
        return $statement->fetch();
    }

    /** @param array<string,mixed> $user */
    public static function isOwner(array $user): bool
    {
        return ($user['account_role'] ?? null) === 'owner';
    }

    /** @param array<string,mixed> $user */
    public static function requireOwner(array $user): void
    {
        if (!self::isOwner($user)) {
            http_response_code(403);
            require APP_ROOT . '/public/forbidden.php';
            exit;
        }
    }

    /** @return array<string,mixed> */
    public static function profile(int $userId): array
    {
        $statement = Database::connection()->prepare(
            'SELECT users.*, user_settings.phone, user_settings.timezone, user_settings.language, user_settings.profile_image_path, '
            . 'user_settings.notify_whatsapp_failure, user_settings.notify_report_ready, '
            . 'user_settings.notify_automation_problem, user_settings.notify_team_changes '
            . 'FROM users LEFT JOIN user_settings ON user_settings.user_id = users.id WHERE users.id = :user_id LIMIT 1'
        );
        $statement->execute(['user_id' => $userId]);
        $profile = $statement->fetch();
        if (!is_array($profile)) {
            throw new RuntimeException('Usuário não encontrado.');
        }
        $profile['timezone'] = $profile['timezone'] ?: 'America/Sao_Paulo';
        $profile['language'] = $profile['language'] ?: 'pt-BR';
        return $profile;
    }

    public static function appearanceTheme(int $userId): string
    {
        $statement = Database::connection()->prepare('SELECT appearance_theme FROM user_settings WHERE user_id = :user_id LIMIT 1');
        $statement->execute(['user_id' => $userId]);
        $theme = $statement->fetchColumn();
        return ThemeResolver::normalize($theme);
    }

    public static function updateAppearanceTheme(int $userId, string $theme): void
    {
        if (!ThemeResolver::enabled($theme)) {
            throw new InvalidArgumentException('Disabled theme.');
        }
        $pdo = Database::connection();
        $exists = $pdo->prepare('SELECT user_id FROM user_settings WHERE user_id = :user_id LIMIT 1');
        $exists->execute(['user_id' => $userId]);
        if ($exists->fetchColumn() !== false) {
            $statement = $pdo->prepare('UPDATE user_settings SET appearance_theme = :theme WHERE user_id = :user_id');
        } else {
            $statement = $pdo->prepare('INSERT INTO user_settings (user_id, appearance_theme) VALUES (:user_id, :theme)');
        }
        $statement->execute(['theme' => $theme, 'user_id' => $userId]);
    }

    public static function updateProfile(int $userId, string $firstName, string $lastName, string $email, ?string $phone, string $timezone, ?string $imagePath): void
    {
        $pdo = Database::connection();
        $pdo->beginTransaction();
        try {
            $update = $pdo->prepare('UPDATE users SET first_name = :first_name, last_name = :last_name, email = :email WHERE id = :id');
            $update->execute(['first_name' => $firstName, 'last_name' => $lastName, 'email' => $email, 'id' => $userId]);
            self::upsertSettings($pdo, $userId, $phone, $timezone, $imagePath);
            $syncMember = $pdo->prepare('UPDATE organization_members SET invited_name = :name, email = :email WHERE user_id = :user_id');
            $syncMember->execute(['name' => trim($firstName . ' ' . $lastName), 'email' => $email, 'user_id' => $userId]);
            $pdo->commit();
        } catch (Throwable $exception) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $exception;
        }
    }

    private static function upsertSettings(PDO $pdo, int $userId, ?string $phone, string $timezone, ?string $imagePath): void
    {
        $exists = $pdo->prepare('SELECT profile_image_path FROM user_settings WHERE user_id = :user_id LIMIT 1');
        $exists->execute(['user_id' => $userId]);
        $row = $exists->fetch();
        if (is_array($row)) {
            $sql = 'UPDATE user_settings SET phone = :phone, timezone = :timezone';
            $parameters = ['phone' => $phone, 'timezone' => $timezone, 'user_id' => $userId];
            if ($imagePath !== null) {
                $sql .= ', profile_image_path = :image_path';
                $parameters['image_path'] = $imagePath;
            }
            $sql .= ' WHERE user_id = :user_id';
            $statement = $pdo->prepare($sql);
            $statement->execute($parameters);
            return;
        }
        $statement = $pdo->prepare(
            'INSERT INTO user_settings (user_id, phone, timezone, profile_image_path) VALUES (:user_id, :phone, :timezone, :image_path)'
        );
        $statement->execute(['user_id' => $userId, 'phone' => $phone, 'timezone' => $timezone, 'image_path' => $imagePath]);
    }

    /** @return array<string,mixed> */
    public static function company(int $organizationId): array
    {
        $statement = Database::connection()->prepare('SELECT * FROM organizations WHERE id = :id LIMIT 1');
        $statement->execute(['id' => $organizationId]);
        $company = $statement->fetch();
        if (!is_array($company)) {
            throw new RuntimeException('Empresa não encontrada.');
        }
        return $company;
    }

    public static function updateCompany(int $organizationId, string $name, ?string $legalName, ?string $document, string $adminEmail, ?string $phone, ?string $logoPath): void
    {
        $parameters = [
            'id' => $organizationId, 'name' => $name, 'legal_name' => $legalName,
            'admin_email' => $adminEmail, 'phone' => $phone,
            'document_hash' => $document !== null ? PersonalData::documentHash(strlen($document) === 14 ? 'pj' : 'pf', $document) : null,
            'document_encrypted' => $document !== null ? PersonalData::encrypt($document) : null,
        ];
        $sql = 'UPDATE organizations SET name = :name, legal_name = :legal_name, document_hash = :document_hash, '
            . 'document_encrypted = :document_encrypted, admin_email = :admin_email, phone = :phone';
        if ($logoPath !== null) {
            $sql .= ', logo_path = :logo_path';
            $parameters['logo_path'] = $logoPath;
        }
        $sql .= ' WHERE id = :id';
        $statement = Database::connection()->prepare($sql);
        $statement->execute($parameters);
    }

    /** @return list<array<string,mixed>> */
    public static function members(int $organizationId): array
    {
        $statement = Database::connection()->prepare(
            'SELECT organization_members.*, users.first_name, users.last_name, '
            . '(SELECT COUNT(*) FROM member_client_access WHERE member_client_access.organization_member_id = organization_members.id) AS client_count '
            . 'FROM organization_members LEFT JOIN users ON users.id = organization_members.user_id '
            . 'WHERE organization_members.organization_id = :organization_id '
            . "ORDER BY CASE WHEN organization_members.role = 'owner' THEN 0 ELSE 1 END, organization_members.created_at ASC"
        );
        $statement->execute(['organization_id' => $organizationId]);
        return $statement->fetchAll();
    }

    /** @return list<int> */
    public static function memberClientIds(int $memberId, int $organizationId): array
    {
        $statement = Database::connection()->prepare(
            'SELECT member_client_access.client_id FROM member_client_access '
            . 'INNER JOIN organization_members ON organization_members.id = member_client_access.organization_member_id '
            . 'WHERE organization_members.id = :member_id AND organization_members.organization_id = :organization_id'
        );
        $statement->execute(['member_id' => $memberId, 'organization_id' => $organizationId]);
        return array_map('intval', $statement->fetchAll(PDO::FETCH_COLUMN));
    }

    /** @param list<int> $clientIds @return array{selector:string,token:string,member_id:int} */
    public static function inviteMember(int $organizationId, int $invitedBy, string $name, string $email, bool $allClients, array $clientIds): array
    {
        $email = Security::normalizeEmail($email);
        $name = trim($name);
        if (!Security::isValidEmail($email) || Security::stringLength($name) < 2 || Security::stringLength($name) > 200) {
            throw new LogicException('invalid_invitation_identity');
        }
        $owner = Database::connection()->prepare('SELECT id FROM organizations WHERE id=? AND owner_user_id=?');
        $owner->execute([$organizationId,$invitedBy]);
        if ($owner->fetchColumn() === false) {
            throw new LogicException('invitation_scope_denied');
        }
        $existingUser = UserRepository::findByEmail($email);
        if (is_array($existingUser)) {
            $active = self::membershipForUser((int) $existingUser['id']);
            if (is_array($active)) {
                throw new LogicException('Este e-mail já participa de uma empresa no Grupizo.');
            }
        }
        $selector = bin2hex(random_bytes(9));
        $token = bin2hex(random_bytes(32));
        $pdo = Database::connection();
        $pdo->beginTransaction();
        try {
            $planSql = 'SELECT users.plan_code FROM organizations '
                . 'INNER JOIN users ON users.id = organizations.owner_user_id '
                . 'WHERE organizations.id = :organization_id LIMIT 1';
            if (Database::supportsForUpdate()) {
                $planSql .= ' FOR UPDATE';
            }
            $planStatement = $pdo->prepare($planSql);
            $planStatement->execute(['organization_id' => $organizationId]);
            $planCode = (string) ($planStatement->fetchColumn() ?: Plan::FREE);
            $memberLimit = PlanRepository::effectiveLimitValue($planCode, 'team_members', $organizationId);
            if ($memberLimit !== null) {
                $memberCount = $pdo->prepare(
                    "SELECT COUNT(*) FROM organization_members WHERE organization_id = :organization_id AND status IN ('active', 'pending')"
                );
                $memberCount->execute(['organization_id' => $organizationId]);
                if ((int) $memberCount->fetchColumn() >= $memberLimit) {
                    throw new LogicException(
                        sprintf('O plano %s permite até %d usuário%s na equipe.', Plan::label($planCode), $memberLimit, $memberLimit === 1 ? '' : 's')
                    );
                }
            }
            self::assertClientIds($pdo, $organizationId, $allClients ? [] : $clientIds);
            $insert = $pdo->prepare(
                'INSERT INTO organization_members (organization_id, user_id, invited_name, email, role, all_clients, status, invite_selector, invite_token_hash, invite_expires_at, invited_by) '
                . "VALUES (:organization_id, :user_id, :name, :email, 'member', :all_clients, 'pending', :selector, :token_hash, :expires_at, :invited_by)"
            );
            $insert->execute([
                'organization_id' => $organizationId, 'user_id' => is_array($existingUser) ? (int) $existingUser['id'] : null,
                'name' => $name, 'email' => $email,
                'all_clients' => $allClients ? 1 : 0, 'selector' => $selector,
                'token_hash' => hash('sha256', $token), 'expires_at' => gmdate('Y-m-d H:i:s', time() + 86400),
                'invited_by' => $invitedBy,
            ]);
            $memberId = (int) Database::lastInsertId($pdo);
            self::replaceMemberClients($pdo, $memberId, $clientIds, $allClients);
            $pdo->commit();
            return ['selector' => $selector, 'token' => $token, 'member_id' => $memberId];
        } catch (Throwable $exception) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $exception;
        }
    }

    /** @param list<int> $clientIds */
    public static function updateMember(int $memberId, int $organizationId, string $name, bool $allClients, array $clientIds): void
    {
        $pdo = Database::connection();
        $pdo->beginTransaction();
        try {
            $member = self::findManagedMember($pdo, $memberId, $organizationId);
            self::assertClientIds($pdo, $organizationId, $allClients ? [] : $clientIds);
            $update = $pdo->prepare(
                'UPDATE organization_members SET invited_name = :name, all_clients = :all_clients WHERE id = :id AND organization_id = :organization_id'
            );
            $update->execute(['name' => $name, 'all_clients' => $allClients ? 1 : 0, 'id' => $memberId, 'organization_id' => $organizationId]);
            if ($member['user_id'] !== null) {
                $parts = preg_split('/\s+/', trim($name), 2) ?: [];
                $sync = $pdo->prepare('UPDATE users SET first_name = :first_name, last_name = :last_name WHERE id = :id');
                $sync->execute(['first_name' => $parts[0] ?? $name, 'last_name' => $parts[1] ?? '', 'id' => $member['user_id']]);
            }
            self::replaceMemberClients($pdo, $memberId, $clientIds, $allClients);
            $pdo->commit();
        } catch (Throwable $exception) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $exception;
        }
    }

    public static function setMemberStatus(int $memberId, int $organizationId, string $status): void
    {
        if (!in_array($status, ['active', 'disabled'], true)) {
            throw new LogicException('Status de membro inválido.');
        }
        $pdo = Database::connection();
        $member = self::findManagedMember($pdo, $memberId, $organizationId);
        if ($status === 'active' && ($member['status'] === 'pending' || $member['user_id'] === null || $member['accepted_at'] === null)) {
            throw new LogicException('O convite precisa ser aceito antes da ativação.');
        }
        $statement = $pdo->prepare('UPDATE organization_members SET status = :status WHERE id = :id AND organization_id = :organization_id');
        $statement->execute(['status' => $status, 'id' => $memberId, 'organization_id' => $organizationId]);
        if ($status === 'disabled' && $member['user_id'] !== null) {
            self::incrementSessionVersion($pdo, (int) $member['user_id']);
        }
    }

    public static function removeMember(int $memberId, int $organizationId): void
    {
        $pdo = Database::connection();
        $member = self::findManagedMember($pdo, $memberId, $organizationId);
        $statement = $pdo->prepare("DELETE FROM organization_members WHERE id = :id AND organization_id = :organization_id AND role = 'member'");
        $statement->execute(['id' => $memberId, 'organization_id' => $organizationId]);
        if ($member['user_id'] !== null) {
            self::incrementSessionVersion($pdo, (int) $member['user_id']);
        }
    }

    /** @return array{selector:string,token:string,email:string,name:string} */
    public static function renewInvite(int $memberId, int $organizationId): array
    {
        $pdo = Database::connection();
        $member = self::findManagedMember($pdo, $memberId, $organizationId);
        if ($member['status'] !== 'pending' && !($member['status'] === 'disabled' && $member['user_id'] === null && $member['accepted_at'] === null)) {
            throw new LogicException('Somente convites pendentes podem ser reenviados.');
        }
        $selector = bin2hex(random_bytes(9));
        $token = bin2hex(random_bytes(32));
        $statement = $pdo->prepare(
            "UPDATE organization_members SET status='pending', invite_selector = :selector, invite_token_hash = :token_hash, invite_expires_at = :expires_at "
            . "WHERE id = :id AND organization_id = :organization_id AND (status='pending' OR (status='disabled' AND user_id IS NULL AND accepted_at IS NULL))"
        );
        $statement->execute([
            'selector' => $selector, 'token_hash' => hash('sha256', $token),
            'expires_at' => gmdate('Y-m-d H:i:s', time() + 86400), 'id' => $memberId, 'organization_id' => $organizationId,
        ]);
        if ($statement->rowCount() !== 1) {
            throw new LogicException('invitation_no_longer_pending');
        }
        return ['selector' => $selector, 'token' => $token, 'email' => (string) $member['email'], 'name' => (string) $member['invited_name']];
    }

    public static function revokeInvite(int $memberId, int $organizationId): void
    {
        $pdo = Database::connection();
        self::findManagedMember($pdo, $memberId, $organizationId);
        $q = $pdo->prepare("UPDATE organization_members SET status='disabled',invite_selector=NULL,invite_token_hash=NULL,invite_expires_at=NULL WHERE id=? AND organization_id=? AND role='member' AND status='pending'");
        $q->execute([$memberId,$organizationId]);
        if ($q->rowCount() !== 1) {
            throw new LogicException('invitation_no_longer_pending');
        }
    }

    /** @return array<string,mixed>|false */
    public static function findInvite(string $selector, string $token): array|false
    {
        $statement = Database::connection()->prepare(
            "SELECT organization_members.*, organizations.name AS organization_name FROM organization_members "
            . "INNER JOIN organizations ON organizations.id = organization_members.organization_id "
            . "WHERE organization_members.invite_selector = :selector AND organization_members.status = 'pending' LIMIT 1"
        );
        $statement->execute(['selector' => $selector]);
        $invite = $statement->fetch();
        if (!is_array($invite) || !is_string($invite['invite_token_hash']) || !hash_equals($invite['invite_token_hash'], hash('sha256', $token))
            || strtotime((string) $invite['invite_expires_at']) <= time()) {
            return false;
        }
        return $invite;
    }

    public static function acceptInvite(int $memberId, string $token, string $password): int
    {
        $pdo = Database::connection();
        $pdo->beginTransaction();
        try {
            $query = "SELECT * FROM organization_members WHERE id = :id AND status = 'pending' LIMIT 1";
            if (Database::supportsForUpdate()) {
                $query .= ' FOR UPDATE';
            }
            $statement = $pdo->prepare($query);
            $statement->execute(['id' => $memberId]);
            $invite = $statement->fetch();
            if (!is_array($invite) || !is_string($invite['invite_token_hash']) || !hash_equals($invite['invite_token_hash'], hash('sha256', $token))
                || strtotime((string) $invite['invite_expires_at']) <= time()) {
                throw new LogicException('Este convite expirou ou já foi utilizado.');
            }
            $existing = UserRepository::findByEmail((string) $invite['email']);
            if (is_array($existing)) {
                $existingMembership = self::membershipForUser((int) $existing['id']);
                if (is_array($existingMembership) && (int) $existingMembership['id'] !== (int) $invite['id']) {
                    throw new LogicException('Este e-mail já participa de uma empresa no Grupizo.');
                }
                if (!password_verify($password, (string) $existing['password_hash'])) {
                    throw new LogicException('A senha informada não confere.');
                }
                $userId = (int) $existing['id'];
            } else {
                if (Security::passwordError($password, (string)$invite['email']) !== null) {
                    throw new LogicException('invalid_invitation_password');
                }
                $parts = preg_split('/\s+/', trim((string) $invite['invited_name']), 2) ?: [];
                $userId = UserRepository::createInvited(
                    (string) $invite['email'],
                    $password,
                    $parts[0] ?? (string) $invite['invited_name'],
                    $parts[1] ?? ''
                );
            }
            $update = $pdo->prepare(
                "UPDATE organization_members SET user_id = :user_id, status = 'active', accepted_at = :accepted_at, "
                . 'invite_selector = NULL, invite_token_hash = NULL, invite_expires_at = NULL WHERE id = :id'
            );
            $update->execute(['user_id' => $userId, 'accepted_at' => gmdate('Y-m-d H:i:s'), 'id' => $memberId]);
            $pdo->commit();
            return $userId;
        } catch (Throwable $exception) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $exception;
        }
    }

    /** @param array<string,bool> $values */
    public static function updateNotifications(int $userId, array $values): void
    {
        $profile = self::profile($userId);
        $pdo = Database::connection();
        self::upsertSettings($pdo, $userId, $profile['phone'] ?: null, (string) $profile['timezone'], null);
        $statement = $pdo->prepare(
            'UPDATE user_settings SET notify_whatsapp_failure = :whatsapp, notify_report_ready = :report, '
            . 'notify_automation_problem = :automation, notify_team_changes = :team WHERE user_id = :user_id'
        );
        $statement->execute([
            'whatsapp' => !empty($values['whatsapp']) ? 1 : 0, 'report' => !empty($values['report']) ? 1 : 0,
            'automation' => !empty($values['automation']) ? 1 : 0, 'team' => !empty($values['team']) ? 1 : 0,
            'user_id' => $userId,
        ]);
    }

    /** @return array<string,mixed> */
    private static function findManagedMember(PDO $pdo, int $memberId, int $organizationId): array
    {
        $statement = $pdo->prepare(
            "SELECT * FROM organization_members WHERE id = :id AND organization_id = :organization_id AND role = 'member' LIMIT 1"
        );
        $statement->execute(['id' => $memberId, 'organization_id' => $organizationId]);
        $member = $statement->fetch();
        if (!is_array($member)) {
            throw new LogicException('Membro não encontrado.');
        }
        return $member;
    }

    /** @param list<int> $clientIds */
    private static function assertClientIds(PDO $pdo, int $organizationId, array $clientIds): void
    {
        if ($clientIds === []) {
            return;
        }
        $clientIds = array_values(array_unique(array_filter($clientIds, static fn (int $id): bool => $id > 0)));
        $placeholders = implode(',', array_fill(0, count($clientIds), '?'));
        $statement = $pdo->prepare(
            'SELECT COUNT(*) FROM clients INNER JOIN organizations ON organizations.owner_user_id = clients.user_id '
            . 'WHERE organizations.id = ? AND clients.id IN (' . $placeholders . ')'
        );
        $statement->execute(array_merge([$organizationId], $clientIds));
        if ((int) $statement->fetchColumn() !== count($clientIds)) {
            throw new LogicException('Um dos clientes selecionados não pertence a esta empresa.');
        }
    }

    /** @param list<int> $clientIds */
    private static function replaceMemberClients(PDO $pdo, int $memberId, array $clientIds, bool $allClients): void
    {
        $delete = $pdo->prepare('DELETE FROM member_client_access WHERE organization_member_id = :member_id');
        $delete->execute(['member_id' => $memberId]);
        if ($allClients) {
            return;
        }
        $insert = $pdo->prepare('INSERT INTO member_client_access (organization_member_id, client_id) VALUES (:member_id, :client_id)');
        foreach (array_values(array_unique($clientIds)) as $clientId) {
            $insert->execute(['member_id' => $memberId, 'client_id' => $clientId]);
        }
    }

    private static function incrementSessionVersion(PDO $pdo, int $userId): void
    {
        $statement = $pdo->prepare('UPDATE users SET session_version = session_version + 1 WHERE id = :id');
        $statement->execute(['id' => $userId]);
    }
}
