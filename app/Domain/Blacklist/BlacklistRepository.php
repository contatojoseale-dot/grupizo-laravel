<?php

declare(strict_types=1);

namespace App\Domain\Blacklist;

use App\Domain\Contacts\ContactRepository;
use App\Domain\Phone\PhoneIdentity;
use Illuminate\Database\DatabaseManager;
use InvalidArgumentException;
use LogicException;
use PDO;
use RuntimeException;

/**
 * Account-wide global blocklist.
 *
 * Entries are bound to the account owner (`users.id`), never to an individual
 * client workspace, so enforcement decisions apply across all clients of that
 * account while remaining strictly isolated from other accounts.
 */
final class BlacklistRepository
{
    public function __construct(
        private readonly DatabaseManager $db,
    ) {
    }

    /**
     * @return array{id: int, phone: string, phone_normalized: string, name: ?string, reason: ?string}
     */
    public function add(int $userId, string $phone, ?string $name, ?string $reason): array
    {
        $userId = $this->accountOwnerId($userId);
        $normalized = ContactRepository::normalizePhone($phone);
        if ($normalized === null) {
            throw new LogicException((string) __('blacklist.errors.phone_invalid'));
        }

        $name = self::cleanOptionalText($name, 120, (string) __('blacklist.errors.name_too_long'));
        $reason = self::cleanOptionalText($reason, 240, (string) __('blacklist.errors.reason_too_long'));
        $existing = $this->equivalentEntry($userId, $normalized);
        if ($existing !== null) {
            $normalized = PhoneIdentity::preferredCanonical((string) $existing['phone_normalized'], $normalized);
        }
        $displayPhone = ContactRepository::displayPhone($normalized);

        $pdo = $this->pdo();
        if ($existing !== null) {
            $statement = $pdo->prepare(
                'UPDATE user_blacklist SET name = :name, phone = :phone, phone_normalized = :normalized, reason = :reason, '
                . 'updated_at = CURRENT_TIMESTAMP WHERE id = :id AND user_id = :user_id'
            );
        } else {
            $statement = $pdo->prepare(
                'INSERT INTO user_blacklist (user_id, name, phone, phone_normalized, reason) '
                . 'VALUES (:user_id, :name, :phone, :normalized, :reason) '
                . 'ON CONFLICT(user_id, phone_normalized) DO UPDATE SET name = excluded.name, phone = excluded.phone, reason = excluded.reason, updated_at = CURRENT_TIMESTAMP'
            );
        }

        $parameters = [
            'user_id' => $userId,
            'name' => $name,
            'phone' => $displayPhone,
            'normalized' => $normalized,
            'reason' => $reason,
        ];
        if ($existing !== null) {
            $parameters['id'] = (int) $existing['id'];
        }
        $statement->execute($parameters);

        $lookup = $pdo->prepare(
            'SELECT id, phone, phone_normalized, name, reason FROM user_blacklist '
            . 'WHERE user_id = :user_id AND phone_normalized = :normalized LIMIT 1'
        );
        $lookup->execute(['user_id' => $userId, 'normalized' => $normalized]);
        $row = $lookup->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row)) {
            throw new RuntimeException((string) __('blacklist.errors.confirm_failed'));
        }

        return [
            'id' => (int) $row['id'],
            'phone' => (string) $row['phone'],
            'phone_normalized' => (string) $row['phone_normalized'],
            'name' => is_string($row['name'] ?? null) ? $row['name'] : null,
            'reason' => is_string($row['reason'] ?? null) ? $row['reason'] : null,
        ];
    }

    public function remove(int $userId, int $entryId): bool
    {
        $userId = $this->accountOwnerId($userId);
        $statement = $this->pdo()->prepare('DELETE FROM user_blacklist WHERE id = :id AND user_id = :user_id');
        $statement->execute(['id' => $entryId, 'user_id' => $userId]);

        return $statement->rowCount() === 1;
    }

    /**
     * Conditional deletion used after reviewing and approving an entry snapshot.
     */
    public function removeIfCurrent(
        int $userId,
        int $entryId,
        string $expectedPhone,
        string $expectedName,
        string $expectedReason,
    ): bool {
        $userId = $this->accountOwnerId($userId);
        $statement = $this->pdo()->prepare(
            'DELETE FROM user_blacklist WHERE id = :id AND user_id = :user_id AND phone = :phone '
            . "AND COALESCE(name, '') = :name AND COALESCE(reason, '') = :reason"
        );
        $statement->execute([
            'id' => $entryId,
            'user_id' => $userId,
            'phone' => $expectedPhone,
            'name' => $expectedName,
            'reason' => $expectedReason,
        ]);

        return $statement->rowCount() === 1;
    }

    /**
     * Updates metadata only; phone identity and protection rule remain intact.
     */
    public function updateDetailsIfCurrent(
        int $userId,
        int $entryId,
        string $expectedPhone,
        string $expectedName,
        string $expectedReason,
        string $name,
        string $reason,
    ): bool {
        $userId = $this->accountOwnerId($userId);
        $cleanName = self::cleanOptionalText($name, 120, (string) __('blacklist.errors.name_too_long'));
        $cleanReason = self::cleanOptionalText($reason, 240, (string) __('blacklist.errors.reason_too_long'));
        $statement = $this->pdo()->prepare(
            'UPDATE user_blacklist SET name = :new_name, reason = :new_reason, updated_at = CURRENT_TIMESTAMP '
            . 'WHERE id = :id AND user_id = :user_id AND phone = :phone '
            . "AND COALESCE(name, '') = :expected_name AND COALESCE(reason, '') = :expected_reason"
        );
        $statement->execute([
            'new_name' => $cleanName,
            'new_reason' => $cleanReason,
            'id' => $entryId,
            'user_id' => $userId,
            'phone' => $expectedPhone,
            'expected_name' => $expectedName,
            'expected_reason' => $expectedReason,
        ]);

        return $statement->rowCount() === 1;
    }

    /**
     * @return array{items: list<array<string, mixed>>, total: int, page: int, per_page: int}
     */
    public function paginate(int $userId, string $search, int $page, int $perPage = 20): array
    {
        $userId = $this->accountOwnerId($userId);
        $page = max(1, $page);
        $perPage = max(1, min(100, $perPage));
        $search = mb_substr(trim($search), 0, 120, 'UTF-8');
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

        $pdo = $this->pdo();
        $count = $pdo->prepare('SELECT COUNT(*) FROM user_blacklist WHERE ' . $where);
        $count->execute($parameters);
        $total = (int) $count->fetchColumn();

        $offset = ($page - 1) * $perPage;
        $statement = $pdo->prepare(
            'SELECT id, name, phone, phone_normalized, reason, created_at FROM user_blacklist WHERE ' . $where
            . ' ORDER BY created_at DESC, id DESC LIMIT ' . $perPage . ' OFFSET ' . $offset
        );
        $statement->execute($parameters);

        /** @var list<array<string, mixed>> $items */
        $items = array_values($statement->fetchAll(PDO::FETCH_ASSOC));

        return [
            'items' => $items,
            'total' => $total,
            'page' => $page,
            'per_page' => $perPage,
        ];
    }

    /**
     * @return array<string, mixed>|false
     */
    public function findForUser(int $userId, int $entryId): array|false
    {
        $ownerId = $this->accountOwnerId($userId);
        $statement = $this->pdo()->prepare(
            'SELECT id, name, phone, reason, created_at FROM user_blacklist WHERE id = :id AND user_id = :user_id LIMIT 1'
        );
        $statement->execute(['id' => $entryId, 'user_id' => $ownerId]);

        return $statement->fetch(PDO::FETCH_ASSOC);
    }

    /**
     * @return array<string, mixed>|false
     */
    public function findPhoneForUser(int $userId, string $phone): array|false
    {
        $normalized = ContactRepository::normalizePhone($phone);
        if ($normalized === null) {
            throw new InvalidArgumentException((string) __('blacklist.errors.phone_lookup_invalid'));
        }

        $ownerId = $this->accountOwnerId($userId);
        $phones = PhoneIdentity::equivalents($normalized);
        $placeholders = implode(',', array_fill(0, count($phones), '?'));
        $statement = $this->pdo()->prepare(
            'SELECT id, name, phone, reason, created_at FROM user_blacklist '
            . 'WHERE user_id = ? AND phone_normalized IN (' . $placeholders . ') LIMIT 1'
        );
        $statement->execute([$ownerId, ...$phones]);

        return $statement->fetch(PDO::FETCH_ASSOC);
    }

    /**
     * Validates event origin and returns only connections belonging to the same account owner.
     *
     * @return array{blocked: bool, user_id?: int, phone_normalized?: string, connection_ids?: list<string>}
     */
    public function decisionForConnection(string $connectionId, string $participantJid): array
    {
        $normalized = ContactRepository::normalizePhone($participantJid);
        if ($normalized === null) {
            return ['blocked' => false];
        }

        $phones = PhoneIdentity::equivalents($normalized);
        $placeholders = implode(',', array_fill(0, count($phones), '?'));
        $statement = $this->pdo()->prepare(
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

        $ownerId = (int) $userId;

        return [
            'blocked' => true,
            'user_id' => $ownerId,
            'phone_normalized' => $normalized,
            'connection_ids' => $this->connectedConnectionIds($ownerId),
        ];
    }

    /**
     * @return list<string>
     */
    public function connectedConnectionIds(int $userId): array
    {
        $statement = $this->pdo()->prepare(
            'SELECT whatsapp_accounts.connection_id FROM whatsapp_accounts '
            . 'INNER JOIN clients ON clients.id = whatsapp_accounts.client_id '
            . "WHERE whatsapp_accounts.connection_status = 'connected' "
            . 'AND EXISTS (SELECT 1 FROM effective_client_access AS eca WHERE eca.client_id = clients.id AND eca.user_id = :user_id) '
            . 'ORDER BY whatsapp_accounts.created_at DESC'
        );
        $statement->execute(['user_id' => $userId]);

        $ids = [];
        foreach ($statement->fetchAll(PDO::FETCH_COLUMN) as $value) {
            if (is_string($value)) {
                $trimmed = trim($value);
                if ($trimmed !== '') {
                    $ids[] = $trimmed;
                }
            }
        }

        return array_values(array_unique($ids));
    }

    private function accountOwnerId(int $userId): int
    {
        $statement = $this->pdo()->prepare(
            'SELECT organizations.owner_user_id, organization_members.status '
            . 'FROM organization_members '
            . 'INNER JOIN organizations ON organizations.id = organization_members.organization_id '
            . 'WHERE organization_members.user_id = :user_id '
            . "ORDER BY CASE WHEN organization_members.status = 'active' THEN 0 ELSE 1 END, "
            . "CASE WHEN organization_members.role = 'owner' THEN 0 ELSE 1 END, organization_members.id ASC LIMIT 1"
        );
        $statement->execute(['user_id' => $userId]);
        $membership = $statement->fetch(PDO::FETCH_ASSOC);

        return is_array($membership) && $membership['status'] === 'active'
            ? (int) $membership['owner_user_id']
            : $userId;
    }

    /**
     * @return array{id: int, phone_normalized: string}|null
     */
    private function equivalentEntry(int $userId, string $phone): ?array
    {
        $phones = PhoneIdentity::equivalents($phone);
        $placeholders = implode(',', array_fill(0, count($phones), '?'));
        $statement = $this->pdo()->prepare(
            'SELECT id, phone_normalized FROM user_blacklist WHERE user_id = ? AND phone_normalized IN (' . $placeholders . ') '
            . 'ORDER BY CASE WHEN LENGTH(phone_normalized) = 13 THEN 0 ELSE 1 END, id ASC LIMIT 1'
        );
        $statement->execute([$userId, ...$phones]);
        $row = $statement->fetch(PDO::FETCH_ASSOC);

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

        if (mb_strlen($value, 'UTF-8') > $maximum || preg_match('/[\p{C}]/u', $value) === 1) {
            throw new LogicException($message);
        }

        return $value;
    }

    private function pdo(): PDO
    {
        return $this->db->connection()->getPdo();
    }
}
