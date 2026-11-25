<?php

declare(strict_types=1);

namespace App\Domain\Contacts;

use App\Domain\Phone\PhoneIdentity;
use Closure;
use DateTimeImmutable;
use DateTimeZone;
use DomainException;
use Illuminate\Database\DatabaseManager;
use InvalidArgumentException;
use LogicException;
use PDO;

/**
 * Client-scoped contact library.
 *
 * Normalized phone identity deduplicates contacts per client workspace, while
 * campaigns and communities retain historical name snapshots even after the
 * originating campaign or community instance is removed.
 */
final class ContactRepository
{
    public function __construct(
        private readonly DatabaseManager $db,
    ) {
    }

    public static function normalizePhone(string $value): ?string
    {
        return PhoneIdentity::normalize($value);
    }

    public static function displayPhone(string $normalized): string
    {
        if (str_starts_with($normalized, '55') && strlen($normalized) === 13) {
            return sprintf('+55 %s %s-%s', substr($normalized, 2, 2), substr($normalized, 4, 5), substr($normalized, 9, 4));
        }

        if (str_starts_with($normalized, '55') && strlen($normalized) === 12) {
            return sprintf('+55 %s %s-%s', substr($normalized, 2, 2), substr($normalized, 4, 4), substr($normalized, 8, 4));
        }

        return '+' . $normalized;
    }

    /**
     * @return array{count: int, automatic_capture: bool, monitor_mode: string, last_sync_at: ?string, automatic_tag_id: ?int}
     */
    public function summaryForCampaign(int $campaignId, int $userId): array
    {
        $statement = $this->pdo()->prepare(
            'SELECT COUNT(DISTINCT contact_campaigns.contact_id) AS contact_count, '
            . 'COALESCE(campaign_contact_settings.automatic_capture, FALSE) AS automatic_capture, '
            . "COALESCE(campaign_contact_settings.monitor_mode, 'all') AS monitor_mode, "
            . 'campaign_contact_settings.last_sync_at, campaign_contact_settings.automatic_tag_id '
            . 'FROM campaigns INNER JOIN clients ON clients.id = campaigns.client_id '
            . 'LEFT JOIN contact_campaigns ON contact_campaigns.campaign_id = campaigns.id '
            . 'LEFT JOIN campaign_contact_settings ON campaign_contact_settings.campaign_id = campaigns.id '
            . 'WHERE campaigns.id = :campaign_id AND EXISTS (SELECT 1 FROM effective_client_access AS eca WHERE eca.client_id = clients.id AND eca.user_id = :user_id) '
            . 'GROUP BY campaigns.id, campaign_contact_settings.automatic_capture, campaign_contact_settings.monitor_mode, campaign_contact_settings.last_sync_at, campaign_contact_settings.automatic_tag_id'
        );
        $statement->execute(['campaign_id' => $campaignId, 'user_id' => $userId]);
        $row = $statement->fetch(PDO::FETCH_ASSOC);

        return [
            'count' => is_array($row) ? (int) $row['contact_count'] : 0,
            'automatic_capture' => is_array($row) && filter_var($row['automatic_capture'], FILTER_VALIDATE_BOOLEAN),
            'monitor_mode' => is_array($row) && $row['monitor_mode'] === 'selected' ? 'selected' : 'all',
            'last_sync_at' => is_array($row) && is_string($row['last_sync_at'] ?? null) ? $row['last_sync_at'] : null,
            'automatic_tag_id' => is_array($row) && $row['automatic_tag_id'] !== null ? (int) $row['automatic_tag_id'] : null,
        ];
    }

    /**
     * @return array{automatic_capture: bool, monitor_mode: string, automatic_tag_id: ?int, monitored_community_ids: list<int>, revision: string}
     */
    public function captureConfiguration(int $campaignId, int $userId): array
    {
        $summary = $this->summaryForCampaign($campaignId, $userId);
        $monitored = $this->monitoredCommunityIds($campaignId);
        sort($monitored, SORT_NUMERIC);
        $configuration = [
            'automatic_capture' => $summary['automatic_capture'],
            'monitor_mode' => $summary['monitor_mode'],
            'automatic_tag_id' => $summary['automatic_tag_id'],
            'monitored_community_ids' => $monitored,
        ];

        return [
            ...$configuration,
            'revision' => hash('sha256', json_encode($configuration, JSON_THROW_ON_ERROR)),
        ];
    }

    /**
     * @return list<array{id: int, name: string}>
     */
    public function tagsForClient(int $clientId, int $userId): array
    {
        $statement = $this->pdo()->prepare(
            'SELECT contact_tags.id, contact_tags.name FROM contact_tags '
            . 'INNER JOIN clients ON clients.id = contact_tags.client_id '
            . 'WHERE contact_tags.client_id = :client_id AND EXISTS (SELECT 1 FROM effective_client_access AS eca WHERE eca.client_id = clients.id AND eca.user_id = :user_id) '
            . 'ORDER BY contact_tags.name ASC'
        );
        $statement->execute(['client_id' => $clientId, 'user_id' => $userId]);

        $tags = [];
        foreach ($statement->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $tags[] = [
                'id' => (int) $row['id'],
                'name' => (string) $row['name'],
            ];
        }

        return $tags;
    }

    /**
     * One bounded read for a page; never exposes assignments from another client.
     *
     * @param array<int, mixed> $contactIds
     * @return array<int, list<array{id: int, name: string}>>
     */
    public function tagsForContactPage(int $clientId, int $userId, array $contactIds): array
    {
        if ($contactIds === []) {
            return [];
        }

        if (count($contactIds) > 100 || array_filter($contactIds, static fn (mixed $id): bool => !is_int($id) || $id < 1) !== []) {
            throw new InvalidArgumentException((string) __('contacts.errors.page_invalid'));
        }

        /** @var list<int> $validIds */
        $validIds = array_values($contactIds);
        $query = $this->pdo()->prepare(
            'SELECT a.contact_id, t.id, t.name FROM contact_tag_assignments a '
            . 'JOIN contacts c ON c.id = a.contact_id JOIN contact_tags t ON t.id = a.tag_id '
            . 'WHERE c.client_id = ? AND t.client_id = c.client_id AND c.id IN ('
            . implode(',', array_fill(0, count($validIds), '?')) . ') '
            . 'AND EXISTS (SELECT 1 FROM effective_client_access eca WHERE eca.client_id = c.client_id AND eca.user_id = ?) '
            . 'ORDER BY a.contact_id, t.name, t.id'
        );
        $query->execute([$clientId, ...$validIds, $userId]);

        $result = [];
        foreach ($query->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $result[(int) $row['contact_id']][] = [
                'id' => (int) $row['id'],
                'name' => (string) $row['name'],
            ];
        }

        return $result;
    }

    public function createTag(int $clientId, int $userId, string $name): int
    {
        $name = trim(preg_replace('/\s+/u', ' ', $name) ?? '');
        if (self::stringLength($name) < 1 || self::stringLength($name) > 60 || preg_match('/[\p{C}]/u', $name) === 1) {
            throw new LogicException((string) __('contacts.errors.tag_name_too_long'));
        }

        $ownership = $this->pdo()->prepare('SELECT 1 FROM effective_client_access WHERE client_id = :client_id AND user_id = :user_id');
        $ownership->execute(['client_id' => $clientId, 'user_id' => $userId]);
        if ($ownership->fetchColumn() === false) {
            throw new LogicException((string) __('contacts.errors.client_not_found'));
        }

        $statement = $this->pdo()->prepare(
            $this->isPostgreSql()
                ? 'INSERT INTO contact_tags (client_id, name) VALUES (:client_id, :name) ON CONFLICT (client_id, name) DO NOTHING'
                : 'INSERT OR IGNORE INTO contact_tags (client_id, name) VALUES (:client_id, :name)'
        );
        $statement->execute(['client_id' => $clientId, 'name' => $name]);

        $lookup = $this->pdo()->prepare('SELECT id FROM contact_tags WHERE client_id = :client_id AND name = :name');
        $lookup->execute(['client_id' => $clientId, 'name' => $name]);

        return (int) $lookup->fetchColumn();
    }

    /**
     * @param list<int> $communityIds
     */
    public function saveCampaignConfiguration(
        int $campaignId,
        int $userId,
        bool $enabled,
        string $mode,
        ?int $tagId,
        array $communityIds,
    ): void {
        $campaign = $this->campaignForUser($campaignId, $userId);
        if ($campaign === null) {
            throw new LogicException('Campanha não encontrada.');
        }

        $clientId = (int) $campaign['client_id'];
        $mode = $mode === 'selected' ? 'selected' : 'all';
        if ($tagId !== null && !$this->tagOwnedByClient($tagId, $clientId, $userId)) {
            throw new LogicException('A tag selecionada não pertence a este cliente.');
        }

        $communityIds = array_values(array_unique(array_filter(
            array_map('intval', $communityIds),
            static fn (int $id): bool => $id > 0
        )));
        if ($mode === 'selected' && $communityIds === []) {
            throw new LogicException('Selecione ao menos uma Comunidade para monitorar.');
        }

        $pdo = $this->pdo();
        if ($communityIds !== []) {
            $placeholders = implode(',', array_fill(0, count($communityIds), '?'));
            $statement = $pdo->prepare(
                "SELECT id FROM campaign_community_instances WHERE campaign_id = ? AND status IN ('active', 'full') AND id IN (" . $placeholders . ')'
            );
            $statement->execute([$campaignId, ...$communityIds]);
            $ownedIds = array_map('intval', $statement->fetchAll(PDO::FETCH_COLUMN));
            if (count($ownedIds) !== count($communityIds)) {
                throw new LogicException('Uma das Comunidades selecionadas não pertence à campanha.');
            }
        }

        $this->db->connection()->transaction(function () use ($pdo, $campaignId, $enabled, $mode, $tagId, $communityIds): void {
            $save = $pdo->prepare(
                'INSERT INTO campaign_contact_settings (campaign_id, automatic_capture, monitor_mode, automatic_tag_id) '
                . 'VALUES (:campaign_id, :enabled, :mode, :tag_id) ON CONFLICT(campaign_id) DO UPDATE SET '
                . 'automatic_capture = excluded.automatic_capture, monitor_mode = excluded.monitor_mode, '
                . 'automatic_tag_id = excluded.automatic_tag_id, updated_at = CURRENT_TIMESTAMP'
            );
            $save->bindValue(':campaign_id', $campaignId, PDO::PARAM_INT);
            if ($this->isPostgreSql()) {
                $save->bindValue(':enabled', $enabled, PDO::PARAM_BOOL);
            } else {
                $save->bindValue(':enabled', $enabled ? 1 : 0, PDO::PARAM_INT);
            }
            $save->bindValue(':mode', $mode, PDO::PARAM_STR);
            if ($tagId === null) {
                $save->bindValue(':tag_id', null, PDO::PARAM_NULL);
            } else {
                $save->bindValue(':tag_id', $tagId, PDO::PARAM_INT);
            }
            $save->execute();

            $pdo->prepare('DELETE FROM campaign_contact_monitors WHERE campaign_id = :campaign_id')
                ->execute(['campaign_id' => $campaignId]);

            if ($mode === 'selected') {
                $insert = $pdo->prepare(
                    'INSERT INTO campaign_contact_monitors (campaign_id, community_instance_id) VALUES (:campaign_id, :community_id)'
                );
                foreach ($communityIds as $communityId) {
                    $insert->execute(['campaign_id' => $campaignId, 'community_id' => $communityId]);
                }
            }
        });
    }

    /**
     * @return list<int>
     */
    public function monitoredCommunityIds(int $campaignId): array
    {
        $statement = $this->pdo()->prepare('SELECT community_instance_id FROM campaign_contact_monitors WHERE campaign_id = :campaign_id');
        $statement->execute(['campaign_id' => $campaignId]);

        return array_map('intval', $statement->fetchAll(PDO::FETCH_COLUMN));
    }

    /**
     * @param array<string, mixed> $campaign
     * @param list<array<string, mixed>> $communityMembers
     * @return array{found: int, new: int, updated: int, skipped: int}
     */
    public function synchronizeCampaign(
        array $campaign,
        array $communityMembers,
        ?int $tagId,
        ?Closure $firstSeen = null,
        bool $recordSyncTime = true,
    ): array {
        $campaignId = (int) $campaign['id'];
        $clientId = (int) $campaign['client_id'];
        $userId = (int) $campaign['user_id'];
        if ($tagId !== null && !$this->tagOwnedByClient($tagId, $clientId, $userId)) {
            throw new LogicException('A tag selecionada não pertence a este cliente.');
        }

        $pdo = $this->pdo();

        /** @var array{found: int, new: int, updated: int, skipped: int} $result */
        $result = $this->db->connection()->transaction(function () use (
            $pdo,
            $campaign,
            $campaignId,
            $clientId,
            $communityMembers,
            $tagId,
            $firstSeen,
            $recordSyncTime,
        ): array {
            $stats = ['found' => 0, 'new' => 0, 'updated' => 0, 'skipped' => 0];
            $seenPhones = [];

            foreach ($communityMembers as $source) {
                $community = is_array($source['community'] ?? null) ? $source['community'] : null;
                $members = is_array($source['members'] ?? null) ? $source['members'] : [];
                if (!is_array($community) || (int) ($community['campaign_id'] ?? 0) !== $campaignId) {
                    continue;
                }

                foreach ($members as $member) {
                    $stats['found']++;
                    $phone = self::normalizePhone(is_array($member) ? (string) ($member['phone'] ?? '') : '');
                    if ($phone === null) {
                        $stats['skipped']++;
                        continue;
                    }

                    $name = self::validName(is_array($member) ? ($member['name'] ?? null) : null, $phone);
                    $identityKey = PhoneIdentity::deduplicationKey($phone) ?? $phone;
                    $wasExisting = isset($seenPhones[$identityKey]) || $this->contactExists($clientId, $phone);
                    $contactId = $this->upsertContact($clientId, $phone, $name);
                    $this->linkCampaign($contactId, $campaignId, (string) $campaign['name']);
                    $this->linkCommunity($contactId, (int) $community['id'], (string) $community['community_name']);
                    if ($tagId !== null) {
                        $this->assignTag($contactId, $tagId);
                    }

                    if ($firstSeen !== null ? (bool) $firstSeen($identityKey) : !isset($seenPhones[$identityKey])) {
                        $stats[$wasExisting ? 'updated' : 'new']++;
                        $seenPhones[$identityKey] = true;
                    }
                }
            }

            if ($recordSyncTime) {
                $sync = $pdo->prepare(
                    'INSERT INTO campaign_contact_settings (campaign_id, last_sync_at) VALUES (:campaign_id, CURRENT_TIMESTAMP) '
                    . 'ON CONFLICT(campaign_id) DO UPDATE SET last_sync_at = CURRENT_TIMESTAMP, updated_at = CURRENT_TIMESTAMP'
                );
                $sync->execute(['campaign_id' => $campaignId]);
            }

            return $stats;
        });

        return $result;
    }

    public function captureAutomaticMember(string $connectionId, string $communityJid, string $participantJid): void
    {
        $phone = self::normalizePhone($participantJid);
        if ($phone === null || !str_ends_with($participantJid, '@s.whatsapp.net')) {
            return;
        }

        $pdo = $this->pdo();
        $statement = $pdo->prepare(
            'SELECT campaigns.*, clients.user_id, campaign_community_instances.id AS source_community_id, '
            . 'campaign_community_instances.community_name, campaign_contact_settings.automatic_tag_id, campaign_contact_settings.monitor_mode '
            . 'FROM campaign_community_instances INNER JOIN campaigns ON campaigns.id = campaign_community_instances.campaign_id '
            . 'INNER JOIN clients ON clients.id = campaigns.client_id '
            . 'INNER JOIN whatsapp_accounts ON whatsapp_accounts.id = campaigns.whatsapp_account_id '
            . 'INNER JOIN campaign_contact_settings ON campaign_contact_settings.campaign_id = campaigns.id AND campaign_contact_settings.automatic_capture = TRUE '
            . 'WHERE whatsapp_accounts.connection_id = :connection_id AND campaign_community_instances.community_jid = :community_jid LIMIT 1'
        );
        $statement->execute(['connection_id' => $connectionId, 'community_jid' => $communityJid]);
        $source = $statement->fetch(PDO::FETCH_ASSOC);
        if (!is_array($source)) {
            return;
        }

        if ((string) $source['monitor_mode'] === 'selected') {
            $monitor = $pdo->prepare(
                'SELECT 1 FROM campaign_contact_monitors WHERE campaign_id = :campaign_id AND community_instance_id = :community_id'
            );
            $monitor->execute([
                'campaign_id' => (int) $source['id'],
                'community_id' => (int) $source['source_community_id'],
            ]);
            if ($monitor->fetchColumn() === false) {
                return;
            }
        }

        $community = [
            'id' => (int) $source['source_community_id'],
            'campaign_id' => (int) $source['id'],
            'community_name' => (string) $source['community_name'],
        ];

        $this->synchronizeCampaign(
            $source,
            [['community' => $community, 'members' => [['phone' => $phone, 'name' => null]]]],
            $source['automatic_tag_id'] !== null ? (int) $source['automatic_tag_id'] : null,
        );
    }

    public function updateNameFromConnector(string $connectionId, string $participantJid, string $name): int
    {
        $phone = self::normalizePhone($participantJid);
        $validName = $phone !== null ? self::validName($name, $phone) : null;
        if ($phone === null || $validName === null || !str_ends_with($participantJid, '@s.whatsapp.net')) {
            return 0;
        }

        $phones = PhoneIdentity::equivalents($phone);
        $placeholders = implode(',', array_fill(0, count($phones), '?'));
        $statement = $this->pdo()->prepare(
            'UPDATE contacts SET name = ?, updated_at = CURRENT_TIMESTAMP WHERE phone_normalized IN (' . $placeholders . ') '
            . 'AND client_id IN (SELECT client_id FROM whatsapp_accounts WHERE connection_id = ?)'
        );
        $statement->execute([$validName, ...$phones, $connectionId]);

        return $statement->rowCount();
    }

    public function updateNameForClient(int $contactId, int $clientId, int $userId, string $name): bool
    {
        $lookup = $this->pdo()->prepare(
            'SELECT contacts.phone_normalized FROM contacts INNER JOIN clients ON clients.id = contacts.client_id '
            . 'WHERE contacts.id = :contact_id AND contacts.client_id = :client_id '
            . 'AND EXISTS (SELECT 1 FROM effective_client_access AS eca WHERE eca.client_id = clients.id AND eca.user_id = :user_id)'
        );
        $lookup->execute(['contact_id' => $contactId, 'client_id' => $clientId, 'user_id' => $userId]);
        $phone = $lookup->fetchColumn();
        if (!is_string($phone)) {
            return false;
        }

        $validName = self::validName($name, $phone);
        if ($validName === null) {
            throw new LogicException((string) __('contacts.errors.name_invalid'));
        }

        $update = $this->pdo()->prepare(
            'UPDATE contacts SET name = :name, updated_at = CURRENT_TIMESTAMP WHERE id = :contact_id AND client_id = :client_id'
        );
        $update->execute(['name' => $validName, 'contact_id' => $contactId, 'client_id' => $clientId]);

        return true;
    }

    /**
     * Conditional update for external integrations so concurrent panel edits are never overwritten.
     */
    public function updateNameForClientIfCurrent(
        int $contactId,
        int $clientId,
        int $userId,
        string $expectedName,
        string $name,
    ): bool {
        $lookup = $this->pdo()->prepare(
            'SELECT contacts.phone_normalized, contacts.name FROM contacts '
            . 'WHERE contacts.id = :contact_id AND contacts.client_id = :client_id '
            . 'AND EXISTS (SELECT 1 FROM effective_client_access AS eca WHERE eca.client_id = contacts.client_id AND eca.user_id = :user_id)'
        );
        $lookup->execute(['contact_id' => $contactId, 'client_id' => $clientId, 'user_id' => $userId]);
        $contact = $lookup->fetch(PDO::FETCH_ASSOC);
        if (!is_array($contact)) {
            throw new DomainException((string) __('contacts.errors.contact_not_authorized'));
        }

        $validName = self::validName($name, (string) $contact['phone_normalized']);
        if ($validName === null) {
            throw new InvalidArgumentException((string) __('contacts.errors.name_invalid'));
        }

        if ((string) ($contact['name'] ?? '') !== $expectedName) {
            throw new DomainException((string) __('contacts.errors.contact_changed'));
        }

        if ($validName === $expectedName) {
            return false;
        }

        $update = $this->pdo()->prepare(
            'UPDATE contacts SET name = :name, updated_at = CURRENT_TIMESTAMP '
            . "WHERE id = :contact_id AND client_id = :client_id AND COALESCE(name, '') = :expected_name "
            . 'AND EXISTS (SELECT 1 FROM effective_client_access AS eca WHERE eca.client_id = contacts.client_id AND eca.user_id = :user_id)'
        );
        $update->execute([
            'name' => $validName,
            'contact_id' => $contactId,
            'client_id' => $clientId,
            'expected_name' => $expectedName,
            'user_id' => $userId,
        ]);
        if ($update->rowCount() !== 1) {
            throw new DomainException((string) __('contacts.errors.contact_changed'));
        }

        return true;
    }

    /**
     * @param array{search?: string, campaign_id?: ?int, community_id?: ?int, tag_id?: ?int, date?: string, page?: int, per_page?: int} $filters
     * @return array{items: list<array<string, mixed>>, total: int, page: int, per_page: int}
     */
    public function paginateForClient(int $clientId, int $userId, array $filters): array
    {
        $where = [
            'contacts.client_id = :client_id',
            'EXISTS (SELECT 1 FROM effective_client_access AS eca WHERE eca.client_id = clients.id AND eca.user_id = :user_id)',
        ];
        $parameters = ['client_id' => $clientId, 'user_id' => $userId];
        $search = trim((string) ($filters['search'] ?? ''));
        if ($search !== '') {
            $digits = preg_replace('/\D+/', '', $search) ?? '';
            $where[] = "(contacts.name LIKE :search ESCAPE '\\'"
                . ($digits !== '' ? ' OR contacts.phone_normalized LIKE :phone_search' : '')
                . ')';
            $parameters['search'] = '%' . str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $search) . '%';
            if ($digits !== '') {
                $parameters['phone_search'] = '%' . $digits . '%';
            }
        }

        foreach ([
            'campaign_id' => 'contact_campaigns.campaign_id',
            'community_id' => 'contact_communities.community_instance_id',
            'tag_id' => 'contact_tag_assignments.tag_id',
        ] as $key => $column) {
            $value = (int) ($filters[$key] ?? 0);
            if ($value > 0) {
                $table = explode('.', $column)[0];
                $where[] = 'EXISTS (SELECT 1 FROM ' . $table . ' WHERE ' . $table . '.contact_id = contacts.id AND ' . $column . ' = :' . $key . ')';
                $parameters[$key] = $value;
            }
        }

        $date = (string) ($filters['date'] ?? '');
        if (in_array($date, ['7', '30', '90'], true)) {
            $where[] = 'contacts.created_at >= :created_after';
            $parameters['created_after'] = (new DateTimeImmutable('now', new DateTimeZone('UTC')))
                ->modify('-' . $date . ' days')
                ->format('Y-m-d H:i:s');
        }

        $whereSql = implode(' AND ', $where);
        $pdo = $this->pdo();
        $count = $pdo->prepare('SELECT COUNT(*) FROM contacts INNER JOIN clients ON clients.id = contacts.client_id WHERE ' . $whereSql);
        $count->execute($parameters);
        $total = (int) $count->fetchColumn();

        $perPage = max(10, min(100, (int) ($filters['per_page'] ?? 25)));
        $page = max(1, (int) ($filters['page'] ?? 1));
        $offset = ($page - 1) * $perPage;
        $tagAggregate = match ($this->driver()) {
            'pgsql' => "STRING_AGG(contact_tags.name, '||' ORDER BY contact_tags.name)",
            default => "GROUP_CONCAT(contact_tags.name, '||')",
        };

        $statement = $pdo->prepare(
            'SELECT contacts.*, '
            . '(SELECT COUNT(*) FROM contact_campaigns WHERE contact_campaigns.contact_id = contacts.id) AS campaign_count, '
            . '(SELECT COUNT(*) FROM contact_communities WHERE contact_communities.contact_id = contacts.id) AS community_count, '
            . '(SELECT ' . $tagAggregate . ' FROM contact_tag_assignments INNER JOIN contact_tags ON contact_tags.id = contact_tag_assignments.tag_id WHERE contact_tag_assignments.contact_id = contacts.id) AS tag_names '
            . 'FROM contacts INNER JOIN clients ON clients.id = contacts.client_id WHERE ' . $whereSql
            . ' ORDER BY contacts.created_at DESC, contacts.id DESC LIMIT ' . $perPage . ' OFFSET ' . $offset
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
     * @return array{campaigns: list<array<string, mixed>>, communities: list<array<string, mixed>>, tags: list<array{id: int, name: string}>}
     */
    public function filterOptions(int $clientId, int $userId): array
    {
        $pdo = $this->pdo();
        $campaigns = $pdo->prepare(
            'SELECT DISTINCT contact_campaigns.campaign_id AS id, contact_campaigns.campaign_name_snapshot AS name '
            . 'FROM contact_campaigns INNER JOIN contacts ON contacts.id = contact_campaigns.contact_id '
            . 'INNER JOIN clients ON clients.id = contacts.client_id '
            . 'WHERE contacts.client_id = :client_id AND EXISTS (SELECT 1 FROM effective_client_access AS eca WHERE eca.client_id = clients.id AND eca.user_id = :user_id) '
            . 'ORDER BY name'
        );
        $communities = $pdo->prepare(
            'SELECT DISTINCT contact_communities.community_instance_id AS id, contact_communities.community_name_snapshot AS name '
            . 'FROM contact_communities INNER JOIN contacts ON contacts.id = contact_communities.contact_id '
            . 'INNER JOIN clients ON clients.id = contacts.client_id '
            . 'WHERE contacts.client_id = :client_id AND EXISTS (SELECT 1 FROM effective_client_access AS eca WHERE eca.client_id = clients.id AND eca.user_id = :user_id) '
            . 'ORDER BY name'
        );
        $params = ['client_id' => $clientId, 'user_id' => $userId];
        $campaigns->execute($params);
        $communities->execute($params);

        /** @var list<array<string, mixed>> $campaignItems */
        $campaignItems = array_values($campaigns->fetchAll(PDO::FETCH_ASSOC));
        /** @var list<array<string, mixed>> $communityItems */
        $communityItems = array_values($communities->fetchAll(PDO::FETCH_ASSOC));

        return [
            'campaigns' => $campaignItems,
            'communities' => $communityItems,
            'tags' => $this->tagsForClient($clientId, $userId),
        ];
    }

    /**
     * @return array<string, mixed>|false
     */
    public function detailsForClient(int $contactId, int $clientId, int $userId): array|false
    {
        $pdo = $this->pdo();
        $contact = $pdo->prepare(
            'SELECT contacts.* FROM contacts INNER JOIN clients ON clients.id = contacts.client_id '
            . 'WHERE contacts.id = :contact_id AND contacts.client_id = :client_id '
            . 'AND EXISTS (SELECT 1 FROM effective_client_access AS eca WHERE eca.client_id = clients.id AND eca.user_id = :user_id)'
        );
        $contact->execute(['contact_id' => $contactId, 'client_id' => $clientId, 'user_id' => $userId]);
        $row = $contact->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row)) {
            return false;
        }

        $campaigns = $pdo->prepare('SELECT campaign_name_snapshot AS name FROM contact_campaigns WHERE contact_id = :contact_id ORDER BY first_seen_at');
        $communities = $pdo->prepare('SELECT community_name_snapshot AS name FROM contact_communities WHERE contact_id = :contact_id ORDER BY first_seen_at');
        $tags = $pdo->prepare(
            'SELECT contact_tags.id, contact_tags.name FROM contact_tag_assignments '
            . 'INNER JOIN contact_tags ON contact_tags.id = contact_tag_assignments.tag_id '
            . 'WHERE contact_tag_assignments.contact_id = :contact_id ORDER BY contact_tags.name'
        );
        foreach ([$campaigns, $communities, $tags] as $statement) {
            $statement->execute(['contact_id' => $contactId]);
        }

        $row['campaigns'] = array_values($campaigns->fetchAll(PDO::FETCH_ASSOC));
        $row['communities'] = array_values($communities->fetchAll(PDO::FETCH_ASSOC));
        $row['tags'] = array_values($tags->fetchAll(PDO::FETCH_ASSOC));

        return $row;
    }

    /**
     * @param list<int> $contactIds
     */
    public function bulkTag(int $clientId, int $userId, array $contactIds, int $tagId, bool $remove): int
    {
        $pdo = $this->pdo();

        /** @var int $changed */
        $changed = $this->db->connection()->transaction(function () use ($pdo, $clientId, $userId, $contactIds, $tagId, $remove): int {
            $owned = $this->ownedContactIds($clientId, $userId, $contactIds);
            if ($owned !== [] && $this->supportsForUpdate()) {
                $lock = $pdo->prepare(
                    'SELECT id FROM contacts WHERE client_id = ? AND id IN ('
                    . implode(',', array_fill(0, count($owned), '?')) . ') ORDER BY id FOR UPDATE'
                );
                $lock->execute([$clientId, ...$owned]);
                $lock->fetchAll(PDO::FETCH_ASSOC);
            }

            $tagLock = $pdo->prepare(
                'SELECT id FROM contact_tags WHERE id = ? AND client_id = ?'
                . ($this->supportsForUpdate() ? ' FOR UPDATE' : '')
            );
            $tagLock->execute([$tagId, $clientId]);
            $tagLock->fetchColumn();

            return $this->bulkTagLocked($clientId, $userId, $owned, $tagId, $remove);
        });

        return $changed;
    }

    /**
     * Creates a contact only when a user performs an explicit engagement tag action.
     */
    public function ensureEngagementContact(
        int $clientId,
        int $userId,
        int $campaignId,
        int $communityId,
        string $phone,
        ?string $name,
    ): int {
        $statement = $this->pdo()->prepare(
            'SELECT campaigns.name AS campaign_name, campaign_community_instances.community_name FROM campaigns '
            . 'INNER JOIN clients ON clients.id = campaigns.client_id '
            . 'INNER JOIN campaign_community_instances ON campaign_community_instances.campaign_id = campaigns.id AND campaign_community_instances.id = :community_id '
            . 'WHERE campaigns.id = :campaign_id AND campaigns.client_id = :client_id '
            . 'AND EXISTS (SELECT 1 FROM effective_client_access eca WHERE eca.client_id = clients.id AND eca.user_id = :user_id) LIMIT 1'
        );
        $statement->execute([
            'community_id' => $communityId,
            'campaign_id' => $campaignId,
            'client_id' => $clientId,
            'user_id' => $userId,
        ]);
        $context = $statement->fetch(PDO::FETCH_ASSOC);
        $normalized = self::normalizePhone($phone);
        if (!is_array($context) || $normalized === null) {
            throw new LogicException('Participante não disponível para esta campanha.');
        }

        $contactId = $this->upsertContact($clientId, $normalized, self::validName($name, $normalized));
        $this->linkCampaign($contactId, $campaignId, (string) $context['campaign_name']);
        $this->linkCommunity($contactId, $communityId, (string) $context['community_name']);

        return $contactId;
    }

    /**
     * @param list<int> $contactIds
     */
    public function deleteBulk(int $clientId, int $userId, array $contactIds): int
    {
        $owned = $this->ownedContactIds($clientId, $userId, $contactIds);
        if ($owned === []) {
            return 0;
        }

        $placeholders = implode(',', array_fill(0, count($owned), '?'));
        $statement = $this->pdo()->prepare('DELETE FROM contacts WHERE client_id = ? AND id IN (' . $placeholders . ')');
        $statement->execute([$clientId, ...$owned]);

        return $statement->rowCount();
    }

    /**
     * Deletes one owned contact only if its identity still matches the reviewed values.
     */
    public function deleteForClientIfCurrent(
        int $contactId,
        int $clientId,
        int $userId,
        string $expectedName,
        string $expectedPhone,
    ): bool {
        $statement = $this->pdo()->prepare(
            'DELETE FROM contacts WHERE id = :contact_id AND client_id = :client_id '
            . "AND COALESCE(name, '') = :expected_name AND phone = :expected_phone "
            . 'AND client_id IN (SELECT client_id FROM effective_client_access WHERE user_id = :user_id)'
        );
        $statement->execute([
            'contact_id' => $contactId,
            'client_id' => $clientId,
            'expected_name' => $expectedName,
            'expected_phone' => $expectedPhone,
            'user_id' => $userId,
        ]);

        return $statement->rowCount() === 1;
    }

    /**
     * @param list<int> $contactIds
     * @return list<string>
     */
    public function recipientPhones(int $clientId, int $userId, array $contactIds): array
    {
        $owned = $this->ownedContactIds($clientId, $userId, $contactIds);
        if ($owned === []) {
            return [];
        }

        $placeholders = implode(',', array_fill(0, count($owned), '?'));
        $statement = $this->pdo()->prepare('SELECT DISTINCT phone_normalized FROM contacts WHERE client_id = ? AND id IN (' . $placeholders . ')');
        $statement->execute([$clientId, ...$owned]);

        $recipients = [];
        foreach (array_filter(array_map('strval', $statement->fetchAll(PDO::FETCH_COLUMN))) as $phone) {
            $identityKey = PhoneIdentity::deduplicationKey($phone) ?? $phone;
            if (!isset($recipients[$identityKey]) || PhoneIdentity::isBrazilianMobileWithNinthDigit($phone)) {
                $recipients[$identityKey] = $phone;
            }
        }

        return array_values($recipients);
    }

    /**
     * @param list<array{name: ?string, phone: string}> $rows
     * @return array{found: int, new: int, updated: int, skipped: int}
     */
    public function importForClient(int $clientId, int $userId, array $rows, ?int $tagId): array
    {
        $ownership = $this->pdo()->prepare('SELECT 1 FROM effective_client_access WHERE client_id = :client_id AND user_id = :user_id');
        $ownership->execute(['client_id' => $clientId, 'user_id' => $userId]);
        if ($ownership->fetchColumn() === false) {
            throw new LogicException((string) __('contacts.errors.client_not_found'));
        }

        if ($tagId !== null && !$this->tagOwnedByClient($tagId, $clientId, $userId)) {
            throw new LogicException((string) __('contacts.errors.tag_not_found'));
        }

        /** @var array{found: int, new: int, updated: int, skipped: int} $result */
        $result = $this->db->connection()->transaction(function () use ($clientId, $rows, $tagId): array {
            $stats = ['found' => count($rows), 'new' => 0, 'updated' => 0, 'skipped' => 0];
            $seen = [];

            foreach ($rows as $row) {
                $phone = self::normalizePhone((string) ($row['phone'] ?? ''));
                if ($phone === null) {
                    $stats['skipped']++;
                    continue;
                }

                $name = self::validName($row['name'] ?? null, $phone);
                $identityKey = PhoneIdentity::deduplicationKey($phone) ?? $phone;
                $existing = isset($seen[$identityKey]) || $this->contactExists($clientId, $phone);
                $contactId = $this->upsertContact($clientId, $phone, $name);
                if ($tagId !== null) {
                    $this->assignTag($contactId, $tagId);
                }

                if (!isset($seen[$identityKey])) {
                    $stats[$existing ? 'updated' : 'new']++;
                    $seen[$identityKey] = true;
                }
            }

            return $stats;
        });

        return $result;
    }

    public function equivalentContactId(int $clientId, string $phone): ?int
    {
        return $this->equivalentContact($clientId, $phone)['id'] ?? null;
    }

    private static function validName(mixed $value, string $phone): ?string
    {
        if (!is_string($value)) {
            return null;
        }

        $name = trim(preg_replace('/\s+/u', ' ', $value) ?? '');
        $nameDigits = preg_replace('/\D+/', '', $name) ?? '';
        if ($name === '' || self::stringLength($name) > 120 || preg_match('/[\p{C}]/u', $name) === 1 || $nameDigits === $phone) {
            return null;
        }

        return $name;
    }

    private static function stringLength(string $value): int
    {
        return mb_strlen($value, 'UTF-8');
    }

    /**
     * @param list<int> $contactIds
     */
    private function bulkTagLocked(int $clientId, int $userId, array $contactIds, int $tagId, bool $remove): int
    {
        if (!$this->tagOwnedByClient($tagId, $clientId, $userId)) {
            throw new LogicException((string) __('contacts.errors.tag_not_found'));
        }

        $owned = $this->ownedContactIds($clientId, $userId, $contactIds);
        $insertSql = match ($this->driver()) {
            'pgsql' => 'INSERT INTO contact_tag_assignments (contact_id, tag_id) VALUES (:contact_id, :tag_id) ON CONFLICT (contact_id, tag_id) DO NOTHING',
            default => 'INSERT OR IGNORE INTO contact_tag_assignments (contact_id, tag_id) VALUES (:contact_id, :tag_id)',
        };
        $statement = $this->pdo()->prepare(
            $remove
                ? 'DELETE FROM contact_tag_assignments WHERE contact_id = :contact_id AND tag_id = :tag_id'
                : $insertSql
        );

        $changed = 0;
        foreach ($owned as $contactId) {
            $statement->execute(['contact_id' => $contactId, 'tag_id' => $tagId]);
            $changed += $statement->rowCount();
        }

        return $changed;
    }

    /**
     * @return array<string, mixed>|null
     */
    private function campaignForUser(int $campaignId, int $userId): ?array
    {
        $statement = $this->pdo()->prepare(
            'SELECT campaigns.* FROM campaigns '
            . 'INNER JOIN clients ON clients.id = campaigns.client_id '
            . 'WHERE campaigns.id = :campaign_id AND campaigns.deleted_at IS NULL '
            . 'AND EXISTS (SELECT 1 FROM effective_client_access AS eca WHERE eca.client_id = clients.id AND eca.user_id = :user_id) '
            . 'LIMIT 1'
        );
        $statement->execute(['campaign_id' => $campaignId, 'user_id' => $userId]);
        $row = $statement->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? $row : null;
    }

    private function tagOwnedByClient(int $tagId, int $clientId, int $userId): bool
    {
        $statement = $this->pdo()->prepare(
            'SELECT 1 FROM contact_tags INNER JOIN clients ON clients.id = contact_tags.client_id '
            . 'WHERE contact_tags.id = :tag_id AND contact_tags.client_id = :client_id '
            . 'AND EXISTS (SELECT 1 FROM effective_client_access AS eca WHERE eca.client_id = clients.id AND eca.user_id = :user_id)'
        );
        $statement->execute(['tag_id' => $tagId, 'client_id' => $clientId, 'user_id' => $userId]);

        return $statement->fetchColumn() !== false;
    }

    private function contactExists(int $clientId, string $phone): bool
    {
        return $this->equivalentContact($clientId, $phone) !== null;
    }

    private function upsertContact(int $clientId, string $phone, ?string $name): int
    {
        $pdo = $this->pdo();
        $existing = $this->equivalentContact($clientId, $phone);
        if ($existing !== null) {
            $canonical = PhoneIdentity::preferredCanonical((string) $existing['phone_normalized'], $phone);
            $statement = $pdo->prepare(
                "UPDATE contacts SET name = COALESCE(NULLIF(:name, ''), name), "
                . 'phone = :phone, phone_normalized = :normalized, updated_at = CURRENT_TIMESTAMP WHERE id = :id'
            );
            $statement->execute([
                'id' => (int) $existing['id'],
                'name' => $name,
                'phone' => self::displayPhone($canonical),
                'normalized' => $canonical,
            ]);

            return (int) $existing['id'];
        }

        $statement = $pdo->prepare(
            'INSERT INTO contacts (client_id, name, phone, phone_normalized) VALUES (:client_id, :name, :phone, :normalized) '
            . "ON CONFLICT(client_id, phone_normalized) DO UPDATE SET name = CASE WHEN excluded.name IS NULL OR excluded.name = '' THEN contacts.name ELSE excluded.name END, "
            . 'phone = excluded.phone, updated_at = CURRENT_TIMESTAMP'
        );
        $statement->execute([
            'client_id' => $clientId,
            'name' => $name,
            'phone' => self::displayPhone($phone),
            'normalized' => $phone,
        ]);

        $lookup = $pdo->prepare('SELECT id FROM contacts WHERE client_id = :client_id AND phone_normalized = :phone');
        $lookup->execute(['client_id' => $clientId, 'phone' => $phone]);

        return (int) $lookup->fetchColumn();
    }

    /**
     * @return array{id: int, phone_normalized: string}|null
     */
    private function equivalentContact(int $clientId, string $phone): ?array
    {
        $phones = PhoneIdentity::equivalents($phone);
        if ($phones === []) {
            return null;
        }

        $placeholders = implode(',', array_fill(0, count($phones), '?'));
        $statement = $this->pdo()->prepare(
            'SELECT id, phone_normalized FROM contacts WHERE client_id = ? AND phone_normalized IN (' . $placeholders . ') '
            . 'ORDER BY CASE WHEN LENGTH(phone_normalized) = 13 THEN 0 ELSE 1 END, id ASC LIMIT 1'
        );
        $statement->execute([$clientId, ...$phones]);
        $row = $statement->fetch(PDO::FETCH_ASSOC);

        return is_array($row)
            ? ['id' => (int) $row['id'], 'phone_normalized' => (string) $row['phone_normalized']]
            : null;
    }

    private function linkCampaign(int $contactId, int $campaignId, string $name): void
    {
        $sql = 'INSERT INTO contact_campaigns (contact_id, campaign_id, source_campaign_id, campaign_name_snapshot) '
            . 'VALUES (:contact_id, :campaign_id, :source_id, :name) '
            . 'ON CONFLICT(contact_id, source_campaign_id) DO UPDATE SET '
            . 'campaign_id = excluded.campaign_id, campaign_name_snapshot = excluded.campaign_name_snapshot';
        $this->pdo()->prepare($sql)->execute([
            'contact_id' => $contactId,
            'campaign_id' => $campaignId,
            'source_id' => $campaignId,
            'name' => $name,
        ]);
    }

    private function linkCommunity(int $contactId, int $communityId, string $name): void
    {
        $sql = 'INSERT INTO contact_communities (contact_id, community_instance_id, source_community_id, community_name_snapshot) '
            . 'VALUES (:contact_id, :community_id, :source_id, :name) '
            . 'ON CONFLICT(contact_id, source_community_id) DO UPDATE SET '
            . 'community_instance_id = excluded.community_instance_id, community_name_snapshot = excluded.community_name_snapshot';
        $this->pdo()->prepare($sql)->execute([
            'contact_id' => $contactId,
            'community_id' => $communityId,
            'source_id' => $communityId,
            'name' => $name,
        ]);
    }

    private function assignTag(int $contactId, int $tagId): void
    {
        $sql = match ($this->driver()) {
            'pgsql' => 'INSERT INTO contact_tag_assignments (contact_id, tag_id) VALUES (:contact_id, :tag_id) ON CONFLICT (contact_id, tag_id) DO NOTHING',
            default => 'INSERT OR IGNORE INTO contact_tag_assignments (contact_id, tag_id) VALUES (:contact_id, :tag_id)',
        };
        $this->pdo()->prepare($sql)->execute(['contact_id' => $contactId, 'tag_id' => $tagId]);
    }

    /**
     * @param list<int> $contactIds
     * @return list<int>
     */
    private function ownedContactIds(int $clientId, int $userId, array $contactIds): array
    {
        $contactIds = array_values(array_unique(array_filter(
            array_map('intval', $contactIds),
            static fn (int $id): bool => $id > 0
        )));
        if ($contactIds === []) {
            return [];
        }

        $placeholders = implode(',', array_fill(0, count($contactIds), '?'));
        $statement = $this->pdo()->prepare(
            'SELECT contacts.id FROM contacts INNER JOIN clients ON clients.id = contacts.client_id '
            . 'WHERE contacts.client_id = ? AND EXISTS (SELECT 1 FROM effective_client_access AS eca WHERE eca.client_id = clients.id AND eca.user_id = ?) '
            . 'AND contacts.id IN (' . $placeholders . ')'
        );
        $statement->execute([$clientId, $userId, ...$contactIds]);

        return array_map('intval', $statement->fetchAll(PDO::FETCH_COLUMN));
    }

    private function pdo(): PDO
    {
        return $this->db->connection()->getPdo();
    }

    private function driver(): string
    {
        return (string) $this->pdo()->getAttribute(PDO::ATTR_DRIVER_NAME);
    }

    private function isPostgreSql(): bool
    {
        return $this->driver() === 'pgsql';
    }

    private function supportsForUpdate(): bool
    {
        return $this->isPostgreSql();
    }
}
