<?php

declare(strict_types=1);

namespace App\Domain\Groups;

use Closure;
use Illuminate\Database\DatabaseManager;
use InvalidArgumentException;
use LogicException;
use PDO;

final class GroupRepository
{
    public function __construct(
        private readonly DatabaseManager $db,
    ) {
    }

    /**
     * @param list<array<string, mixed>> $entities
     */
    public function synchronizeAccount(int $accountId, int $userId, array $entities, ?Closure $onSynced = null): void
    {
        if (!$this->isAccountAccessible($accountId, $userId)) {
            throw new LogicException('Número do WhatsApp não encontrado.');
        }

        $this->db->connection()->transaction(function () use ($accountId, $entities, $onSynced): void {
            $pdo = $this->pdo();
            $seen = [];

            foreach ($entities as $entity) {
                $jid = is_string($entity['groupId'] ?? null) ? $entity['groupId'] : '';
                $entityType = in_array($entity['entityType'] ?? null, ['group', 'community'], true)
                    ? (string) $entity['entityType']
                    : 'group';
                $name = self::cleanText(
                    $entity['name'] ?? null,
                    120,
                    $entityType === 'community' ? 'Comunidade sem nome' : 'Grupo sem nome',
                );
                $description = self::cleanText($entity['description'] ?? null, 1000, '');
                $pictureUrl = self::pictureUrl($entity['pictureUrl'] ?? null);
                $inviteUrl = self::inviteUrl($entity['inviteUrl'] ?? null);
                $memberCount = filter_var(
                    $entity['memberCount'] ?? 0,
                    FILTER_VALIDATE_INT,
                    ['options' => ['min_range' => 0, 'max_range' => 65_535]],
                );

                if (preg_match('/^[0-9-]{8,96}@g\.us$/', $jid) !== 1 || $memberCount === false) {
                    continue;
                }

                $seen[] = $jid;
                $statement = $pdo->prepare(
                    'INSERT INTO whatsapp_group_catalog (whatsapp_account_id, group_jid, entity_type, group_name, group_description, picture_url, invite_url, member_count, availability_status, unavailable_since, last_access_error_code, last_synced_at) '
                    . "VALUES (:account_id, :jid, :entity_type, :name, :description, :picture_url, :invite_url, :member_count, 'active', NULL, NULL, CURRENT_TIMESTAMP) "
                    . 'ON CONFLICT(whatsapp_account_id, group_jid) DO UPDATE SET entity_type = excluded.entity_type, group_name = excluded.group_name, '
                    . 'group_description = excluded.group_description, picture_url = COALESCE(excluded.picture_url, whatsapp_group_catalog.picture_url), '
                    . 'invite_url = COALESCE(excluded.invite_url, whatsapp_group_catalog.invite_url), member_count = excluded.member_count, '
                    . "availability_status = 'active', unavailable_since = NULL, last_access_error_code = NULL, last_synced_at = CURRENT_TIMESTAMP, updated_at = CURRENT_TIMESTAMP"
                );
                $statement->execute([
                    'account_id' => $accountId,
                    'jid' => $jid,
                    'entity_type' => $entityType,
                    'name' => $name,
                    'description' => $description === '' ? null : $description,
                    'picture_url' => $pictureUrl,
                    'invite_url' => $inviteUrl,
                    'member_count' => (int) $memberCount,
                ]);
            }

            $seen = array_values(array_unique($seen));
            if ($seen === []) {
                $markStale = $pdo->prepare(
                    "UPDATE whatsapp_group_catalog SET availability_status = 'stale', unavailable_since = COALESCE(unavailable_since, CURRENT_TIMESTAMP), "
                    . "last_access_error_code = 'NOT_FOUND_DURING_SYNC' WHERE whatsapp_account_id = :account_id AND availability_status = 'active'"
                );
                $markStale->execute(['account_id' => $accountId]);
            } else {
                $placeholders = implode(',', array_fill(0, count($seen), '?'));
                $markStale = $pdo->prepare(
                    "UPDATE whatsapp_group_catalog SET availability_status = 'stale', unavailable_since = COALESCE(unavailable_since, CURRENT_TIMESTAMP), "
                    . "last_access_error_code = 'NOT_FOUND_DURING_SYNC' WHERE whatsapp_account_id = ? AND availability_status = 'active' AND group_jid NOT IN (" . $placeholders . ')'
                );
                $markStale->execute([$accountId, ...$seen]);
            }

            if ($onSynced !== null) {
                $onSynced();
            }
        });
    }

    /**
     * @param array{
     *     page?: int,
     *     per_page?: int,
     *     availability?: string,
     *     search?: string,
     *     status?: string,
     *     entity_type?: string,
     *     account_id?: ?int,
     *     campaign_id?: ?int,
     *     campaign?: string,
     *     sort?: string
     * } $filters
     * @return array{items: list<array<string, mixed>>, total: int, per_page: int, page: int}
     */
    public function paginateForClient(int $clientId, int $userId, array $filters): array
    {
        $page = max(1, (int) ($filters['page'] ?? 1));
        $perPage = max(1, min(48, (int) ($filters['per_page'] ?? 12)));
        $where = [
            'clients.id = :client_id',
            'EXISTS (SELECT 1 FROM effective_client_access AS eca WHERE eca.client_id = clients.id AND eca.user_id = :user_id)',
        ];
        $parameters = ['client_id' => $clientId, 'user_id' => $userId];

        $availability = (string) ($filters['availability'] ?? 'active');
        if ($availability === 'unavailable') {
            $where[] = "whatsapp_group_catalog.availability_status <> 'active'";
        } else {
            $where[] = "whatsapp_group_catalog.availability_status = 'active'";
        }

        $search = mb_substr(trim((string) ($filters['search'] ?? '')), 0, 120, 'UTF-8');
        if ($search !== '') {
            $likeEscape = " ESCAPE '\\'";
            $where[] = '(whatsapp_group_catalog.group_name LIKE :search' . $likeEscape
                . ' OR whatsapp_group_catalog.group_description LIKE :search' . $likeEscape
                . ' OR whatsapp_accounts.display_name LIKE :search' . $likeEscape
                . ' OR whatsapp_accounts.phone_number LIKE :search' . $likeEscape
                . ' OR campaigns.name LIKE :search' . $likeEscape . ')';
            // '%' and '_' typed by the user are literal text, never SQL wildcards.
            $literalSearch = str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $search);
            $parameters['search'] = '%' . $literalSearch . '%';
        }

        $status = (string) ($filters['status'] ?? '');
        if (in_array($status, ['connected', 'disconnected'], true)) {
            $where[] = $status === 'connected'
                ? "whatsapp_accounts.connection_status = 'connected'"
                : "whatsapp_accounts.connection_status <> 'connected'";
        }

        $entityType = (string) ($filters['entity_type'] ?? '');
        if (in_array($entityType, ['group', 'community'], true)) {
            $where[] = 'whatsapp_group_catalog.entity_type = :entity_type';
            $parameters['entity_type'] = $entityType;
        }

        $accountId = filter_var($filters['account_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if (is_int($accountId)) {
            $where[] = 'whatsapp_accounts.id = :filter_account_id';
            $parameters['filter_account_id'] = $accountId;
        }

        $campaignId = filter_var($filters['campaign_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if (is_int($campaignId)) {
            $where[] = 'campaigns.id = :filter_campaign_id';
            $parameters['filter_campaign_id'] = $campaignId;
        } elseif (($filters['campaign'] ?? '') === 'none') {
            $where[] = 'campaigns.id IS NULL';
        }

        $order = match ((string) ($filters['sort'] ?? 'name')) {
            'members' => 'listed_groups.member_count DESC, listed_groups.group_name ASC',
            'recent' => 'listed_groups.last_synced_at DESC, listed_groups.group_name ASC',
            'number' => 'listed_groups.account_name ASC, listed_groups.group_name ASC',
            default => 'listed_groups.group_name ASC',
        };

        $from = ' FROM whatsapp_group_catalog '
            . 'INNER JOIN whatsapp_accounts ON whatsapp_accounts.id = whatsapp_group_catalog.whatsapp_account_id '
            . 'INNER JOIN clients ON clients.id = whatsapp_accounts.client_id '
            . "LEFT JOIN campaign_group_instances ON whatsapp_group_catalog.entity_type = 'group' AND campaign_group_instances.group_jid = whatsapp_group_catalog.group_jid "
            . "AND campaign_group_instances.status IN ('creating','active','full') "
            . "LEFT JOIN campaign_community_instances ON whatsapp_group_catalog.entity_type = 'community' AND campaign_community_instances.community_jid = whatsapp_group_catalog.group_jid "
            . "AND campaign_community_instances.status IN ('creating','active','full') "
            . 'LEFT JOIN campaign_engagement_community_aggregates ON campaign_engagement_community_aggregates.campaign_id = campaign_community_instances.campaign_id '
            . 'AND campaign_engagement_community_aggregates.community_instance_id = campaign_community_instances.id '
            . 'LEFT JOIN campaigns ON campaigns.id = COALESCE(campaign_group_instances.campaign_id, campaign_community_instances.campaign_id) AND campaigns.client_id = clients.id ';

        $whereSql = implode(' AND ', $where);
        // The catalog is stored per WhatsApp account, while the hub displays each JID once.
        // Filters run before ranking so explicit number/status filters remain accurate.
        $listedGroups = ' FROM (SELECT whatsapp_group_catalog.*, whatsapp_accounts.connection_id, '
            . 'whatsapp_accounts.display_name AS account_name, whatsapp_accounts.phone_number AS account_phone, '
            . 'whatsapp_accounts.connection_status, campaigns.id AS campaign_id, campaigns.name AS campaign_name, '
            . 'campaign_engagement_community_aggregates.average_score AS engagement_score, '
            . 'campaign_engagement_community_aggregates.participant_count AS engagement_participant_count, '
            . 'ROW_NUMBER() OVER (PARTITION BY whatsapp_group_catalog.group_jid '
            . "ORDER BY CASE WHEN whatsapp_accounts.connection_status = 'connected' THEN 0 ELSE 1 END, "
            . 'whatsapp_group_catalog.last_synced_at DESC, whatsapp_group_catalog.id ASC) AS group_rank '
            . $from . 'WHERE ' . $whereSql . ') AS listed_groups WHERE listed_groups.group_rank = 1';

        $pdo = $this->pdo();
        $count = $pdo->prepare('SELECT COUNT(*)' . $listedGroups);
        $count->execute($parameters);
        $total = (int) $count->fetchColumn();

        $page = min($page, max(1, (int) ceil($total / $perPage)));
        $offset = ($page - 1) * $perPage;
        $statement = $pdo->prepare(
            'SELECT listed_groups.*' . $listedGroups . ' ORDER BY ' . $order . ', listed_groups.id ASC LIMIT ' . $perPage . ' OFFSET ' . $offset
        );
        $statement->execute($parameters);

        /** @var list<array<string, mixed>> $rows */
        $rows = array_values($statement->fetchAll(PDO::FETCH_ASSOC));
        $items = array_map(self::normalizeConnectionRow(...), $rows);

        return [
            'items' => $items,
            'total' => $total,
            'per_page' => $perPage,
            'page' => $page,
        ];
    }

    /**
     * @return array{accounts: list<array<string, mixed>>, campaigns: list<array<string, mixed>>}
     */
    public function filterOptions(int $clientId, int $userId): array
    {
        $pdo = $this->pdo();
        $accountsQuery = $pdo->prepare(
            'SELECT whatsapp_accounts.*, clients.name AS client_name FROM whatsapp_accounts '
            . 'INNER JOIN clients ON clients.id = whatsapp_accounts.client_id '
            . 'WHERE whatsapp_accounts.client_id = :client_id '
            . 'AND EXISTS (SELECT 1 FROM effective_client_access AS eca WHERE eca.client_id = clients.id AND eca.user_id = :user_id) '
            . 'ORDER BY whatsapp_accounts.created_at DESC'
        );
        $accountsQuery->execute(['client_id' => $clientId, 'user_id' => $userId]);
        /** @var list<array<string, mixed>> $accountRows */
        $accountRows = array_values($accountsQuery->fetchAll(PDO::FETCH_ASSOC));

        $campaignsQuery = $pdo->prepare(
            'SELECT campaigns.id, campaigns.name FROM campaigns '
            . 'INNER JOIN clients ON clients.id = campaigns.client_id '
            . 'WHERE campaigns.client_id = :client_id '
            . 'AND EXISTS (SELECT 1 FROM effective_client_access AS eca WHERE eca.client_id = clients.id AND eca.user_id = :user_id) '
            . 'ORDER BY campaigns.name ASC'
        );
        $campaignsQuery->execute(['client_id' => $clientId, 'user_id' => $userId]);
        /** @var list<array<string, mixed>> $campaignRows */
        $campaignRows = array_values($campaignsQuery->fetchAll(PDO::FETCH_ASSOC));

        return [
            'accounts' => array_map(self::normalizeConnectionRow(...), $accountRows),
            'campaigns' => $campaignRows,
        ];
    }

    public function lastSynchronizedAtForClient(int $clientId, int $userId): ?string
    {
        $statement = $this->pdo()->prepare(
            'SELECT MAX(whatsapp_group_catalog.last_synced_at) FROM whatsapp_group_catalog '
            . 'INNER JOIN whatsapp_accounts ON whatsapp_accounts.id = whatsapp_group_catalog.whatsapp_account_id '
            . 'INNER JOIN clients ON clients.id = whatsapp_accounts.client_id '
            . 'WHERE clients.id = :client_id AND EXISTS '
            . '(SELECT 1 FROM effective_client_access AS eca WHERE eca.client_id = clients.id AND eca.user_id = :user_id)'
        );
        $statement->execute(['client_id' => $clientId, 'user_id' => $userId]);
        $value = $statement->fetchColumn();

        return is_string($value) && $value !== '' ? $value : null;
    }

    public function lastSynchronizedAtForAccount(int $accountId, int $userId): ?string
    {
        $statement = $this->pdo()->prepare(
            'SELECT MAX(whatsapp_group_catalog.last_synced_at) FROM whatsapp_group_catalog '
            . 'INNER JOIN whatsapp_accounts ON whatsapp_accounts.id = whatsapp_group_catalog.whatsapp_account_id '
            . 'INNER JOIN clients ON clients.id = whatsapp_accounts.client_id '
            . 'WHERE whatsapp_accounts.id = :account_id AND EXISTS '
            . '(SELECT 1 FROM effective_client_access AS eca WHERE eca.client_id = clients.id AND eca.user_id = :user_id)'
        );
        $statement->execute(['account_id' => $accountId, 'user_id' => $userId]);
        $value = $statement->fetchColumn();

        return is_string($value) && $value !== '' ? $value : null;
    }

    /**
     * @return array<string, mixed>|false
     */
    public function findOwned(int $groupId, int $clientId, int $userId): array|false
    {
        $statement = $this->pdo()->prepare(
            'SELECT whatsapp_group_catalog.*, whatsapp_accounts.connection_id, whatsapp_accounts.display_name AS account_name, '
            . 'whatsapp_accounts.phone_number AS account_phone, whatsapp_accounts.connection_status, campaigns.id AS campaign_id, campaigns.name AS campaign_name '
            . 'FROM whatsapp_group_catalog INNER JOIN whatsapp_accounts ON whatsapp_accounts.id = whatsapp_group_catalog.whatsapp_account_id '
            . 'INNER JOIN clients ON clients.id = whatsapp_accounts.client_id '
            . "LEFT JOIN campaign_group_instances ON whatsapp_group_catalog.entity_type = 'group' AND campaign_group_instances.group_jid = whatsapp_group_catalog.group_jid "
            . "LEFT JOIN campaign_community_instances ON whatsapp_group_catalog.entity_type = 'community' AND campaign_community_instances.community_jid = whatsapp_group_catalog.group_jid "
            . 'LEFT JOIN campaigns ON campaigns.id = COALESCE(campaign_group_instances.campaign_id, campaign_community_instances.campaign_id) AND campaigns.client_id = clients.id '
            . 'WHERE whatsapp_group_catalog.id = :id AND clients.id = :client_id '
            . 'AND EXISTS (SELECT 1 FROM effective_client_access AS eca WHERE eca.client_id = clients.id AND eca.user_id = :user_id) LIMIT 1'
        );
        $statement->execute(['id' => $groupId, 'client_id' => $clientId, 'user_id' => $userId]);
        $row = $statement->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? self::normalizeConnectionRow($row) : false;
    }

    public function updateSnapshot(
        int $groupId,
        int $clientId,
        int $userId,
        string $name,
        string $description,
        ?string $pictureUrl = null,
    ): void {
        if (!$this->findOwned($groupId, $clientId, $userId)) {
            throw new LogicException('Grupo não encontrado.');
        }

        $cleanDescription = self::cleanText($description, 1000, '');
        $statement = $this->pdo()->prepare(
            'UPDATE whatsapp_group_catalog SET group_name = :name, group_description = :description, '
            . 'picture_url = COALESCE(:picture_url, picture_url), last_synced_at = CURRENT_TIMESTAMP WHERE id = :id'
        );
        $statement->execute([
            'id' => $groupId,
            'name' => self::cleanText($name, 120, 'Grupo sem nome'),
            'description' => $cleanDescription !== '' ? $cleanDescription : null,
            'picture_url' => self::pictureUrl($pictureUrl),
        ]);
    }

    public function updatePhotoSnapshot(int $groupId, int $clientId, int $userId, string $pictureUrl): void
    {
        if (!$this->findOwned($groupId, $clientId, $userId)) {
            throw new LogicException('Grupo não encontrado.');
        }

        $url = self::pictureUrl($pictureUrl);
        if ($url === null) {
            throw new InvalidArgumentException('Foto retornada pelo WhatsApp inválida.');
        }

        $this->pdo()->prepare(
            'UPDATE whatsapp_group_catalog SET picture_url = :url, last_synced_at = CURRENT_TIMESTAMP WHERE id = :id'
        )->execute([
            'url' => $url,
            'id' => $groupId,
        ]);
    }

    public function updateInviteSnapshot(int $groupId, int $clientId, int $userId, string $inviteUrl): void
    {
        if (!$this->findOwned($groupId, $clientId, $userId)) {
            throw new LogicException('Grupo não encontrado.');
        }

        $safeInviteUrl = self::inviteUrl($inviteUrl);
        if ($safeInviteUrl === null) {
            throw new LogicException('O WhatsApp não retornou um convite válido.');
        }

        $statement = $this->pdo()->prepare(
            'UPDATE whatsapp_group_catalog SET invite_url = :invite_url, updated_at = CURRENT_TIMESTAMP WHERE id = :id'
        );
        $statement->execute([
            'id' => $groupId,
            'invite_url' => $safeInviteUrl,
        ]);
    }

    public function markUnavailable(
        int $groupId,
        int $clientId,
        int $userId,
        string $status = 'inaccessible',
        ?string $errorCode = null,
    ): void {
        if (!in_array($status, ['stale', 'inaccessible', 'removed', 'unknown'], true)) {
            throw new InvalidArgumentException('Estado de disponibilidade inválido.');
        }

        if (!$this->findOwned($groupId, $clientId, $userId)) {
            throw new LogicException('Grupo não encontrado.');
        }

        $statement = $this->pdo()->prepare(
            'UPDATE whatsapp_group_catalog SET availability_status = :status, '
            . 'unavailable_since = COALESCE(unavailable_since, CURRENT_TIMESTAMP), '
            . 'last_access_error_code = :error_code, updated_at = CURRENT_TIMESTAMP WHERE id = :id'
        );
        $statement->execute([
            'id' => $groupId,
            'status' => $status,
            'error_code' => $errorCode === null ? null : mb_substr($errorCode, 0, 64, 'UTF-8'),
        ]);
    }

    public function removeAfterLeave(int $groupId, int $clientId, int $userId): void
    {
        $group = $this->findOwned($groupId, $clientId, $userId);
        if (!is_array($group)) {
            throw new LogicException('Grupo não encontrado.');
        }

        $this->db->connection()->transaction(function () use ($group, $groupId, $clientId, $userId): void {
            $pdo = $this->pdo();
            $instanceTable = ($group['entity_type'] ?? 'group') === 'community'
                ? 'campaign_community_instances'
                : 'campaign_group_instances';
            $jidColumn = $instanceTable === 'campaign_community_instances' ? 'community_jid' : 'group_jid';

            $unlink = $pdo->prepare(
                'DELETE FROM ' . $instanceTable . ' WHERE ' . $jidColumn . ' = :jid AND campaign_id IN '
                . '(SELECT campaigns.id FROM campaigns INNER JOIN clients ON clients.id = campaigns.client_id '
                . 'WHERE clients.id = :client_id AND EXISTS '
                . '(SELECT 1 FROM effective_client_access AS eca WHERE eca.client_id = clients.id AND eca.user_id = :user_id))'
            );
            $unlink->execute([
                'jid' => (string) $group['group_jid'],
                'client_id' => $clientId,
                'user_id' => $userId,
            ]);

            $preserve = $pdo->prepare(
                "UPDATE whatsapp_group_catalog SET availability_status = 'removed', "
                . "unavailable_since = COALESCE(unavailable_since, CURRENT_TIMESTAMP), "
                . "last_access_error_code = 'LEFT_BY_USER', "
                . 'updated_at = CURRENT_TIMESTAMP WHERE id = :id AND whatsapp_account_id = :account_id'
            );
            $preserve->execute([
                'id' => $groupId,
                'account_id' => (int) $group['whatsapp_account_id'],
            ]);
        });
    }

    private function isAccountAccessible(int $accountId, int $userId): bool
    {
        $statement = $this->pdo()->prepare(
            'SELECT 1 FROM whatsapp_accounts '
            . 'INNER JOIN clients ON clients.id = whatsapp_accounts.client_id '
            . 'WHERE whatsapp_accounts.id = :account_id '
            . 'AND EXISTS (SELECT 1 FROM effective_client_access AS eca WHERE eca.client_id = clients.id AND eca.user_id = :user_id) '
            . 'LIMIT 1'
        );
        $statement->execute(['account_id' => $accountId, 'user_id' => $userId]);

        return $statement->fetchColumn() !== false;
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private static function normalizeConnectionRow(array $row): array
    {
        if (is_string($row['connection_id'] ?? null)) {
            $row['connection_id'] = trim($row['connection_id']);
        }

        return $row;
    }

    private static function cleanText(mixed $value, int $maximum, string $fallback): string
    {
        $value = trim(preg_replace('/\s+/u', ' ', is_string($value) ? $value : '') ?? '');
        if ($value === '' || mb_strlen($value, 'UTF-8') > $maximum || preg_match('/[\p{C}]/u', $value) === 1) {
            return $value === '' ? $fallback : mb_substr(preg_replace('/[\p{C}]/u', '', $value) ?? '', 0, $maximum, 'UTF-8');
        }

        return $value;
    }

    private static function pictureUrl(mixed $value): ?string
    {
        if (
            !is_string($value)
            || $value === ''
            || strlen($value) > 2048
            || !str_starts_with($value, 'https://')
            || filter_var($value, FILTER_VALIDATE_URL) === false
        ) {
            return null;
        }

        $host = strtolower((string) parse_url($value, PHP_URL_HOST));

        return ($host === 'whatsapp.net' || str_ends_with($host, '.whatsapp.net')) ? $value : null;
    }

    private static function inviteUrl(mixed $value): ?string
    {
        if (
            !is_string($value)
            || strlen($value) > 2048
            || preg_match('#^https://chat\.whatsapp\.com/[A-Za-z0-9_-]{8,64}$#D', $value) !== 1
        ) {
            return null;
        }

        return $value;
    }

    private function pdo(): PDO
    {
        return $this->db->connection()->getPdo();
    }
}
