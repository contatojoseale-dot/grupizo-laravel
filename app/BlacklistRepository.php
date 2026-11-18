<?php

declare(strict_types=1);

/**
 * Lista de bloqueio global da conta.
 *
 * O vínculo é feito por users.id, nunca pelo cliente ativo. Assim, a decisão
 * recebida pelo conector inclui somente números pertencentes ao mesmo usuário.
 */
final class BlacklistRepository
{
    /** @return array{id:int,phone:string,phone_normalized:string,name:?string,reason:?string} */
    public static function add(int $userId, string $phone, ?string $name, ?string $reason): array
    {
        $userId = self::accountOwnerId($userId);
        $normalized = ContactRepository::normalizePhone($phone);
        if ($normalized === null) {
            throw new LogicException('Informe um telefone válido com DDD e código do país.');
        }
        $name = self::cleanOptionalText($name, 120, 'O nome pode ter no máximo 120 caracteres.');
        $reason = self::cleanOptionalText($reason, 240, 'O motivo pode ter no máximo 240 caracteres.');
        $existing = self::equivalentEntry($userId, $normalized);
        if ($existing !== null) {
            $normalized = PhoneIdentity::preferredCanonical((string) $existing['phone_normalized'], $normalized);
        }
        $displayPhone = ContactRepository::displayPhone($normalized);

        $pdo = Database::connection();
        if ($existing !== null) {
            $statement = $pdo->prepare(
                'UPDATE user_blacklist SET name = :name, phone = :phone, phone_normalized = :normalized, reason = :reason, '
                . 'updated_at = CURRENT_TIMESTAMP WHERE id = :id AND user_id = :user_id'
            );
        } elseif (Database::isMySql()) {
            $statement = $pdo->prepare(
                'INSERT INTO user_blacklist (user_id, name, phone, phone_normalized, reason) '
                . 'VALUES (:user_id, :name, :phone, :normalized, :reason) '
                . 'ON DUPLICATE KEY UPDATE id = LAST_INSERT_ID(id), name = VALUES(name), phone = VALUES(phone), reason = VALUES(reason)'
            );
        } else {
            $statement = $pdo->prepare(
                'INSERT INTO user_blacklist (user_id, name, phone, phone_normalized, reason) '
                . 'VALUES (:user_id, :name, :phone, :normalized, :reason) '
                . 'ON CONFLICT(user_id, phone_normalized) DO UPDATE SET name = excluded.name, phone = excluded.phone, reason = excluded.reason, updated_at = CURRENT_TIMESTAMP'
            );
        }
        $parameters = ['user_id' => $userId, 'name' => $name, 'phone' => $displayPhone, 'normalized' => $normalized, 'reason' => $reason];
        if ($existing !== null) {
            $parameters['id'] = (int) $existing['id'];
        }
        $statement->execute($parameters);

        $lookup = $pdo->prepare('SELECT id, phone, phone_normalized, name, reason FROM user_blacklist WHERE user_id = :user_id AND phone_normalized = :normalized LIMIT 1');
        $lookup->execute(['user_id' => $userId, 'normalized' => $normalized]);
        $row = $lookup->fetch();
        if (!is_array($row)) {
            throw new RuntimeException('Não foi possível confirmar a lista de bloqueio.');
        }
        return ['id' => (int) $row['id'], 'phone' => (string) $row['phone'], 'phone_normalized' => (string) $row['phone_normalized'], 'name' => is_string($row['name']) ? $row['name'] : null, 'reason' => is_string($row['reason']) ? $row['reason'] : null];
    }

    public static function remove(int $userId, int $entryId): bool
    {
        $userId = self::accountOwnerId($userId);
        $statement = Database::connection()->prepare('DELETE FROM user_blacklist WHERE id = :id AND user_id = :user_id');
        $statement->execute(['id' => $entryId, 'user_id' => $userId]);
        return $statement->rowCount() === 1;
    }

    /** Exclusão condicional usada após confirmação de um snapshot da entrada. */
    public static function removeIfCurrent(int $userId, int $entryId, string $expectedPhone, string $expectedName, string $expectedReason): bool
    {
        $userId = self::accountOwnerId($userId);
        $statement = Database::connection()->prepare(
            'DELETE FROM user_blacklist WHERE id = :id AND user_id = :user_id AND phone = :phone '
            . "AND COALESCE(name, '') = :name AND COALESCE(reason, '') = :reason"
        );
        $statement->execute([
            'id' => $entryId, 'user_id' => $userId, 'phone' => $expectedPhone,
            'name' => $expectedName, 'reason' => $expectedReason,
        ]);
        return $statement->rowCount() === 1;
    }

    /** Altera somente metadados; o telefone e a regra de proteção permanecem intactos. */
    public static function updateDetailsIfCurrent(int $userId, int $entryId, string $expectedPhone, string $expectedName, string $expectedReason, string $name, string $reason): bool
    {
        $userId = self::accountOwnerId($userId);
        $name = self::cleanOptionalText($name, 120, 'O nome pode ter no máximo 120 caracteres.');
        $reason = self::cleanOptionalText($reason, 240, 'O motivo pode ter no máximo 240 caracteres.');
        $statement = Database::connection()->prepare(
            'UPDATE user_blacklist SET name = :new_name, reason = :new_reason, updated_at = CURRENT_TIMESTAMP '
            . 'WHERE id = :id AND user_id = :user_id AND phone = :phone '
            . "AND COALESCE(name, '') = :expected_name AND COALESCE(reason, '') = :expected_reason"
        );
        $statement->execute([
            'new_name' => $name, 'new_reason' => $reason, 'id' => $entryId,
            'user_id' => $userId, 'phone' => $expectedPhone,
            'expected_name' => $expectedName, 'expected_reason' => $expectedReason,
        ]);
        return $statement->rowCount() === 1;
    }

    /** @return array{items:list<array<string,mixed>>,total:int,page:int,per_page:int} */
    public static function paginate(int $userId, string $search, int $page, int $perPage = 20): array
    {
        $userId = self::accountOwnerId($userId);
        $page = max(1, $page);
        $perPage = max(1, min(100, $perPage));
        $search = mb_substr(trim($search), 0, 120);
        $where = 'user_id = :user_id';
        $parameters = ['user_id' => $userId];
        if ($search !== '') {
            $digits = preg_replace('/\D+/', '', $search) ?? '';
            $where .= ' AND (name LIKE :search OR phone LIKE :search OR reason LIKE :search'
                . ($digits !== '' ? ' OR phone_normalized LIKE :digits' : '') . ')';
            $parameters['search'] = '%' . $search . '%';
            if ($digits !== '') {
                $parameters['digits'] = '%' . $digits . '%';
            }
        }
        $count = Database::connection()->prepare('SELECT COUNT(*) FROM user_blacklist WHERE ' . $where);
        $count->execute($parameters);
        $total = (int) $count->fetchColumn();
        $offset = ($page - 1) * $perPage;
        $statement = Database::connection()->prepare(
            'SELECT id, name, phone, phone_normalized, reason, created_at FROM user_blacklist WHERE ' . $where
            . ' ORDER BY created_at DESC, id DESC LIMIT ' . $perPage . ' OFFSET ' . $offset
        );
        $statement->execute($parameters);
        return ['items' => $statement->fetchAll(), 'total' => $total, 'page' => $page, 'per_page' => $perPage];
    }

    /** @return array<string,mixed>|false */
    public static function findForUser(int $userId, int $entryId): array|false
    {
        $ownerId = self::accountOwnerId($userId);
        $statement = Database::connection()->prepare(
            'SELECT id, name, phone, reason, created_at FROM user_blacklist WHERE id = :id AND user_id = :user_id LIMIT 1'
        );
        $statement->execute(['id' => $entryId, 'user_id' => $ownerId]);
        return $statement->fetch();
    }

    /** @return array<string,mixed>|false */
    public static function findPhoneForUser(int $userId, string $phone): array|false
    {
        $normalized = ContactRepository::normalizePhone($phone);
        if ($normalized === null) {
            throw new InvalidArgumentException('Telefone inválido.');
        }
        $ownerId = self::accountOwnerId($userId);
        $phones = PhoneIdentity::equivalents($normalized);
        $placeholders = implode(',', array_fill(0, count($phones), '?'));
        $statement = Database::connection()->prepare(
            'SELECT id, name, phone, reason, created_at FROM user_blacklist '
            . 'WHERE user_id = ? AND phone_normalized IN (' . $placeholders . ') LIMIT 1'
        );
        $statement->execute([$ownerId, ...$phones]);
        return $statement->fetch();
    }

    /**
     * Valida a origem do evento e retorna somente conexões do mesmo usuário.
     *
     * @return array{blocked:bool,user_id?:int,phone_normalized?:string,connection_ids?:list<string>}
     */
    public static function decisionForConnection(string $connectionId, string $participantJid): array
    {
        $normalized = ContactRepository::normalizePhone($participantJid);
        if ($normalized === null) {
            return ['blocked' => false];
        }
        $phones = PhoneIdentity::equivalents($normalized);
        $placeholders = implode(',', array_fill(0, count($phones), '?'));
        $statement = Database::connection()->prepare(
            'SELECT clients.user_id FROM whatsapp_accounts '
            . 'INNER JOIN clients ON clients.id = whatsapp_accounts.client_id '
            . 'INNER JOIN user_blacklist ON user_blacklist.user_id = clients.user_id AND user_blacklist.phone_normalized IN (' . $placeholders . ') '
            . 'WHERE whatsapp_accounts.connection_id = ? LIMIT 1'
        );
        $statement->execute([...$phones, $connectionId]);
        $userId = $statement->fetchColumn();
        if ($userId === false) {
            return ['blocked' => false];
        }
        $accounts = WhatsAppAccountRepository::allForUser((int) $userId);
        $connectionIds = [];
        foreach ($accounts as $account) {
            if (($account['connection_status'] ?? null) === 'connected' && is_string($account['connection_id'] ?? null)) {
                $connectionIds[] = (string) $account['connection_id'];
            }
        }
        return ['blocked' => true, 'user_id' => (int) $userId, 'phone_normalized' => $normalized, 'connection_ids' => array_values(array_unique($connectionIds))];
    }

    /** @return list<string> */
    public static function connectedConnectionIds(int $userId): array
    {
        $memberUserId = $userId;
        return array_values(array_unique(array_map(
            static fn (array $account): string => (string) $account['connection_id'],
            array_filter(WhatsAppAccountRepository::allForUser($memberUserId), static fn (array $account): bool => ($account['connection_status'] ?? null) === 'connected' && is_string($account['connection_id'] ?? null))
        )));
    }

    private static function accountOwnerId(int $userId): int
    {
        $membership = AccountRepository::membershipForUser($userId);
        return is_array($membership) && $membership['status'] === 'active' ? (int) $membership['owner_user_id'] : $userId;
    }

    /** @return array{id:int,phone_normalized:string}|null */
    private static function equivalentEntry(int $userId, string $phone): ?array
    {
        $phones = PhoneIdentity::equivalents($phone);
        $placeholders = implode(',', array_fill(0, count($phones), '?'));
        $statement = Database::connection()->prepare(
            'SELECT id, phone_normalized FROM user_blacklist WHERE user_id = ? AND phone_normalized IN (' . $placeholders . ') '
            . 'ORDER BY CASE WHEN LENGTH(phone_normalized) = 13 THEN 0 ELSE 1 END, id ASC LIMIT 1'
        );
        $statement->execute([$userId, ...$phones]);
        $row = $statement->fetch();
        return is_array($row)
            ? ['id' => (int) $row['id'], 'phone_normalized' => (string) $row['phone_normalized']]
            : null;
    }

    private static function cleanOptionalText(?string $value, int $maximum, string $message): ?string
    {
        $value = trim(preg_replace('/\s+/u', ' ', (string) $value) ?? '');
        if ($value === '') {
            return null;
        }
        if (Security::stringLength($value) > $maximum || preg_match('/[\p{C}]/u', $value) === 1) {
            throw new LogicException($message);
        }
        return $value;
    }
}
