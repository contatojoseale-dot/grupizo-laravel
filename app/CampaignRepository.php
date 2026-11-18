<?php

declare(strict_types=1);
require_once __DIR__.'/CampaignOperationalState.php';
require_once __DIR__.'/CampaignCommunityConfigurationWorkflow.php';

final class CampaignRepository
{
    /** @return list<array<string, mixed>> */
    public static function allForUser(int $userId): array
    {
        $statement = Database::connection()->prepare(
            'SELECT campaigns.*, clients.name AS client_name, whatsapp_accounts.display_name AS whatsapp_name, '
            . 'whatsapp_accounts.phone_number AS whatsapp_phone, whatsapp_accounts.connection_id AS whatsapp_connection_id, active_group.id AS active_group_id, '
            . 'active_group.group_jid AS active_group_jid, active_group.invite_url AS active_group_invite_url, '
            . 'active_group.group_sequence AS active_group_sequence, active_group.member_count AS active_group_member_count '
            . 'FROM campaigns '
            . 'INNER JOIN clients ON clients.id = campaigns.client_id '
            . 'INNER JOIN whatsapp_accounts ON whatsapp_accounts.id = campaigns.whatsapp_account_id '
            . "LEFT JOIN campaign_group_instances AS active_group ON active_group.campaign_id = campaigns.id AND active_group.status = 'active' "
            . "AND active_group.group_sequence = (SELECT MIN(next_active_group.group_sequence) FROM campaign_group_instances AS next_active_group WHERE next_active_group.campaign_id = campaigns.id AND next_active_group.status = 'active') "
            . 'WHERE '.CampaignOperationalState::sqlPredicate().' AND EXISTS (SELECT 1 FROM effective_client_access AS eca WHERE eca.client_id = clients.id AND eca.user_id = :user_id) ORDER BY campaigns.created_at DESC, campaigns.id DESC'
        );
        $statement->execute(['user_id' => $userId]);
        return $statement->fetchAll();
    }

    /**
     * @param array{search: string, client_id: ?int, status: ?string, structure: ?string, sort: string, page: int, per_page: int} $filters
     * @return array{items: list<array<string, mixed>>, total: int}
     */
    public static function paginateForUser(int $userId, array $filters): array
    {
        [$whereClause, $parameters] = self::campaignListFilters($userId, $filters);
        $sortOrders = [
            'recent' => 'campaigns.created_at DESC, campaigns.id DESC',
            'oldest' => 'campaigns.created_at ASC, campaigns.id ASC',
            'alphabetical' => 'campaigns.name ASC, campaigns.id DESC',
            'alphabetical_desc' => 'campaigns.name DESC, campaigns.id DESC',
        ];
        $orderBy = $sortOrders[$filters['sort']] ?? $sortOrders['recent'];
        $perPage = max(1, min(50, $filters['per_page']));
        $page = max(1, $filters['page']);
        $offset = ($page - 1) * $perPage;

        $count = Database::connection()->prepare(
            'SELECT COUNT(*) FROM campaigns INNER JOIN clients ON clients.id = campaigns.client_id '
            . 'INNER JOIN whatsapp_accounts ON whatsapp_accounts.id = campaigns.whatsapp_account_id '
            . 'WHERE ' . $whereClause
        );
        $count->execute($parameters);
        $total = (int) $count->fetchColumn();

        $metricsCutoff = (new DateTimeImmutable('now', new DateTimeZone('UTC')))
            ->modify('-30 days')
            ->format('Y-m-d H:i:s');
        $statement = Database::connection()->prepare(
            'SELECT campaigns.*, clients.name AS client_name, whatsapp_accounts.display_name AS whatsapp_name, '
            . 'whatsapp_accounts.phone_number AS whatsapp_phone, whatsapp_accounts.connection_id AS whatsapp_connection_id, active_group.id AS active_group_id, '
            . 'active_group.group_jid AS active_group_jid, active_group.invite_url AS active_group_invite_url, '
            . 'active_group.group_sequence AS active_group_sequence, active_group.member_count AS active_group_member_count, '
            . 'COALESCE(community_metrics.community_count, 0) AS campaign_community_count, '
            . 'COALESCE(community_metrics.member_count, 0) AS campaign_member_count, '
            . 'COALESCE(evasion_metrics.departure_count, 0) AS campaign_departure_count, '
            . 'COALESCE(schedule_metrics.schedule_count, 0) AS campaign_schedule_count '
            . 'FROM campaigns '
            . 'INNER JOIN clients ON clients.id = campaigns.client_id '
            . 'INNER JOIN whatsapp_accounts ON whatsapp_accounts.id = campaigns.whatsapp_account_id '
            . "LEFT JOIN campaign_group_instances AS active_group ON active_group.campaign_id = campaigns.id AND active_group.status = 'active' "
            . "AND active_group.group_sequence = (SELECT MIN(next_active_group.group_sequence) FROM campaign_group_instances AS next_active_group WHERE next_active_group.campaign_id = campaigns.id AND next_active_group.status = 'active') "
            . "LEFT JOIN (SELECT campaign_id, COUNT(*) AS community_count, SUM(CASE WHEN status IN ('active', 'full') THEN member_count ELSE 0 END) AS member_count "
            . "FROM campaign_community_instances WHERE status <> 'detached' GROUP BY campaign_id) AS community_metrics ON community_metrics.campaign_id = campaigns.id "
            . "LEFT JOIN (SELECT campaign_id, COUNT(*) AS departure_count FROM campaign_community_member_events WHERE event_type = 'remove' "
            . 'AND occurred_at >= :metrics_cutoff GROUP BY campaign_id) AS evasion_metrics ON evasion_metrics.campaign_id = campaigns.id '
            . "LEFT JOIN (SELECT pending_schedules.campaign_id, COUNT(*) AS schedule_count FROM ("
            . "SELECT campaign_id FROM campaign_broadcasts WHERE status = 'scheduled' AND delivery_mode = 'scheduled' AND connector_job_id IS NOT NULL AND connector_job_id <> '' "
            . "UNION ALL SELECT campaign_id FROM campaign_community_model_updates WHERE status = 'scheduled' AND connector_job_id IS NOT NULL AND connector_job_id <> ''"
            . ') AS pending_schedules GROUP BY pending_schedules.campaign_id) AS schedule_metrics ON schedule_metrics.campaign_id = campaigns.id '
            . 'WHERE ' . $whereClause . ' ORDER BY ' . $orderBy . ' LIMIT ' . $perPage . ' OFFSET ' . $offset
        );
        $itemParameters = $parameters;
        $itemParameters['metrics_cutoff'] = $metricsCutoff;
        $statement->execute($itemParameters);

        return ['items' => $statement->fetchAll(), 'total' => $total];
    }

    /** @return array{total: int, draft: int, creating: int, active: int, failed: int} */
    public static function summaryForUser(int $userId, ?int $clientId = null): array
    {
        $clientCondition = $clientId !== null ? ' AND campaigns.client_id = :client_id' : '';
        $statement = Database::connection()->prepare(
            "SELECT COUNT(*) AS total, "
            . "SUM(CASE WHEN campaigns.status = 'draft' THEN 1 ELSE 0 END) AS draft, "
            . "SUM(CASE WHEN campaigns.status = 'creating' THEN 1 ELSE 0 END) AS creating, "
            . "SUM(CASE WHEN campaigns.status = 'active' THEN 1 ELSE 0 END) AS active, "
            . "SUM(CASE WHEN campaigns.status = 'failed' THEN 1 ELSE 0 END) AS failed "
            . 'FROM campaigns INNER JOIN clients ON clients.id = campaigns.client_id WHERE '.CampaignOperationalState::sqlPredicate().' AND EXISTS (SELECT 1 FROM effective_client_access AS eca WHERE eca.client_id = clients.id AND eca.user_id = :user_id)' . $clientCondition
        );
        $parameters = ['user_id' => $userId];
        if ($clientId !== null) {
            $parameters['client_id'] = $clientId;
        }
        $statement->execute($parameters);
        $summary = $statement->fetch();

        return [
            'total' => is_array($summary) ? (int) ($summary['total'] ?? 0) : 0,
            'draft' => is_array($summary) ? (int) ($summary['draft'] ?? 0) : 0,
            'creating' => is_array($summary) ? (int) ($summary['creating'] ?? 0) : 0,
            'active' => is_array($summary) ? (int) ($summary['active'] ?? 0) : 0,
            'failed' => is_array($summary) ? (int) ($summary['failed'] ?? 0) : 0,
        ];
    }

    /**
     * @param array{search: string, client_id: ?int, status: ?string, structure: ?string, sort: string, page: int, per_page: int} $filters
     * @return array{0: string, 1: array<string, int|string>}
     */
    private static function campaignListFilters(int $userId, array $filters): array
    {
        $conditions = [CampaignOperationalState::sqlPredicate(),'EXISTS (SELECT 1 FROM effective_client_access AS eca WHERE eca.client_id = clients.id AND eca.user_id = :user_id)'];
        $parameters = ['user_id' => $userId];

        if ($filters['search'] !== '') {
            $conditions[] = '(campaigns.name LIKE :search OR clients.name LIKE :search OR whatsapp_accounts.display_name LIKE :search OR whatsapp_accounts.phone_number LIKE :search)';
            $parameters['search'] = '%' . $filters['search'] . '%';
        }
        if ($filters['client_id'] !== null) {
            $conditions[] = 'campaigns.client_id = :client_id';
            $parameters['client_id'] = $filters['client_id'];
        }
        if (in_array($filters['status'], ['draft', 'creating', 'scheduled', 'active', 'failed'], true)) {
            $conditions[] = 'campaigns.status = :status';
            $parameters['status'] = $filters['status'];
        }
        if (in_array($filters['structure'], ['group', 'community'], true)) {
            $conditions[] = 'campaigns.structure_type = :structure';
            $parameters['structure'] = $filters['structure'];
        }

        return [implode(' AND ', $conditions), $parameters];
    }

    /**
     * @param array{structure_type: string, group_name: string, group_description: string, access_mode: string, admin_only: bool, group_capacity: int, campaign_image_path: ?string, group_image_path: ?string} $group
     * @return array{id: int, connection_id: string, creation_key: string, smart_link_token: string}
     */
    public static function createPending(int $userId, int $clientId, int $whatsappAccountId, string $name, string $messageText, array $group): array
    {
        $pdo = Database::connection();
        $pdo->beginTransaction();
        try {
            $accountQuery = 'SELECT whatsapp_accounts.connection_id FROM whatsapp_accounts '
                . 'INNER JOIN clients ON clients.id = whatsapp_accounts.client_id '
                . 'WHERE whatsapp_accounts.id = :account_id AND whatsapp_accounts.client_id = :client_id '
                . 'AND EXISTS (SELECT 1 FROM effective_client_access AS eca WHERE eca.client_id = clients.id AND eca.user_id = :user_id) AND whatsapp_accounts.connection_status = :connection_status LIMIT 1';
            if (Database::supportsForUpdate()) {
                $accountQuery .= ' FOR UPDATE';
            }
            $account = $pdo->prepare($accountQuery);
            $account->execute([
                'account_id' => $whatsappAccountId,
                'client_id' => $clientId,
                'user_id' => $userId,
                'connection_status' => 'connected',
            ]);
            $connection = $account->fetch();
            if (!is_array($connection) || !is_string($connection['connection_id'])) {
                throw new LogicException('Selecione um WhatsApp conectado que pertença ao cliente escolhido.');
            }
            self::assertCampaignCreationLimit($pdo, $clientId, $userId);

            $creationKey = bin2hex(random_bytes(16));
            $smartLinkToken = bin2hex(random_bytes(16));
            $insert = $pdo->prepare(
                'INSERT INTO campaigns (client_id, whatsapp_account_id, name, message_text, status, audience_type, structure_type, group_name, group_description, group_access_mode, group_admin_only, group_capacity, smart_link_token, creation_key, campaign_image_path, group_image_path) '
                . 'VALUES (:client_id, :whatsapp_account_id, :name, :message_text, :status, :audience_type, :structure_type, :group_name, :group_description, :group_access_mode, :group_admin_only, :group_capacity, :smart_link_token, :creation_key, :campaign_image_path, :group_image_path)'
            );
            $insert->execute([
                'client_id' => $clientId,
                'whatsapp_account_id' => $whatsappAccountId,
                'name' => $name,
                'message_text' => $messageText,
                'status' => 'creating',
                'audience_type' => 'groups',
                'structure_type' => $group['structure_type'],
                'group_name' => $group['group_name'],
                'group_description' => $group['group_description'],
                'group_access_mode' => $group['access_mode'],
                'group_admin_only' => $group['admin_only'] ? 1 : 0,
                'group_capacity' => $group['group_capacity'],
                'smart_link_token' => $smartLinkToken,
                'creation_key' => $creationKey,
                'campaign_image_path' => $group['campaign_image_path'],
                'group_image_path' => $group['group_image_path'],
            ]);
            $campaignId = (int) Database::lastInsertId($pdo);
            CampaignWhatsAppAccountRepository::ensurePrimaryAccount($pdo, $campaignId, $whatsappAccountId);
            $pdo->commit();

            return [
                'id' => $campaignId,
                'connection_id' => $connection['connection_id'],
                'creation_key' => $creationKey,
                'smart_link_token' => $smartLinkToken,
            ];
        } catch (Throwable $exception) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $exception;
        }
    }

    public static function createDraft(int $userId, int $clientId, int $whatsappAccountId, string $name, ?string $campaignImagePath): int
    {
        $pdo = Database::connection();
        $ownsTransaction = !$pdo->inTransaction();
        if ($ownsTransaction) {
            $pdo->beginTransaction();
        }
        try {
            $accountQuery = 'SELECT whatsapp_accounts.id FROM whatsapp_accounts '
                . 'INNER JOIN clients ON clients.id = whatsapp_accounts.client_id '
                . 'WHERE whatsapp_accounts.id = :account_id AND whatsapp_accounts.client_id = :client_id '
                . 'AND EXISTS (SELECT 1 FROM effective_client_access AS eca WHERE eca.client_id = clients.id AND eca.user_id = :user_id) AND whatsapp_accounts.connection_status = :connection_status LIMIT 1';
            if (Database::supportsForUpdate()) {
                $accountQuery .= ' FOR UPDATE';
            }
            $account = $pdo->prepare($accountQuery);
            $account->execute([
                'account_id' => $whatsappAccountId,
                'client_id' => $clientId,
                'user_id' => $userId,
                'connection_status' => 'connected',
            ]);
            if (!$account->fetch()) {
                throw new LogicException('Selecione um WhatsApp conectado que pertença ao cliente escolhido.');
            }
            self::assertCampaignCreationLimit($pdo, $clientId, $userId);

            $insert = $pdo->prepare(
                'INSERT INTO campaigns (client_id, whatsapp_account_id, name, message_text, status, audience_type, campaign_image_path) '
                . 'VALUES (:client_id, :whatsapp_account_id, :name, :message_text, :status, :audience_type, :campaign_image_path)'
            );
            $insert->execute([
                'client_id' => $clientId,
                'whatsapp_account_id' => $whatsappAccountId,
                'name' => $name,
                'message_text' => '',
                'status' => 'draft',
                'audience_type' => 'groups',
                'campaign_image_path' => $campaignImagePath,
            ]);
            $campaignId = (int) Database::lastInsertId($pdo);
            CampaignWhatsAppAccountRepository::ensurePrimaryAccount($pdo, $campaignId, $whatsappAccountId);
            if ($ownsTransaction) {
                $pdo->commit();
            }
            return $campaignId;
        } catch (Throwable $exception) {
            if ($ownsTransaction && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $exception;
        }
    }

    public static function updateDetails(int $campaignId, int $userId, string $name, ?string $campaignImagePath, bool $replaceImage, ?string $expectedName = null): bool
    {
        $fields = ['campaigns.name = :name'];
        $parameters = [
            'name' => $name,
            'campaign_id' => $campaignId,
            'user_id' => $userId,
        ];
        if ($replaceImage) {
            $fields[] = 'campaigns.campaign_image_path = :campaign_image_path';
            $parameters['campaign_image_path'] = $campaignImagePath;
        }
        if ($expectedName !== null) {
            $parameters['expected_name'] = $expectedName;
        }

        if (Database::isMySql()) {
            $statement = Database::connection()->prepare(
                'UPDATE campaigns INNER JOIN clients ON clients.id = campaigns.client_id SET ' . implode(', ', $fields)
                . ' WHERE campaigns.id = :campaign_id AND EXISTS (SELECT 1 FROM effective_client_access AS eca WHERE eca.client_id = clients.id AND eca.user_id = :user_id)'
                . ($expectedName !== null ? ' AND campaigns.name = :expected_name' : '')
            );
        } else {
            $sqliteFields = array_map(static fn (string $field): string => str_replace('campaigns.', '', $field), $fields);
            $statement = Database::connection()->prepare(
                'UPDATE campaigns SET ' . implode(', ', $sqliteFields) . ' WHERE id = :campaign_id '
                . 'AND client_id IN (SELECT client_id FROM effective_client_access WHERE user_id = :user_id)'
                . ($expectedName !== null ? ' AND name = :expected_name' : '')
            );
        }
        $statement->execute($parameters);
        if ($expectedName !== null) {
            if ($statement->rowCount() === 1) {
                return true;
            }
            $current = self::forUser($campaignId, $userId);
            return is_array($current) && (string) $current['name'] === $name && $expectedName === $name;
        }
        return $statement->rowCount() === 1 || self::forUser($campaignId, $userId) !== false;
    }

    /** @return array<string, mixed>|false */
    public static function forUser(int $campaignId, int $userId): array|false
    {
        $row = self::historicalForUser($campaignId, $userId);
        return is_array($row) && ($row['deleted_at'] ?? null) !== null ? false : $row;
    }

    /** Historical authorization lookup; must not be used to authorize a new operational action. */
    public static function historicalForUser(int $campaignId, int $userId): array|false
    {
        $statement = Database::connection()->prepare(
            'SELECT campaigns.*, clients.name AS client_name, whatsapp_accounts.display_name AS whatsapp_name, '
            . 'whatsapp_accounts.phone_number AS whatsapp_phone, whatsapp_accounts.connection_id AS whatsapp_connection_id, active_group.id AS active_group_id, '
            . 'active_group.group_jid AS active_group_jid, active_group.invite_url AS active_group_invite_url, '
            . 'active_group.group_sequence AS active_group_sequence, active_group.member_count AS active_group_member_count '
            . 'FROM campaigns '
            . 'INNER JOIN clients ON clients.id = campaigns.client_id '
            . 'INNER JOIN whatsapp_accounts ON whatsapp_accounts.id = campaigns.whatsapp_account_id '
            . "LEFT JOIN campaign_group_instances AS active_group ON active_group.campaign_id = campaigns.id AND active_group.status = 'active' "
            . "AND active_group.group_sequence = (SELECT MIN(next_active_group.group_sequence) FROM campaign_group_instances AS next_active_group WHERE next_active_group.campaign_id = campaigns.id AND next_active_group.status = 'active') "
            . 'WHERE campaigns.id = :campaign_id AND EXISTS (SELECT 1 FROM effective_client_access AS eca WHERE eca.client_id = clients.id AND eca.user_id = :user_id) LIMIT 1'
        );
        $statement->execute(['campaign_id' => $campaignId, 'user_id' => $userId]);
        return $statement->fetch();
    }

    public static function updateCommunityTemplate(int $campaignId, int $userId, string $communityName, string $communityDescription, ?string $communityImagePath, ?string $modelOperationId = null): bool
    {
        return self::withWelcomeBarrier($campaignId, static fn (): bool => self::persistCommunityTemplate($campaignId, $userId, $communityName, $communityDescription, $communityImagePath), $modelOperationId);
    }

    private static function persistCommunityTemplate(int $campaignId, int $userId, string $communityName, string $communityDescription, ?string $communityImagePath): bool
    {
        $fields = 'campaigns.community_name = :community_name, campaigns.community_description = :community_description, '
            . 'campaigns.community_template_revision = campaigns.community_template_revision + 1';
        $parameters = [
            'community_name' => $communityName,
            'community_description' => $communityDescription,
            'campaign_id' => $campaignId,
            'user_id' => $userId,
        ];
        if ($communityImagePath !== null) {
            $fields .= ', campaigns.community_image_path = :community_image_path';
            $parameters['community_image_path'] = $communityImagePath;
        }

        $statement = Database::connection()->prepare(
            'UPDATE campaigns INNER JOIN clients ON clients.id = campaigns.client_id SET ' . $fields
            . ' WHERE campaigns.id = :campaign_id AND EXISTS (SELECT 1 FROM effective_client_access AS eca WHERE eca.client_id = clients.id AND eca.user_id = :user_id)'
        );
        if (!Database::isMySql()) {
            $fields = str_replace('campaigns.', '', $fields);
            $statement = Database::connection()->prepare(
                'UPDATE campaigns SET ' . $fields . ' WHERE id = :campaign_id '
                . 'AND client_id IN (SELECT client_id FROM effective_client_access WHERE user_id = :user_id)'
            );
        }
        $statement->execute($parameters);
        return $statement->rowCount() === 1 || self::forUser($campaignId, $userId) !== false;
    }

    /**
     * @param list<array{id: int, community_jid: string, community_name: string, community_sequence: int}> $instances
     */
    public static function createScheduledCommunityTemplateUpdate(int $campaignId, int $userId, string $modelName, string $modelDescription, ?string $modelImagePath, int $baseTemplateRevision, string $scheduledFor, array $instances, bool $generalChatEnabled = false): int
    {
        if ($instances === []) {
            throw new LogicException('Não há Comunidades disponíveis para atualizar.');
        }
        $pdo = Database::connection();
        $pdo->beginTransaction();
        try {
            if (!self::ownedCampaignForUpdate($pdo, $campaignId, $userId)) {
                throw new LogicException('Esta campanha não está disponível.');
            }
            $statement = $pdo->prepare(
                'INSERT INTO campaign_community_model_updates (campaign_id, model_name, model_description, model_image_path, general_chat_enabled, base_template_revision, target_count, scheduled_for, status) '
                . 'VALUES (:campaign_id, :model_name, :model_description, :model_image_path, :general_chat_enabled, :base_template_revision, :target_count, :scheduled_for, :status)'
            );
            $statement->execute([
                'campaign_id' => $campaignId,
                'model_name' => $modelName,
                'model_description' => $modelDescription,
                'model_image_path' => $modelImagePath,
                'general_chat_enabled' => $generalChatEnabled ? 1 : 0,
                'base_template_revision' => max(0, $baseTemplateRevision),
                'target_count' => count($instances),
                'scheduled_for' => $scheduledFor,
                'status' => 'scheduled',
            ]);
            $id = (int) Database::lastInsertId($pdo);
            $pdo->commit();
            return $id;
        } catch (Throwable $exception) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $exception;
        }
    }

    /**
     * Saves a complete Community model update without changing the campaign or WhatsApp.
     *
     * @param list<array<string, mixed>> $instances
     */
    public static function createCommunityTemplateUpdateDraft(int $campaignId, int $userId, string $modelName, string $modelDescription, ?string $modelImagePath, int $baseTemplateRevision, array $instances, bool $generalChatEnabled): int
    {
        if ($instances === []) {
            throw new LogicException('Não há Comunidades disponíveis para salvar neste rascunho.');
        }
        $pdo = Database::connection();
        $ownsTransaction = !$pdo->inTransaction();
        if ($ownsTransaction) {
            $pdo->beginTransaction();
        }
        try {
            if (!self::ownedCampaignForUpdate($pdo, $campaignId, $userId)) {
                throw new LogicException('Esta campanha não está disponível.');
            }
            $statement = $pdo->prepare(
                'INSERT INTO campaign_community_model_updates (campaign_id, model_name, model_description, model_image_path, general_chat_enabled, base_template_revision, target_count, scheduled_for, status) '
                . 'VALUES (:campaign_id, :model_name, :model_description, :model_image_path, :general_chat_enabled, :base_template_revision, :target_count, NULL, :status)'
            );
            $statement->execute([
                'campaign_id' => $campaignId,
                'model_name' => $modelName,
                'model_description' => $modelDescription,
                'model_image_path' => $modelImagePath,
                'general_chat_enabled' => $generalChatEnabled ? 1 : 0,
                'base_template_revision' => max(0, $baseTemplateRevision),
                'target_count' => count($instances),
                'status' => 'draft',
            ]);
            $draftId = (int) Database::lastInsertId($pdo);
            if ($ownsTransaction) {
                $pdo->commit();
            }
            return $draftId;
        } catch (Throwable $exception) {
            if ($ownsTransaction && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $exception;
        }
    }

    public static function attachScheduledCommunityTemplateUpdateConnectorJob(int $updateId, int $campaignId, int $userId, string $connectorJobId): bool
    {
        $statement = Database::connection()->prepare(
            'UPDATE campaign_community_model_updates '
            . 'INNER JOIN campaigns ON campaigns.id = campaign_community_model_updates.campaign_id '
            . 'INNER JOIN clients ON clients.id = campaigns.client_id '
            . 'SET campaign_community_model_updates.connector_job_id = :connector_job_id '
            . 'WHERE campaign_community_model_updates.id = :update_id AND campaign_community_model_updates.campaign_id = :campaign_id '
            . 'AND EXISTS (SELECT 1 FROM effective_client_access AS eca WHERE eca.client_id = clients.id AND eca.user_id = :user_id) AND campaign_community_model_updates.status = :status'
        );
        if (!Database::isMySql()) {
            $statement = Database::connection()->prepare(
                'UPDATE campaign_community_model_updates SET connector_job_id = :connector_job_id '
                . 'WHERE id = :update_id AND campaign_id = :campaign_id AND status = :status '
                . 'AND campaign_id IN (SELECT campaigns.id FROM campaigns INNER JOIN clients ON clients.id = campaigns.client_id WHERE EXISTS (SELECT 1 FROM effective_client_access AS eca WHERE eca.client_id = clients.id AND eca.user_id = :user_id))'
            );
        }
        $statement->execute([
            'connector_job_id' => $connectorJobId,
            'update_id' => $updateId,
            'campaign_id' => $campaignId,
            'user_id' => $userId,
            'status' => 'scheduled',
        ]);
        return $statement->rowCount() === 1;
    }

    /**
     * Returns schedules that can still be cancelled before a newer model edit.
     * The caller cancels the connector jobs first, then marks each local record.
     *
     * @return list<array{id: int, connector_job_id: string, status: string}>
     */
    public static function pendingCommunityTemplateUpdatesForReplacement(int $campaignId, int $userId): array
    {
        $statement = Database::connection()->prepare(
            'SELECT campaign_community_model_updates.id, campaign_community_model_updates.connector_job_id, campaign_community_model_updates.status '
            . 'FROM campaign_community_model_updates '
            . 'INNER JOIN campaigns ON campaigns.id = campaign_community_model_updates.campaign_id '
            . 'INNER JOIN clients ON clients.id = campaigns.client_id '
            . 'WHERE campaign_community_model_updates.campaign_id = :campaign_id AND EXISTS (SELECT 1 FROM effective_client_access AS eca WHERE eca.client_id = clients.id AND eca.user_id = :user_id) '
            . "AND campaign_community_model_updates.status IN ('scheduled', 'retrying', 'sending', 'unconfirmed') "
            . "AND campaign_community_model_updates.connector_job_id IS NOT NULL AND campaign_community_model_updates.connector_job_id <> '' "
            . 'ORDER BY campaign_community_model_updates.id ASC'
        );
        $statement->execute(['campaign_id' => $campaignId, 'user_id' => $userId]);
        /** @var list<array{id: int, connector_job_id: string, status: string}> $updates */
        $updates = $statement->fetchAll();
        return $updates;
    }

    public static function cancelPendingCommunityTemplateUpdateForUser(int $updateId, int $campaignId, int $userId): bool
    {
        $statement = Database::connection()->prepare(
            'UPDATE campaign_community_model_updates '
            . 'INNER JOIN campaigns ON campaigns.id = campaign_community_model_updates.campaign_id '
            . 'INNER JOIN clients ON clients.id = campaigns.client_id '
            . "SET campaign_community_model_updates.status = 'cancelled', campaign_community_model_updates.completed_at = CURRENT_TIMESTAMP, "
            . "campaign_community_model_updates.last_error = 'Substituído por uma alteração mais recente do modelo.' "
            . 'WHERE campaign_community_model_updates.id = :update_id AND campaign_community_model_updates.campaign_id = :campaign_id '
            . "AND campaign_community_model_updates.status IN ('scheduled', 'retrying') AND EXISTS (SELECT 1 FROM effective_client_access AS eca WHERE eca.client_id = clients.id AND eca.user_id = :user_id)"
        );
        if (!Database::isMySql()) {
            $statement = Database::connection()->prepare(
                "UPDATE campaign_community_model_updates SET status = 'cancelled', completed_at = CURRENT_TIMESTAMP, "
                . "last_error = 'Substituído por uma alteração mais recente do modelo.' "
                . 'WHERE id = :update_id AND campaign_id = :campaign_id AND status IN (\'scheduled\', \'retrying\') '
                . 'AND campaign_id IN (SELECT campaigns.id FROM campaigns INNER JOIN clients ON clients.id = campaigns.client_id WHERE EXISTS (SELECT 1 FROM effective_client_access AS eca WHERE eca.client_id = clients.id AND eca.user_id = :user_id))'
            );
        }
        $statement->execute(['update_id' => $updateId, 'campaign_id' => $campaignId, 'user_id' => $userId]);
        return $statement->rowCount() === 1;
    }

    public static function failScheduledCommunityTemplateUpdate(int $updateId, int $campaignId, int $userId): void
    {
        $statement = Database::connection()->prepare(
            'UPDATE campaign_community_model_updates '
            . 'INNER JOIN campaigns ON campaigns.id = campaign_community_model_updates.campaign_id '
            . 'INNER JOIN clients ON clients.id = campaigns.client_id '
            . "SET campaign_community_model_updates.status = 'failed', campaign_community_model_updates.completed_at = CURRENT_TIMESTAMP "
            . 'WHERE campaign_community_model_updates.id = :update_id AND campaign_community_model_updates.campaign_id = :campaign_id AND EXISTS (SELECT 1 FROM effective_client_access AS eca WHERE eca.client_id = clients.id AND eca.user_id = :user_id)'
        );
        if (!Database::isMySql()) {
            $statement = Database::connection()->prepare(
                "UPDATE campaign_community_model_updates SET status = 'failed', completed_at = CURRENT_TIMESTAMP WHERE id = :update_id AND campaign_id = :campaign_id "
                . 'AND campaign_id IN (SELECT campaigns.id FROM campaigns INNER JOIN clients ON clients.id = campaigns.client_id WHERE EXISTS (SELECT 1 FROM effective_client_access AS eca WHERE eca.client_id = clients.id AND eca.user_id = :user_id))'
            );
        }
        $statement->execute(['update_id' => $updateId, 'campaign_id' => $campaignId, 'user_id' => $userId]);
    }

    /** @param array<string, mixed> $job */
    public static function synchronizeCommunityTemplateUpdateFromConnectorJob(string $connectionId, array $job): bool
    {
        $jobId = is_string($job['id'] ?? null) ? $job['id'] : '';
        $jobStatus = is_string($job['status'] ?? null) ? $job['status'] : '';
        if (!preg_match('/^[0-9a-f-]{36}$/i', $jobId)
            || !in_array($jobStatus, ['scheduled', 'retrying', 'sending', 'unconfirmed', 'completed', 'partially_completed', 'failed'], true)) {
            return false;
        }

        $pdo = Database::connection();
        $pdo->beginTransaction();
        try {
            $owned = $pdo->prepare(
                'SELECT campaign_community_model_updates.*, campaigns.id AS campaign_id, campaigns.community_template_revision FROM campaign_community_model_updates '
                . 'INNER JOIN campaigns ON campaigns.id = campaign_community_model_updates.campaign_id '
                . 'INNER JOIN whatsapp_accounts ON whatsapp_accounts.id = campaigns.whatsapp_account_id '
                . 'WHERE campaign_community_model_updates.connector_job_id = :job_id AND whatsapp_accounts.connection_id = :connection_id LIMIT 1'
                . (Database::supportsForUpdate() ? ' FOR UPDATE' : '')
            );
            $owned->execute(['job_id' => $jobId, 'connection_id' => $connectionId]);
            $update = $owned->fetch();
            if (!is_array($update)) {
                $pdo->rollBack();
                return false;
            }

            $updateId = (int) $update['id'];
            $campaignId = (int) $update['campaign_id'];
            $storedStatus = (string) ($update['status'] ?? '');
            // Callbacks can be retried by the connector. A terminal, cancelled or
            // superseded local job must never re-apply an old model.
            if (in_array($storedStatus, ['completed', 'partially_completed', 'failed', 'cancelled', 'superseded'], true)) {
                $pdo->commit();
                return true;
            }

            $baseRevision = max(0, (int) ($update['base_template_revision'] ?? 0));
            $currentRevision = max(0, (int) ($update['community_template_revision'] ?? 0));
            if ($baseRevision !== $currentRevision) {
                $superseded = $pdo->prepare(
                    "UPDATE campaign_community_model_updates SET status = 'superseded', completed_at = CURRENT_TIMESTAMP, "
                    . "last_error = 'Uma edição mais recente do modelo substituiu este agendamento.' WHERE id = :id"
                );
                $superseded->execute(['id' => $updateId]);
                $pdo->commit();
                return true;
            }

            $attempts = max(0, min(99, (int) ($job['attempts'] ?? 0)));
            $nextAttemptAt = self::connectorDateToDatabase($job['nextAttemptAt'] ?? null);
            $lastError = is_string($job['lastError'] ?? null) ? substr($job['lastError'], 0, 255) : null;
            $terminal = in_array($jobStatus, ['completed', 'partially_completed', 'failed'], true);
            $state = $pdo->prepare(
                'UPDATE campaign_community_model_updates SET status = :status, attempt_count = :attempt_count, next_attempt_at = :next_attempt_at, '
                . 'last_error = :last_error, completed_at = CASE WHEN :terminal = 1 THEN CURRENT_TIMESTAMP ELSE NULL END WHERE id = :id'
            );
            // Observing an unchanged receipt must not mutate the source revision
            // used by model approvals. Still process per-community evidence below.
            $storedNextAttempt = self::connectorDateToDatabase($update['next_attempt_at'] ?? null);
            $stateChanged = $storedStatus !== $jobStatus
                || (int) ($update['attempt_count'] ?? 0) !== $attempts
                || $storedNextAttempt !== $nextAttemptAt
                || ($update['last_error'] ?? null) !== $lastError;
            if ($terminal || $stateChanged) {
                $state->execute([
                'status' => $jobStatus,
                'attempt_count' => $attempts,
                'next_attempt_at' => $nextAttemptAt,
                'last_error' => $lastError,
                'terminal' => $terminal ? 1 : 0,
                'id' => $updateId,
                ]);
            }

            $modelName = (string) $update['model_name'];
            $modelDescription = (string) $update['model_description'];
            $modelImagePath = is_string($update['model_image_path'] ?? null) ? $update['model_image_path'] : null;
            $instanceUpdate = $pdo->prepare(
                'UPDATE campaign_community_instances SET community_name = :community_name, community_description = :community_description '
                . ($modelImagePath !== null ? ', community_image_path = :community_image_path ' : '')
                . 'WHERE campaign_id = :campaign_id AND community_jid = :community_jid'
            );
            $results = is_array($job['results'] ?? null) ? $job['results'] : [];
            foreach ($results as $result) {
                if (!is_array($result) || ($result['status'] ?? null) !== 'confirmed' || !is_string($result['communityId'] ?? null)) {
                    continue;
                }
                $instance = $pdo->prepare(
                    'SELECT community_sequence FROM campaign_community_instances WHERE campaign_id = :campaign_id AND community_jid = :community_jid LIMIT 1'
                );
                $instance->execute(['campaign_id' => $campaignId, 'community_jid' => $result['communityId']]);
                $sequence = $instance->fetchColumn();
                if ($sequence === false) {
                    continue;
                }
                $parameters = [
                    'community_name' => self::numberedCommunityModelName($modelName, (int) $sequence),
                    'community_description' => $modelDescription,
                    'campaign_id' => $campaignId,
                    'community_jid' => $result['communityId'],
                ];
                if ($modelImagePath !== null) {
                    $parameters['community_image_path'] = $modelImagePath;
                }
                $instanceUpdate->execute($parameters);
            }

            if ($jobStatus === 'completed') {
                $campaignUpdate = $pdo->prepare(
                    'UPDATE campaigns SET community_name = :community_name, community_description = :community_description '
                    . ($modelImagePath !== null ? ', community_image_path = :community_image_path ' : '')
                    . ', community_template_revision = community_template_revision + 1 '
                    . 'WHERE id = :campaign_id AND community_template_revision = :base_template_revision'
                );
                $parameters = [
                    'community_name' => $modelName,
                    'community_description' => $modelDescription,
                    'campaign_id' => $campaignId,
                    'base_template_revision' => $baseRevision,
                ];
                if ($modelImagePath !== null) {
                    $parameters['community_image_path'] = $modelImagePath;
                }
                $campaignUpdate->execute($parameters);
                if ($campaignUpdate->rowCount() !== 1) {
                    throw new LogicException('A revisão do modelo mudou durante a sincronização agendada.');
                }
            }

            $pdo->commit();
            return true;
        } catch (Throwable $exception) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $exception;
        }
    }

    private static function numberedCommunityModelName(string $modelName, int $sequence): string
    {
        $baseName = preg_replace('/\s+#\d+\s*$/u', '', trim($modelName));
        return trim(is_string($baseName) ? $baseName : $modelName) . ' #' . max(1, $sequence);
    }

    /** @param array{announce: bool, locked: bool, memberAddMode: string, joinApproval: string, generalChatEnabled: bool, groupCreationMode: string} $settings */
    public static function updateCommunityConfiguration(int $campaignId, int $userId, int $capacity, array $settings, ?string $modelOperationId = null, ?string $configurationOperationId = null): bool
    {
        return self::withWelcomeBarrier($campaignId, static fn (): bool => self::persistCommunityConfiguration($campaignId, $userId, $capacity, $settings), $modelOperationId, $configurationOperationId);
    }

    private static function persistCommunityConfiguration(int $campaignId, int $userId, int $capacity, array $settings): bool
    {
        $encodedSettings = json_encode($settings, JSON_THROW_ON_ERROR);
        if (Database::isMySql()) {
            $statement = Database::connection()->prepare(
                'UPDATE campaigns INNER JOIN clients ON clients.id = campaigns.client_id SET campaigns.group_capacity = :capacity, campaigns.community_settings = :settings '
                . 'WHERE campaigns.id = :campaign_id AND EXISTS (SELECT 1 FROM effective_client_access AS eca WHERE eca.client_id = clients.id AND eca.user_id = :user_id)'
            );
        } else {
            $statement = Database::connection()->prepare(
                'UPDATE campaigns SET group_capacity = :capacity, community_settings = :settings WHERE id = :campaign_id '
                . 'AND client_id IN (SELECT client_id FROM effective_client_access WHERE user_id = :user_id)'
            );
        }
        $statement->execute(['capacity' => $capacity, 'settings' => $encodedSettings, 'campaign_id' => $campaignId, 'user_id' => $userId]);
        return $statement->rowCount() === 1 || self::forUser($campaignId, $userId) !== false;
    }

    public static function updateWelcomeAutomation(int $campaignId, int $userId, string $privateMessage, string $fullMessage, ?string $privateImagePath, ?string $fullImagePath, bool $sendPrivate, bool $sendOnFull, bool $disableFullReplies, ?string $mcpApprovalId = null): bool
    {
        $pdo = Database::connection();
        $ownsTransaction = !$pdo->inTransaction();
        if ($ownsTransaction) {
            $pdo->beginTransaction();
        }
        try {
            $lock = $pdo->prepare('SELECT wa.connection_id FROM whatsapp_accounts wa INNER JOIN campaigns c '
                . 'ON c.whatsapp_account_id=wa.id WHERE c.id=:id'
                . (Database::supportsForUpdate() ? ' FOR UPDATE' : ''));
            $lock->execute(['id' => $campaignId]);
            $connectionId = $lock->fetchColumn();
            if (!is_string($connectionId)) {
                if ($ownsTransaction) {
                    $pdo->commit();
                } return false;
            }
            CampaignModelWorkflow::assertAvailable($pdo, $campaignId);
            CampaignWhatsAppAccountRepository::assertWelcomeConfigurationAvailable($pdo, rtrim($connectionId), $mcpApprovalId);
            $result = self::persistWelcomeAutomation(
                $campaignId,
                $userId,
                $privateMessage,
                $fullMessage,
                $privateImagePath,
                $fullImagePath,
                $sendPrivate,
                $sendOnFull,
                $disableFullReplies
            );
            if ($ownsTransaction) {
                $pdo->commit();
            }
            return $result;
        } catch (Throwable $error) {
            if ($ownsTransaction && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $error;
        }
    }

    private static function persistWelcomeAutomation(int $campaignId, int $userId, string $privateMessage, string $fullMessage, ?string $privateImagePath, ?string $fullImagePath, bool $sendPrivate, bool $sendOnFull, bool $disableFullReplies): bool
    {
        $legacyMessage = $sendPrivate ? $privateMessage : $fullMessage;
        if (Database::isMySql()) {
            $statement = Database::connection()->prepare(
                'UPDATE campaigns INNER JOIN clients ON clients.id = campaigns.client_id '
                . 'SET campaigns.message_text = :legacy_message, campaigns.welcome_private_enabled = :welcome_private_enabled, '
                . 'campaigns.welcome_full_enabled = :welcome_full_enabled, campaigns.welcome_full_disable_replies = :welcome_full_disable_replies, campaigns.welcome_private_message = :welcome_private_message, '
                . 'campaigns.welcome_full_message = :welcome_full_message, campaigns.welcome_private_image_path = :welcome_private_image_path, '
                . 'campaigns.welcome_full_image_path = :welcome_full_image_path WHERE campaigns.id = :campaign_id AND EXISTS (SELECT 1 FROM effective_client_access AS eca WHERE eca.client_id = clients.id AND eca.user_id = :user_id)'
            );
        } else {
            $statement = Database::connection()->prepare(
                'UPDATE campaigns SET message_text = :legacy_message, welcome_private_enabled = :welcome_private_enabled, '
                . 'welcome_full_enabled = :welcome_full_enabled, welcome_full_disable_replies = :welcome_full_disable_replies, welcome_private_message = :welcome_private_message, '
                . 'welcome_full_message = :welcome_full_message, welcome_private_image_path = :welcome_private_image_path, '
                . 'welcome_full_image_path = :welcome_full_image_path WHERE id = :campaign_id '
                . 'AND client_id IN (SELECT client_id FROM effective_client_access WHERE user_id = :user_id)'
            );
        }
        $statement->execute([
            'legacy_message' => $legacyMessage,
            'welcome_private_enabled' => $sendPrivate ? 1 : 0,
            'welcome_full_enabled' => $sendOnFull ? 1 : 0,
            'welcome_full_disable_replies' => $sendOnFull && $disableFullReplies ? 1 : 0,
            'welcome_private_message' => $privateMessage,
            'welcome_full_message' => $fullMessage,
            'welcome_private_image_path' => $privateImagePath,
            'welcome_full_image_path' => $fullImagePath,
            'campaign_id' => $campaignId,
            'user_id' => $userId,
        ]);
        return $statement->rowCount() === 1 || self::forUser($campaignId, $userId) !== false;
    }

    /** Restore the exact snapshot of an authenticated approval, even if its grant/access was revoked. */
    public static function restoreUnstartedWelcome(array $request, array $previous): void
    {
        $pdo = Database::connection();
        if (!$pdo->inTransaction() || $request['status'] !== 'queued' || $request['connector_revision'] !== null) {
            throw new LogicException('Restauração exige intenção não iniciada e bloqueada.');
        }
        $q = $pdo->prepare('SELECT * FROM campaigns WHERE id=? AND client_id=?'.(Database::supportsForUpdate() ? ' FOR UPDATE' : ''));
        $q->execute([(int)$request['campaign_id'],(int)$request['client_id']]);
        $campaign = $q->fetch();
        $desired = json_decode($request['desired_json'], true, 32, JSON_THROW_ON_ERROR);
        if (!is_array($campaign) || rtrim((string)$request['connection_id']) !== $previous['connection_id']) {
            throw new DomainException('Recurso da restauração mudou.');
        }
        foreach (['private','full'] as $channel) {
            if ((string)$campaign['welcome_'.$channel.'_message'] !== $desired[$channel.'_message']
                || $campaign['welcome_'.$channel.'_image_path'] !== $desired[$channel.'_image_path']) {
                throw new DomainException('Configuração mudou; não sobrescrever durante restauração.');
            }
        }
        if (((int)$campaign['welcome_private_enabled'] === 1) !== $desired['send_private']
            || ((int)$campaign['welcome_full_enabled'] === 1) !== $desired['send_on_full']
            || ((int)$campaign['welcome_full_disable_replies'] === 1) !== ($desired['send_on_full'] && $desired['disable_full_replies'])) {
            throw new DomainException('Ativação mudou; não sobrescrever durante restauração.');
        }
        $pdo->prepare('UPDATE campaigns SET message_text=?,welcome_private_message=?,welcome_full_message=?,welcome_private_image_path=?,welcome_full_image_path=?,'
            .'welcome_private_enabled=?,welcome_full_enabled=?,welcome_full_disable_replies=? WHERE id=? AND client_id=?')
            ->execute([$previous['legacy_message'],$previous['raw_private_message'],$previous['raw_full_message'],
                $previous['private_image_path'],$previous['full_image_path'],$previous['send_private'] ? 1 : 0,$previous['send_on_full'] ? 1 : 0,
                $previous['disable_full_replies'] ? 1 : 0,(int)$request['campaign_id'],(int)$request['client_id']]);
    }

    /**
     * Returns the effective welcome automations for one connector session.
     *
     * @return list<array{campaignId: int, privateMessage: string, fullMessage: string, privateImagePath: ?string, fullImagePath: ?string, sendPrivate: bool, sendOnFull: bool, disableFullReplies: bool, capacity: int, communityIds: list<string>}>
     */
    public static function welcomeAutomationsForConnection(string $connectionId): array
    {
        $statement = Database::connection()->prepare(
            'SELECT campaigns.id AS campaign_id, campaigns.message_text, campaigns.welcome_private_message, campaigns.welcome_full_message, campaigns.welcome_private_image_path, campaigns.welcome_full_image_path, '
            . 'campaigns.welcome_private_enabled, campaigns.welcome_full_enabled, campaigns.welcome_full_disable_replies, '
            . 'campaigns.group_capacity, campaign_community_instances.community_jid '
            . 'FROM campaigns '
            . 'INNER JOIN whatsapp_accounts ON whatsapp_accounts.id = campaigns.whatsapp_account_id '
            . 'INNER JOIN campaign_community_instances ON campaign_community_instances.campaign_id = campaigns.id '
            . "AND campaign_community_instances.status IN ('active', 'full') "
            . 'WHERE '.CampaignOperationalState::sqlPredicate().' AND whatsapp_accounts.connection_id = :connection_id AND campaigns.structure_type = :structure_type '
            . "AND campaigns.status = 'active' "
            . "AND ((campaigns.welcome_private_enabled = TRUE AND (COALESCE(campaigns.welcome_private_message, campaigns.message_text) <> '' OR campaigns.welcome_private_image_path IS NOT NULL)) "
            . "OR (campaigns.welcome_full_enabled = TRUE AND (COALESCE(campaigns.welcome_full_message, campaigns.message_text) <> '' OR campaigns.welcome_full_image_path IS NOT NULL))) "
            . 'AND campaign_community_instances.community_jid IS NOT NULL AND campaign_community_instances.community_jid <> \'\' '
            . 'ORDER BY campaigns.id ASC, campaign_community_instances.community_sequence ASC'
        );
        $statement->execute(['connection_id' => $connectionId, 'structure_type' => 'community']);

        /** @var array<int, array{campaignId: int, privateMessage: string, fullMessage: string, privateImagePath: ?string, fullImagePath: ?string, sendPrivate: bool, sendOnFull: bool, disableFullReplies: bool, capacity: int, communityIds: list<string>}> $rules */
        $rules = [];
        foreach ($statement->fetchAll() as $row) {
            $campaignId = (int) ($row['campaign_id'] ?? 0);
            $communityId = is_string($row['community_jid'] ?? null) ? $row['community_jid'] : '';
            if ($campaignId < 1 || preg_match('/^[0-9-]{8,96}@g\.us$/', $communityId) !== 1) {
                continue;
            }
            if (!isset($rules[$campaignId])) {
                $rules[$campaignId] = [
                    'campaignId' => $campaignId,
                    'privateMessage' => (string) (($row['welcome_private_message'] ?? null) ?: ($row['message_text'] ?? '')),
                    'fullMessage' => (string) (($row['welcome_full_message'] ?? null) ?: ($row['message_text'] ?? '')),
                    'privateImagePath' => is_string($row['welcome_private_image_path'] ?? null) && $row['welcome_private_image_path'] !== '' ? $row['welcome_private_image_path'] : null,
                    'fullImagePath' => is_string($row['welcome_full_image_path'] ?? null) && $row['welcome_full_image_path'] !== '' ? $row['welcome_full_image_path'] : null,
                    'sendPrivate' => (int) ($row['welcome_private_enabled'] ?? 0) === 1,
                    'sendOnFull' => (int) ($row['welcome_full_enabled'] ?? 0) === 1,
                    'disableFullReplies' => (int) ($row['welcome_full_disable_replies'] ?? 0) === 1,
                    'capacity' => max(10, min(10_000, (int) ($row['group_capacity'] ?? 200))),
                    'communityIds' => [],
                ];
            }
            $rules[$campaignId]['communityIds'][] = $communityId;
        }

        return array_values($rules);
    }

    /** @return list<array<string, mixed>> */
    public static function communityInstancesForUser(int $campaignId, int $userId): array
    {
        $statement = Database::connection()->prepare(
            'SELECT campaign_community_instances.*, campaign_engagement_community_aggregates.average_score AS engagement_score, '
            . 'campaign_engagement_community_aggregates.participant_count AS engagement_participant_count FROM campaign_community_instances '
            . 'INNER JOIN campaigns ON campaigns.id = campaign_community_instances.campaign_id '
            . 'INNER JOIN clients ON clients.id = campaigns.client_id '
            . 'LEFT JOIN campaign_engagement_community_aggregates ON campaign_engagement_community_aggregates.campaign_id=campaigns.id '
            . 'AND campaign_engagement_community_aggregates.community_instance_id=campaign_community_instances.id '
            . "WHERE campaign_community_instances.campaign_id = :campaign_id AND campaign_community_instances.status <> 'detached' "
            . 'AND EXISTS (SELECT 1 FROM effective_client_access AS eca WHERE eca.client_id = clients.id AND eca.user_id = :user_id) '
            . 'ORDER BY campaign_community_instances.community_sequence ASC'
        );
        $statement->execute(['campaign_id' => $campaignId, 'user_id' => $userId]);
        return $statement->fetchAll();
    }

    /** @return list<array<string, mixed>> */
    public static function communityInstancesForMcpTargets(int $campaignId, int $userId): array
    {
        $statement = Database::connection()->prepare(
            'SELECT campaign_community_instances.id, campaign_community_instances.community_name, '
            . 'campaign_community_instances.community_sequence, campaign_community_instances.status, '
            . 'campaign_community_instances.member_count, campaign_community_instances.community_jid, '
            . 'campaign_community_instances.import_progress FROM campaign_community_instances '
            . 'INNER JOIN campaigns ON campaigns.id = campaign_community_instances.campaign_id '
            . 'INNER JOIN clients ON clients.id = campaigns.client_id '
            . "WHERE campaign_community_instances.campaign_id = :campaign_id AND campaign_community_instances.status <> 'detached' "
            . 'AND EXISTS (SELECT 1 FROM effective_client_access AS eca WHERE eca.client_id = clients.id AND eca.user_id = :user_id) '
            . 'ORDER BY campaign_community_instances.community_sequence ASC'
        );
        $statement->execute(['campaign_id' => $campaignId, 'user_id' => $userId]);
        return $statement->fetchAll();
    }

    /** @return array<string, mixed>|false */
    public static function communityInstanceForUser(int $instanceId, int $campaignId, int $userId): array|false
    {
        $statement = Database::connection()->prepare(
            'SELECT campaign_community_instances.* FROM campaign_community_instances '
            . 'INNER JOIN campaigns ON campaigns.id = campaign_community_instances.campaign_id '
            . 'INNER JOIN clients ON clients.id = campaigns.client_id '
            . "WHERE campaign_community_instances.id = :instance_id AND campaign_community_instances.campaign_id = :campaign_id AND campaign_community_instances.status <> 'detached' "
            . 'AND EXISTS (SELECT 1 FROM effective_client_access AS eca WHERE eca.client_id = clients.id AND eca.user_id = :user_id) LIMIT 1'
        );
        $statement->execute(['instance_id' => $instanceId, 'campaign_id' => $campaignId, 'user_id' => $userId]);
        return $statement->fetch();
    }

    public static function updateCommunityInstanceInviteForUser(int $instanceId, int $campaignId, int $userId, string $inviteUrl): bool
    {
        if (preg_match('#^https://chat\.whatsapp\.com/[A-Za-z0-9_-]{8,64}$#D', $inviteUrl) !== 1) {
            throw new LogicException('O WhatsApp não retornou um convite válido.');
        }

        $community = self::communityInstanceForUser($instanceId, $campaignId, $userId);
        if (!is_array($community)
            || !in_array((string) ($community['status'] ?? ''), ['active', 'full'], true)
            || !is_string($community['community_jid'] ?? null)
            || $community['community_jid'] === '') {
            return false;
        }

        $statement = Database::connection()->prepare(
            "UPDATE campaign_community_instances SET invite_url = :invite_url WHERE id = :instance_id AND campaign_id = :campaign_id AND status IN ('active','full') "
            . 'AND campaign_id IN (SELECT campaigns.id FROM campaigns INNER JOIN clients ON clients.id = campaigns.client_id '
            . 'WHERE EXISTS (SELECT 1 FROM effective_client_access AS eca WHERE eca.client_id = clients.id AND eca.user_id = :user_id))'
        );
        $statement->execute([
            'invite_url' => $inviteUrl,
            'instance_id' => $instanceId,
            'campaign_id' => $campaignId,
            'user_id' => $userId,
        ]);

        $catalog = Database::connection()->prepare(
            'UPDATE whatsapp_group_catalog SET invite_url = :invite_url, updated_at = CURRENT_TIMESTAMP '
            . "WHERE entity_type = 'community' AND group_jid = :community_jid AND whatsapp_account_id IN ("
            . 'SELECT whatsapp_accounts.id FROM whatsapp_accounts INNER JOIN campaigns ON campaigns.client_id = whatsapp_accounts.client_id '
            . 'WHERE campaigns.id = :campaign_id AND EXISTS (SELECT 1 FROM effective_client_access AS eca '
            . 'WHERE eca.client_id = campaigns.client_id AND eca.user_id = :user_id))'
        );
        $catalog->execute([
            'invite_url' => $inviteUrl,
            'community_jid' => (string) $community['community_jid'],
            'campaign_id' => $campaignId,
            'user_id' => $userId,
        ]);

        if ($statement->rowCount() === 1) {
            return true;
        }

        $updated = self::communityInstanceForUser($instanceId, $campaignId, $userId);
        return is_array($updated) && (string) ($updated['invite_url'] ?? '') === $inviteUrl;
    }

    /**
     * Stores a signed WhatsApp participant event without retaining the
     * participant's phone number or WhatsApp identifier in plain text.
     *
     * The Community member count is a local cache fed by real-time Baileys
     * events and periodic reconciliation. Individual add/remove events retain
     * only an HMAC hash, so reports remain useful without storing phone data.
     */
    public static function recordCommunityMemberEventFromConnector(
        string $connectionId,
        string $communityJid,
        string $groupJid,
        ?string $groupName,
        ?string $participantJid,
        string $eventType,
        int $memberCount,
        \DateTimeImmutable $occurredAt,
    ): bool {
        $lookup = Database::connection()->prepare(
            'SELECT campaigns.id AS campaign_id, campaign_community_instances.id AS community_instance_id '
            . 'FROM campaigns '
            . 'INNER JOIN whatsapp_accounts ON whatsapp_accounts.id = campaigns.whatsapp_account_id '
            . 'INNER JOIN campaign_community_instances ON campaign_community_instances.campaign_id = campaigns.id '
            . 'WHERE whatsapp_accounts.connection_id = :connection_id AND campaign_community_instances.community_jid = :community_jid LIMIT 1'
        );
        $lookup->execute(['connection_id' => $connectionId, 'community_jid' => $communityJid]);
        $target = $lookup->fetch();
        if (!is_array($target)) {
            return false;
        }

        $memberUpdate = Database::connection()->prepare(
            'UPDATE campaign_community_instances SET member_count = :member_count, last_members_checked_at = CURRENT_TIMESTAMP '
            . 'WHERE id = :instance_id'
        );
        $memberUpdate->execute([
            'member_count' => max(0, min(65_535, $memberCount)),
            'instance_id' => (int) $target['community_instance_id'],
        ]);

        if (!in_array($eventType, ['add', 'remove'], true) || $participantJid === null || $participantJid === '') {
            return true;
        }

        $timestamp = $occurredAt->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s');
        $participantHash = hash_hmac('sha256', strtolower($participantJid), Config::appKey());
        // The connector retries a callback with the same payload when needed.
        // This deterministic key keeps that retry from inflating the rate.
        $eventKey = hash_hmac(
            'sha256',
            implode('|', [$connectionId, $communityJid, $groupJid, $participantHash, $eventType, $timestamp]),
            Config::appKey(),
        );
        $memberEventSql = match (Database::driver()) {
            'mysql' => 'INSERT IGNORE INTO campaign_community_member_events ',
            'pgsql' => 'INSERT INTO campaign_community_member_events ',
            default => 'INSERT OR IGNORE INTO campaign_community_member_events ',
        };
        $memberEventSql .= '(campaign_id, community_instance_id, community_jid, group_jid, group_name, participant_hash, event_type, event_key, occurred_at) '
            . 'VALUES (:campaign_id, :community_instance_id, :community_jid, :group_jid, :group_name, :participant_hash, :event_type, :event_key, :occurred_at)';
        if (Database::isPostgreSql()) {
            $memberEventSql .= ' ON CONFLICT (event_key) DO NOTHING';
        }
        $insert = Database::connection()->prepare($memberEventSql);
        $insert->execute([
            'campaign_id' => (int) $target['campaign_id'],
            'community_instance_id' => (int) $target['community_instance_id'],
            'community_jid' => $communityJid,
            'group_jid' => $groupJid,
            'group_name' => $groupName,
            'participant_hash' => $participantHash,
            'event_type' => $eventType,
            'event_key' => $eventKey,
            'occurred_at' => $timestamp,
        ]);

        return true;
    }

    /** @return list<string> */
    public static function activeCommunityJidsForConnector(string $connectionId): array
    {
        $statement = Database::connection()->prepare(
            'SELECT campaign_community_instances.community_jid FROM campaign_community_instances '
            . 'INNER JOIN campaigns ON campaigns.id = campaign_community_instances.campaign_id '
            . 'INNER JOIN whatsapp_accounts ON whatsapp_accounts.id = campaigns.whatsapp_account_id '
            . 'WHERE whatsapp_accounts.connection_id = :connection_id '
            . "AND campaign_community_instances.status IN ('active', 'full') "
            . 'AND campaign_community_instances.community_jid IS NOT NULL '
            . 'ORDER BY campaign_community_instances.id ASC'
        );
        $statement->execute(['connection_id' => $connectionId]);
        return array_values(array_filter(
            $statement->fetchAll(\PDO::FETCH_COLUMN),
            static fn (mixed $communityJid): bool => is_string($communityJid) && $communityJid !== ''
        ));
    }

    /**
     * @return array{members: int, departures: int, period_days: int, communities: array<int, array{members: int, departures: int, evasion_rate: float}>}
     */
    public static function communityLiveMetricsForUser(int $campaignId, int $userId, int $days = 30): array
    {
        $periodDays = max(1, min(365, $days));
        $cutoff = (new \DateTimeImmutable('now', new \DateTimeZone('UTC')))
            ->modify('-' . $periodDays . ' days')
            ->format('Y-m-d H:i:s');
        $statement = Database::connection()->prepare(
            'SELECT campaign_community_instances.id AS community_instance_id, campaign_community_instances.member_count, '
            . 'campaign_community_instances.last_members_checked_at, '
            . 'COUNT(campaign_community_member_events.id) AS departures '
            . 'FROM campaign_community_instances '
            . 'INNER JOIN campaigns ON campaigns.id = campaign_community_instances.campaign_id '
            . 'INNER JOIN clients ON clients.id = campaigns.client_id '
            . "LEFT JOIN campaign_community_member_events ON campaign_community_member_events.community_instance_id = campaign_community_instances.id "
            . "AND campaign_community_member_events.event_type = 'remove' AND campaign_community_member_events.occurred_at >= :cutoff "
            . 'WHERE campaign_community_instances.campaign_id = :campaign_id AND EXISTS (SELECT 1 FROM effective_client_access AS eca WHERE eca.client_id = clients.id AND eca.user_id = :user_id) '
            . "AND campaign_community_instances.status IN ('active', 'full') "
            . 'GROUP BY campaign_community_instances.id, campaign_community_instances.member_count, campaign_community_instances.last_members_checked_at '
            . 'ORDER BY campaign_community_instances.community_sequence ASC'
        );
        $statement->execute(['cutoff' => $cutoff, 'campaign_id' => $campaignId, 'user_id' => $userId]);

        $members = 0;
        $departures = 0;
        $communities = [];
        $unchecked = [];
        foreach ($statement->fetchAll() as $community) {
            $instanceId = (int) ($community['community_instance_id'] ?? 0);
            if ($instanceId <= 0) {
                continue;
            }
            // A Community never counted (just created or imported) has no cached size yet;
            // reporting 0 would look real. The browser reads these from WhatsApp instead.
            if (($community['last_members_checked_at'] ?? null) === null) {
                $unchecked[] = $instanceId;
                continue;
            }
            $communityMembers = max(0, (int) ($community['member_count'] ?? 0));
            $communityDepartures = max(0, (int) ($community['departures'] ?? 0));
            $base = $communityMembers + $communityDepartures;
            $communities[$instanceId] = [
                'members' => $communityMembers,
                'departures' => $communityDepartures,
                'evasion_rate' => $base > 0 ? ($communityDepartures / $base) * 100 : 0.0,
            ];
            $members += $communityMembers;
            $departures += $communityDepartures;
        }

        return [
            'members' => $members,
            'departures' => $departures,
            'period_days' => $periodDays,
            'communities' => $communities,
            'unchecked' => $unchecked,
        ];
    }

    public static function updateCommunityMemberCountForUser(int $instanceId, int $campaignId, int $userId, int $memberCount): void
    {
        $parameters = [
            'member_count' => max(0, min(65_535, $memberCount)),
            'instance_id' => $instanceId,
            'campaign_id' => $campaignId,
            'user_id' => $userId,
        ];
        $statement = Database::isMySql()
            ? Database::connection()->prepare(
                'UPDATE campaign_community_instances '
                . 'INNER JOIN campaigns ON campaigns.id = campaign_community_instances.campaign_id '
                . 'INNER JOIN clients ON clients.id = campaigns.client_id '
                . 'SET campaign_community_instances.member_count = :member_count, campaign_community_instances.last_members_checked_at = CURRENT_TIMESTAMP '
                . 'WHERE campaign_community_instances.id = :instance_id AND campaign_community_instances.campaign_id = :campaign_id '
                . 'AND EXISTS (SELECT 1 FROM effective_client_access AS eca WHERE eca.client_id = clients.id AND eca.user_id = :user_id)'
            )
            : Database::connection()->prepare(
                'UPDATE campaign_community_instances SET member_count = :member_count, last_members_checked_at = CURRENT_TIMESTAMP '
                . 'WHERE id = :instance_id AND campaign_id = :campaign_id '
                . 'AND campaign_id IN (SELECT campaigns.id FROM campaigns INNER JOIN clients ON clients.id = campaigns.client_id WHERE EXISTS (SELECT 1 FROM effective_client_access AS eca WHERE eca.client_id = clients.id AND eca.user_id = :user_id))'
            );
        $statement->execute($parameters);
    }

    /** @return array{departures: int, period_days: int} */
    public static function memberExitSummaryForUser(int $campaignId, int $userId, int $days = 30): array
    {
        $periodDays = max(1, min(365, $days));
        $cutoff = (new \DateTimeImmutable('now', new \DateTimeZone('UTC')))
            ->modify('-' . $periodDays . ' days')
            ->format('Y-m-d H:i:s');
        $statement = Database::connection()->prepare(
            'SELECT COUNT(*) FROM campaign_community_member_events '
            . 'INNER JOIN campaigns ON campaigns.id = campaign_community_member_events.campaign_id '
            . 'INNER JOIN clients ON clients.id = campaigns.client_id '
            . 'WHERE campaign_community_member_events.campaign_id = :campaign_id AND EXISTS (SELECT 1 FROM effective_client_access AS eca WHERE eca.client_id = clients.id AND eca.user_id = :user_id) '
            . 'AND campaign_community_member_events.event_type = :event_type AND campaign_community_member_events.occurred_at >= :cutoff'
        );
        $statement->execute([
            'campaign_id' => $campaignId,
            'user_id' => $userId,
            'event_type' => 'remove',
            'cutoff' => $cutoff,
        ]);

        return ['departures' => (int) $statement->fetchColumn(), 'period_days' => $periodDays];
    }

    /** @return array{departures: int, period_days: int} */
    public static function memberExitSummaryForCommunityInstance(int $instanceId, int $campaignId, int $userId, int $days = 30): array
    {
        $periodDays = max(1, min(365, $days));
        $cutoff = (new \DateTimeImmutable('now', new \DateTimeZone('UTC')))
            ->modify('-' . $periodDays . ' days')
            ->format('Y-m-d H:i:s');
        $statement = Database::connection()->prepare(
            'SELECT COUNT(*) FROM campaign_community_member_events '
            . 'INNER JOIN campaigns ON campaigns.id = campaign_community_member_events.campaign_id '
            . 'INNER JOIN clients ON clients.id = campaigns.client_id '
            . 'WHERE campaign_community_member_events.community_instance_id = :instance_id '
            . 'AND campaign_community_member_events.campaign_id = :campaign_id AND EXISTS (SELECT 1 FROM effective_client_access AS eca WHERE eca.client_id = clients.id AND eca.user_id = :user_id) '
            . 'AND campaign_community_member_events.event_type = :event_type AND campaign_community_member_events.occurred_at >= :cutoff'
        );
        $statement->execute([
            'instance_id' => $instanceId,
            'campaign_id' => $campaignId,
            'user_id' => $userId,
            'event_type' => 'remove',
            'cutoff' => $cutoff,
        ]);

        return ['departures' => (int) $statement->fetchColumn(), 'period_days' => $periodDays];
    }

    public static function updateCommunityInstance(int $instanceId, int $campaignId, int $userId, string $name, string $description, ?string $imagePath): bool
    {
        $fields = 'campaign_community_instances.community_name = :community_name, campaign_community_instances.community_description = :community_description';
        $parameters = [
            'community_name' => $name,
            'community_description' => $description,
            'instance_id' => $instanceId,
            'campaign_id' => $campaignId,
            'user_id' => $userId,
        ];
        if ($imagePath !== null) {
            $fields .= ', campaign_community_instances.community_image_path = :community_image_path';
            $parameters['community_image_path'] = $imagePath;
        }

        $statement = Database::connection()->prepare(
            'UPDATE campaign_community_instances '
            . 'INNER JOIN campaigns ON campaigns.id = campaign_community_instances.campaign_id '
            . 'INNER JOIN clients ON clients.id = campaigns.client_id SET ' . $fields
            . " WHERE campaign_community_instances.id = :instance_id AND campaign_community_instances.campaign_id = :campaign_id AND campaign_community_instances.status <> 'detached' "
            . 'AND EXISTS (SELECT 1 FROM effective_client_access AS eca WHERE eca.client_id = clients.id AND eca.user_id = :user_id)'
        );
        if (!Database::isMySql()) {
            $fields = str_replace('campaign_community_instances.', '', $fields);
            $statement = Database::connection()->prepare(
                "UPDATE campaign_community_instances SET " . $fields . " WHERE id = :instance_id AND campaign_id = :campaign_id AND status <> 'detached' "
                . 'AND campaign_id IN (SELECT campaigns.id FROM campaigns INNER JOIN clients ON clients.id = campaigns.client_id WHERE EXISTS (SELECT 1 FROM effective_client_access AS eca WHERE eca.client_id = clients.id AND eca.user_id = :user_id))'
            );
        }
        $statement->execute($parameters);
        return $statement->rowCount() === 1 || self::communityInstanceForUser($instanceId, $campaignId, $userId) !== false;
    }

    /**
     * Removes only a Community-to-campaign link from the local registry.
     *
     * This method never calls WhatsApp: the Community continues to exist there.
     */
    /** @param ?array{community_jid:string,community_name:string,status:string,primary_jid:string} $expectedState */
    public static function removeCommunityFromCampaign(int $instanceId, int $campaignId, int $userId, ?int $replacementInstanceId = null, ?array $expectedState = null, ?Closure $beforeCommit = null): bool
    {
        $pdo = Database::connection();
        $pdo->beginTransaction();
        try {
            $campaignSql = 'SELECT campaigns.community_jid FROM campaigns INNER JOIN clients ON clients.id = campaigns.client_id '
                . 'WHERE campaigns.id = :campaign_id AND EXISTS (SELECT 1 FROM effective_client_access AS eca '
                . 'WHERE eca.client_id = clients.id AND eca.user_id = :user_id)';
            if (Database::supportsForUpdate()) {
                $campaignSql .= ' FOR UPDATE';
            }
            $campaignQuery = $pdo->prepare($campaignSql);
            $campaignQuery->execute(['campaign_id' => $campaignId, 'user_id' => $userId]);
            $campaign = $campaignQuery->fetch();
            if (!is_array($campaign)) {
                $pdo->rollBack();
                return false;
            }
            $instanceSql = 'SELECT community_jid, community_name, status FROM campaign_community_instances WHERE id = :instance_id AND campaign_id = :campaign_id';
            CampaignWhatsAppAccountRepository::assertNoPendingNumberAddition($pdo, $campaignId);
            if (Database::supportsForUpdate()) {
                $instanceSql .= ' FOR UPDATE';
            }
            $instanceQuery = $pdo->prepare($instanceSql);
            $instanceQuery->execute(['instance_id' => $instanceId, 'campaign_id' => $campaignId]);
            $instance = $instanceQuery->fetch();
            if (!is_array($instance) || in_array((string) $instance['status'], ['creating', 'detached'], true)) {
                $pdo->rollBack();
                return false;
            }
            $unfinished = $pdo->prepare('SELECT 1 FROM campaign_community_instances AS instance '
                . 'WHERE instance.id = :instance_id AND instance.campaign_id = :campaign_id '
                . "AND (instance.import_progress IS NOT NULL AND instance.import_progress <> 'completed' "
                . 'OR EXISTS (SELECT 1 FROM campaign_community_creation_operations AS operation '
                . "WHERE operation.campaign_id = instance.campaign_id AND operation.progress NOT IN ('completed','retired_uncertain') "
                . "AND (operation.instance_id = instance.id OR (operation.operation_kind = 'initial' "
                . 'AND instance.community_sequence = 1)))) LIMIT 1');
            $unfinished->execute(['instance_id' => $instanceId, 'campaign_id' => $campaignId]);
            if ($unfinished->fetchColumn() !== false) {
                $pdo->rollBack();
                return false;
            }
            if ($expectedState !== null) {
                foreach (['community_jid', 'community_name', 'status'] as $field) {
                    if (!hash_equals((string) $instance[$field], $expectedState[$field])) {
                        throw new DomainException('Comunidade alterada. Consulte-a novamente.');
                    }
                }
                if (!hash_equals((string) ($campaign['community_jid'] ?? ''), $expectedState['primary_jid'])) {
                    throw new DomainException('Comunidade principal alterada. Consulte a campanha novamente.');
                }
                if ($expectedState['community_jid'] === $expectedState['primary_jid']) {
                    throw new DomainException('A troca da comunidade principal não está disponível por esta ferramenta.');
                }
            }
            $isPrimary = is_string($instance['community_jid']) && $instance['community_jid'] !== ''
                && (string) $campaign['community_jid'] === $instance['community_jid'];
            if ($isPrimary) {
                // Existing campaign groups may physically belong to the former
                // WhatsApp parent, but their rows have no parent JID. Until that
                // relationship is modeled, reparenting them would be unsafe.
                $groups = $pdo->prepare('SELECT 1 FROM campaign_group_instances WHERE campaign_id = :campaign_id LIMIT 1');
                $groups->execute(['campaign_id' => $campaignId]);
                $updates = $pdo->prepare("SELECT 1 FROM campaign_community_model_updates WHERE campaign_id = :campaign_id AND status IN ('scheduled','retrying','sending','unconfirmed') LIMIT 1");
                $updates->execute(['campaign_id' => $campaignId]);
                if ($replacementInstanceId === null || $replacementInstanceId === $instanceId
                    || $groups->fetchColumn() !== false || $updates->fetchColumn() !== false) {
                    $pdo->rollBack();
                    return false;
                }
                $replacementSql = "SELECT community_jid FROM campaign_community_instances WHERE id = :replacement_id AND campaign_id = :campaign_id AND status IN ('active','full') AND community_jid IS NOT NULL";
                if (Database::supportsForUpdate()) {
                    $replacementSql .= ' FOR UPDATE';
                }
                $replacement = $pdo->prepare($replacementSql);
                $replacement->execute(['replacement_id' => $replacementInstanceId, 'campaign_id' => $campaignId]);
                $newPrimaryJid = $replacement->fetchColumn();
                if (!is_string($newPrimaryJid) || $newPrimaryJid === '') {
                    $pdo->rollBack();
                    return false;
                }
            } elseif ($replacementInstanceId !== null) {
                $pdo->rollBack();
                return false;
            }
            // Keep the instance ID and all historical foreign keys intact. Free
            // only the live JID so the same WhatsApp community can be imported
            // into another campaign without erasing its former history.
            $statement = $pdo->prepare(
                "UPDATE campaign_community_instances SET detached_community_jid = community_jid, community_jid = NULL, status = 'detached', detached_at = CURRENT_TIMESTAMP "
                . "WHERE id = :instance_id AND campaign_id = :campaign_id AND status NOT IN ('creating', 'detached') "
                . 'AND campaign_id IN (SELECT campaigns.id FROM campaigns INNER JOIN clients ON clients.id = campaigns.client_id '
                . 'WHERE EXISTS (SELECT 1 FROM effective_client_access AS eca WHERE eca.client_id = clients.id AND eca.user_id = :user_id)) '
                . 'AND NOT EXISTS (SELECT 1 FROM campaign_broadcast_targets AS target '
                . 'INNER JOIN campaign_broadcasts AS broadcast ON broadcast.id = target.broadcast_id '
                . "WHERE target.community_instance_id = :pending_instance_id AND broadcast.status IN ('scheduled', 'sending', 'retrying'))"
            );
            $statement->execute([
                'instance_id' => $instanceId,
                'pending_instance_id' => $instanceId,
                'campaign_id' => $campaignId,
                'user_id' => $userId,
            ]);
            if ($statement->rowCount() !== 1) {
                $pdo->rollBack();
                return false;
            }
            if ($isPrimary) {
                $reassign = $pdo->prepare('UPDATE campaigns SET community_jid = :new_jid WHERE id = :campaign_id AND community_jid = :old_jid');
                $reassign->execute(['new_jid' => $newPrimaryJid, 'campaign_id' => $campaignId, 'old_jid' => $instance['community_jid']]);
                if ($reassign->rowCount() !== 1) {
                    $pdo->rollBack();
                    return false;
                }
            }
            // A monitor is live configuration, not a historical observation.
            $monitor = $pdo->prepare('DELETE FROM campaign_contact_monitors WHERE campaign_id = :campaign_id AND community_instance_id = :instance_id');
            $monitor->execute(['campaign_id' => $campaignId, 'instance_id' => $instanceId]);
            if ($beforeCommit !== null) {
                $beforeCommit();
            }
            $pdo->commit();
            return true;
        } catch (Throwable $error) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $error;
        }
    }

    /**
     * @param list<int> $instanceIds
     * @return list<array{id: int, community_jid: string, community_name: string, community_sequence: int}>
     */
    public static function activeCommunityInstancesForBroadcast(int $campaignId, int $userId, array $instanceIds): array
    {
        $instanceIds = array_values(array_unique(array_filter($instanceIds, static fn (int $id): bool => $id > 0)));
        if ($instanceIds === []) {
            return [];
        }

        $placeholders = [];
        $parameters = ['campaign_id' => $campaignId, 'user_id' => $userId];
        foreach ($instanceIds as $index => $instanceId) {
            $placeholder = 'instance_' . $index;
            $placeholders[] = ':' . $placeholder;
            $parameters[$placeholder] = $instanceId;
        }

        $statement = Database::connection()->prepare(
            'SELECT campaign_community_instances.id, campaign_community_instances.community_jid, campaign_community_instances.community_name, campaign_community_instances.community_sequence '
            . 'FROM campaign_community_instances '
            . 'INNER JOIN campaigns ON campaigns.id = campaign_community_instances.campaign_id '
            . 'INNER JOIN clients ON clients.id = campaigns.client_id '
            . 'WHERE campaign_community_instances.campaign_id = :campaign_id AND EXISTS (SELECT 1 FROM effective_client_access AS eca WHERE eca.client_id = clients.id AND eca.user_id = :user_id) '
            . 'AND campaign_community_instances.id IN (' . implode(', ', $placeholders) . ') '
            . "AND campaign_community_instances.status IN ('active', 'full') "
            . "AND campaign_community_instances.community_jid IS NOT NULL AND campaign_community_instances.community_jid <> '' "
            . "AND (campaign_community_instances.import_progress IS NULL OR campaign_community_instances.import_progress = 'completed') "
            . 'AND NOT EXISTS (SELECT 1 FROM campaign_community_creation_operations AS operation '
            . "WHERE operation.campaign_id = campaign_community_instances.campaign_id AND operation.progress NOT IN ('completed','retired_uncertain') "
            . "AND (operation.instance_id = campaign_community_instances.id OR operation.operation_kind = 'initial')) "
            . 'ORDER BY campaign_community_instances.community_sequence ASC'
        );
        $statement->execute($parameters);
        /** @var list<array{id: int, community_jid: string, community_name: string, community_sequence: int}> $instances */
        $instances = $statement->fetchAll();
        return $instances;
    }

    /**
     * @param list<array{id: int, community_jid: string, community_name: string, community_sequence: int}> $instances
     */
    public static function createBroadcast(int $campaignId, int $userId, string $message, ?string $imagePath, string $deliveryMode, string $status, ?string $scheduledFor, array $instances, bool $disableReplies = false, ?array $pollOptions = null, ?int $pollSelectableCount = null, ?string $audioPath = null): int
    {
        if (!in_array($deliveryMode, ['now', 'scheduled', 'draft'], true)
            || !in_array($status, ['draft', 'scheduled', 'sending'], true)
            || $instances === []) {
            throw new LogicException('Os dados do disparo não são válidos.');
        }

        $message = trim($message);
        $imagePath = is_string($imagePath) && trim($imagePath) !== '' ? $imagePath : null;
        $audioPath = is_string($audioPath) && trim($audioPath) !== '' ? $audioPath : null;
        if ($audioPath !== null) {
            $resolvedAudioPath = ManagedMedia::resolveStoredPath($audioPath, 'campaign-voice-note-uploads');
            if ($resolvedAudioPath === null || strtolower(pathinfo($resolvedAudioPath, PATHINFO_EXTENSION)) !== 'ogg') {
                throw new LogicException('A mensagem de voz não está disponível ou não foi processada corretamente.');
            }
            $audioPath = $resolvedAudioPath;
        }
        if ($audioPath !== null && ($message !== '' || $imagePath !== null || $pollOptions !== null)) {
            throw new LogicException('A mensagem de voz deve ser enviada sozinha, sem texto, imagem ou enquete.');
        }
        if ($pollOptions === null && $audioPath === null && $message === '' && $imagePath === null) {
            throw new LogicException('Escreva uma mensagem, envie uma imagem ou adicione uma mensagem de voz.');
        }

        $pollOptionsJson = null;
        if ($pollOptions !== null) {
            $normalizedOptions = [];
            foreach ($pollOptions as $option) {
                $value = trim((string) $option);
                if ($value === '' || Security::stringLength($value) > 100 || in_array($value, $normalizedOptions, true)) {
                    throw new LogicException('As opções da enquete não são válidas.');
                }
                $normalizedOptions[] = $value;
            }
            if (count($normalizedOptions) < 2 || count($normalizedOptions) > 12
                || $pollSelectableCount === null || $pollSelectableCount < 1 || $pollSelectableCount > count($normalizedOptions)
                || $imagePath !== null || $audioPath !== null || $disableReplies) {
                throw new LogicException('Os dados da enquete não são válidos.');
            }
            $pollOptionsJson = json_encode($normalizedOptions, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
        } elseif ($pollSelectableCount !== null) {
            throw new LogicException('Os dados da enquete não são válidos.');
        }

        $pdo = Database::connection();
        $ownsTransaction = !$pdo->inTransaction();
        if ($ownsTransaction) {
            $pdo->beginTransaction();
        }
        try {
            if (self::ownedCampaignForUpdate($pdo, $campaignId, $userId) === false) {
                throw new LogicException('Esta campanha não está disponível.');
            }
            // The caller may have selected targets before a concurrent unlink.
            // Both paths lock the campaign row, then validate the live JID here.
            $liveInstances = self::activeCommunityInstancesForBroadcast(
                $campaignId,
                $userId,
                array_map(static fn (array $instance): int => (int) $instance['id'], $instances)
            );
            $liveById = [];
            foreach ($liveInstances as $live) {
                $liveById[(int) $live['id']] = (string) $live['community_jid'];
            }
            if (count($liveById) !== count($instances)) {
                throw new LogicException('A seleção de Comunidades mudou. Atualize a campanha antes de preparar o disparo.');
            }
            foreach ($instances as $instance) {
                if (($liveById[(int) $instance['id']] ?? null) !== (string) $instance['community_jid']) {
                    throw new LogicException('A seleção de Comunidades mudou. Atualize a campanha antes de preparar o disparo.');
                }
            }

            $insert = $pdo->prepare(
                'INSERT INTO campaign_broadcasts (campaign_id, message_text, image_path, audio_path, disable_replies, poll_options_json, poll_selectable_count, delivery_mode, status, target_count, scheduled_for) '
                . 'VALUES (:campaign_id, :message_text, :image_path, :audio_path, :disable_replies, :poll_options_json, :poll_selectable_count, :delivery_mode, :status, :target_count, :scheduled_for)'
            );
            $insert->execute([
                'campaign_id' => $campaignId,
                'message_text' => $message,
                'image_path' => $imagePath,
                'audio_path' => $audioPath,
                'disable_replies' => $disableReplies ? 1 : 0,
                'poll_options_json' => $pollOptionsJson,
                'poll_selectable_count' => $pollSelectableCount,
                'delivery_mode' => $deliveryMode,
                'status' => $status,
                'target_count' => count($instances),
                'scheduled_for' => $scheduledFor,
            ]);
            $broadcastId = (int) Database::lastInsertId($pdo);

            $target = $pdo->prepare(
                'INSERT INTO campaign_broadcast_targets (broadcast_id, community_instance_id, community_jid, status) '
                . 'VALUES (:broadcast_id, :community_instance_id, :community_jid, :status)'
            );
            foreach ($instances as $instance) {
                $target->execute([
                    'broadcast_id' => $broadcastId,
                    'community_instance_id' => (int) $instance['id'],
                    'community_jid' => (string) $instance['community_jid'],
                    'status' => $status === 'scheduled' ? 'scheduled' : 'pending',
                ]);
            }
            if ($ownsTransaction) {
                $pdo->commit();
            }
            return $broadcastId;
        } catch (Throwable $exception) {
            if ($ownsTransaction && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $exception;
        }
    }

    /**
     * @param list<string> $options
     * @param list<array{id: int, community_jid: string, community_name: string, community_sequence: int}> $instances
     */
    public static function createPollBroadcast(int $campaignId, int $userId, string $question, array $options, int $selectableCount, string $deliveryMode, string $status, ?string $scheduledFor, array $instances): int
    {
        return self::createBroadcast(
            $campaignId,
            $userId,
            $question,
            null,
            $deliveryMode,
            $status,
            $scheduledFor,
            $instances,
            false,
            $options,
            $selectableCount,
        );
    }

    public static function markBroadcastScheduled(int $broadcastId, int $campaignId, int $userId, string $connectorJobId): bool
    {
        $statement = Database::connection()->prepare(
            "UPDATE campaign_broadcasts SET connector_job_id = :connector_job_id, status = CASE WHEN status IN ('draft', 'unconfirmed') THEN 'scheduled' ELSE status END "
            . 'WHERE id = :broadcast_id AND campaign_id = :campaign_id AND (connector_job_id IS NULL OR connector_job_id = :existing_job_id) '
            . 'AND campaign_id IN (SELECT campaigns.id FROM campaigns INNER JOIN clients ON clients.id = campaigns.client_id '
            . 'WHERE EXISTS (SELECT 1 FROM effective_client_access AS eca WHERE eca.client_id = clients.id AND eca.user_id = :user_id))'
        );
        $statement->execute(['connector_job_id' => $connectorJobId, 'existing_job_id' => $connectorJobId,
            'broadcast_id' => $broadcastId, 'campaign_id' => $campaignId, 'user_id' => $userId]);
        return $statement->rowCount() === 1;
    }

    /** Um timeout pode ocultar um job já aceito: mantenha o resultado incerto e nunca reenvie automaticamente. */
    public static function markBroadcastUnknown(int $broadcastId, int $campaignId, int $userId): bool
    {
        $statement = Database::connection()->prepare(
            "UPDATE campaign_broadcasts SET status = 'unconfirmed', last_error = :reason "
            . 'WHERE id = :broadcast_id AND campaign_id = :campaign_id AND connector_job_id IS NULL '
            . 'AND campaign_id IN (SELECT campaigns.id FROM campaigns INNER JOIN clients ON clients.id = campaigns.client_id '
            . 'WHERE EXISTS (SELECT 1 FROM effective_client_access AS eca WHERE eca.client_id = clients.id AND eca.user_id = :user_id))'
        );
        $statement->execute(['reason' => 'A resposta do conector ficou incerta. Consulte a operação antes de qualquer novo envio.',
            'broadcast_id' => $broadcastId, 'campaign_id' => $campaignId, 'user_id' => $userId]);
        return $statement->rowCount() === 1;
    }

    public static function markBroadcastFailed(int $broadcastId, int $campaignId, int $userId): bool
    {
        return self::updateBroadcastForUser($broadcastId, $campaignId, $userId, 'failed', null, true);
    }

    /**
     * @param list<array<string, mixed>> $results
     * @return array{sent: int, failed: int}
     */
    public static function finalizeImmediateBroadcast(int $broadcastId, int $campaignId, int $userId, array $results): array
    {
        $pdo = Database::connection();
        $pdo->beginTransaction();
        try {
            $owned = $pdo->prepare(
                'SELECT campaign_broadcasts.id, campaign_broadcasts.campaign_id FROM campaign_broadcasts '
                . 'INNER JOIN campaigns ON campaigns.id = campaign_broadcasts.campaign_id '
                . 'INNER JOIN clients ON clients.id = campaigns.client_id '
                . 'WHERE campaign_broadcasts.id = :broadcast_id AND campaign_broadcasts.campaign_id = :campaign_id '
                . 'AND EXISTS (SELECT 1 FROM effective_client_access AS eca WHERE eca.client_id = clients.id AND eca.user_id = :user_id) LIMIT 1'
            );
            $owned->execute(['broadcast_id' => $broadcastId, 'campaign_id' => $campaignId, 'user_id' => $userId]);
            if (!$owned->fetch()) {
                throw new LogicException('Este disparo não está disponível.');
            }

            $targetUpdate = $pdo->prepare(
                'UPDATE campaign_broadcast_targets SET destination_jid = :destination_jid, status = :status, '
                . 'whatsapp_account_id = COALESCE(:whatsapp_account_id, whatsapp_account_id), '
                . 'provider_message_id = :provider_message_id, error_detail = :error_detail, '
                . "sent_at = CASE WHEN :was_sent = 1 THEN CURRENT_TIMESTAMP ELSE NULL END "
                . 'WHERE broadcast_id = :broadcast_id AND community_jid = :community_jid'
            );
            $sent = 0;
            $failed = 0;
            $senderAccount = $pdo->prepare(
                'SELECT whatsapp_accounts.id FROM whatsapp_accounts '
                . 'INNER JOIN campaigns ON campaigns.client_id = whatsapp_accounts.client_id '
                . 'WHERE campaigns.id = :campaign_id AND whatsapp_accounts.connection_id = :connection_id LIMIT 1'
            );
            foreach ($results as $result) {
                $communityId = is_string($result['communityId'] ?? null) ? $result['communityId'] : '';
                if ($communityId === '') {
                    continue;
                }
                $wasSent = (string) ($result['status'] ?? '') === 'sent';
                $sent += $wasSent ? 1 : 0;
                $failed += $wasSent ? 0 : 1;
                $error = is_string($result['error'] ?? null) ? $result['error'] : null;
                $senderAccountId = null;
                if (is_string($result['connectionId'] ?? null)) {
                    $senderAccount->execute([
                        'campaign_id' => $campaignId,
                        'connection_id' => $result['connectionId'],
                    ]);
                    $resolvedSenderAccountId = $senderAccount->fetchColumn();
                    $senderAccountId = $resolvedSenderAccountId === false ? null : (int) $resolvedSenderAccountId;
                }
                $targetUpdate->execute([
                    'destination_jid' => is_string($result['destinationId'] ?? null) ? $result['destinationId'] : null,
                    'status' => $wasSent ? 'sent' : 'failed',
                    'whatsapp_account_id' => $senderAccountId,
                    'provider_message_id' => is_string($result['messageId'] ?? null) ? $result['messageId'] : null,
                    'error_detail' => $error === null ? null : substr($error, 0, 255),
                    'was_sent' => $wasSent ? 1 : 0,
                    'broadcast_id' => $broadcastId,
                    'community_jid' => $communityId,
                ]);
            }
            $broadcastStatus = $sent > 0 && $failed === 0 ? 'completed' : ($sent > 0 ? 'partially_sent' : 'failed');
            $broadcast = $pdo->prepare(
                'UPDATE campaign_broadcasts SET status = :status, completed_at = CURRENT_TIMESTAMP WHERE id = :broadcast_id AND campaign_id = :campaign_id'
            );
            $broadcast->execute(['status' => $broadcastStatus, 'broadcast_id' => $broadcastId, 'campaign_id' => $campaignId]);
            $pdo->commit();
            return ['sent' => $sent, 'failed' => $failed];
        } catch (Throwable $exception) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $exception;
        }
    }

    private static function updateBroadcastForUser(int $broadcastId, int $campaignId, int $userId, string $status, ?string $connectorJobId, bool $complete): bool
    {
        $statement = Database::connection()->prepare(
            'UPDATE campaign_broadcasts '
            . 'INNER JOIN campaigns ON campaigns.id = campaign_broadcasts.campaign_id '
            . 'INNER JOIN clients ON clients.id = campaigns.client_id '
            . 'SET campaign_broadcasts.status = :status, campaign_broadcasts.connector_job_id = :connector_job_id, '
            . 'campaign_broadcasts.completed_at = ' . ($complete ? 'CURRENT_TIMESTAMP' : 'NULL') . ' '
            . 'WHERE campaign_broadcasts.id = :broadcast_id AND campaign_broadcasts.campaign_id = :campaign_id AND EXISTS (SELECT 1 FROM effective_client_access AS eca WHERE eca.client_id = clients.id AND eca.user_id = :user_id)'
        );
        if (!Database::isMySql()) {
            $statement = Database::connection()->prepare(
                'UPDATE campaign_broadcasts SET status = :status, connector_job_id = :connector_job_id, '
                . 'completed_at = ' . ($complete ? 'CURRENT_TIMESTAMP' : 'NULL') . ' WHERE id = :broadcast_id AND campaign_id = :campaign_id '
                . 'AND campaign_id IN (SELECT campaigns.id FROM campaigns INNER JOIN clients ON clients.id = campaigns.client_id WHERE EXISTS (SELECT 1 FROM effective_client_access AS eca WHERE eca.client_id = clients.id AND eca.user_id = :user_id))'
            );
        }
        $statement->execute([
            'status' => $status,
            'connector_job_id' => $connectorJobId,
            'broadcast_id' => $broadcastId,
            'campaign_id' => $campaignId,
            'user_id' => $userId,
        ]);
        return $statement->rowCount() === 1;
    }

    /**
     * Recebe apenas atualizações assinadas do conector local. O vínculo com o WhatsApp
     * da campanha impede que um job de outra conta altere este histórico.
     *
     * @param array<string, mixed> $job
     */
    public static function synchronizeBroadcastFromConnectorJob(string $connectionId, array $job): bool
    {
        $jobId = is_string($job['id'] ?? null) ? $job['id'] : '';
        $jobStatus = is_string($job['status'] ?? null) ? $job['status'] : '';
        $operationId = is_string($job['operationId'] ?? null) ? $job['operationId'] : '';
        $operationBroadcastId = preg_match('/^campaign-broadcast-([1-9][0-9]*)$/D', $operationId, $matches) === 1 ? (int) $matches[1] : 0;
        if (!preg_match('/^[0-9a-f-]{36}$/i', $jobId)
            || !in_array($jobStatus, ['scheduled', 'retrying', 'sending', 'completed', 'partially_sent', 'failed', 'unconfirmed'], true)) {
            return false;
        }

        $pdo = Database::connection();
        $pdo->beginTransaction();
        try {
            $owned = $pdo->prepare(
                'SELECT campaign_broadcasts.id, campaign_broadcasts.campaign_id, campaign_broadcasts.retry_operation_id FROM campaign_broadcasts '
                . 'INNER JOIN campaigns ON campaigns.id = campaign_broadcasts.campaign_id '
                . 'INNER JOIN whatsapp_accounts ON whatsapp_accounts.id = COALESCE(campaign_broadcasts.whatsapp_account_id, campaigns.whatsapp_account_id) '
                . 'WHERE (campaign_broadcasts.connector_job_id = :job_id OR '
                . '(campaign_broadcasts.retry_operation_id = :retry_operation_id AND campaign_broadcasts.connector_job_id IS NULL) OR '
                . '(campaign_broadcasts.id = :operation_broadcast_id AND campaign_broadcasts.connector_job_id IS NULL AND campaign_broadcasts.retry_operation_id IS NULL)) '
                . "AND campaign_broadcasts.status NOT IN ('draft','archived_unknown') AND whatsapp_accounts.connection_id = :connection_id LIMIT 1"
                . (Database::supportsForUpdate() ? ' FOR UPDATE' : '')
            );
            $owned->execute(['job_id' => $jobId, 'retry_operation_id' => $operationId === '' ? null : $operationId,
                'operation_broadcast_id' => $operationBroadcastId, 'connection_id' => $connectionId]);
            $broadcast = $owned->fetch();
            if (!is_array($broadcast)) {
                $pdo->rollBack();
                return false;
            }

            $broadcastId = (int) ($broadcast['id'] ?? 0);
            $attempts = max(0, min(99, (int) ($job['attempts'] ?? 0)));
            $nextAttemptAt = self::connectorDateToDatabase($job['nextAttemptAt'] ?? null);
            $lastError = is_string($job['lastError'] ?? null) ? substr($job['lastError'], 0, 255) : null;
            $terminal = in_array($jobStatus, ['completed', 'partially_sent', 'failed', 'unconfirmed'], true);
            $broadcastUpdate = $pdo->prepare(
                'UPDATE campaign_broadcasts SET connector_job_id = :connector_job_id, status = :status, attempt_count = :attempt_count, next_attempt_at = :next_attempt_at, '
                . 'last_error = :last_error, completed_at = CASE WHEN :terminal = 1 THEN CURRENT_TIMESTAMP ELSE NULL END '
                . 'WHERE id = :broadcast_id'
            );
            $broadcastUpdate->execute([
                'status' => $jobStatus,
                'connector_job_id' => $jobId,
                'attempt_count' => $attempts,
                'next_attempt_at' => $nextAttemptAt,
                'last_error' => $lastError,
                'terminal' => $terminal ? 1 : 0,
                'broadcast_id' => $broadcastId,
            ]);

            $targetUpdate = $pdo->prepare(
                'UPDATE campaign_broadcast_targets SET destination_jid = :destination_jid, status = :status, '
                . 'whatsapp_account_id = COALESCE(:whatsapp_account_id, whatsapp_account_id), '
                . 'provider_message_id = :provider_message_id, error_detail = :error_detail, '
                . 'sent_at = CASE WHEN :was_sent = 1 THEN CURRENT_TIMESTAMP ELSE NULL END '
                . 'WHERE broadcast_id = :broadcast_id AND community_jid = :community_jid'
            );
            $results = is_array($job['results'] ?? null) ? $job['results'] : [];
            $senderAccount = $pdo->prepare(
                'SELECT whatsapp_accounts.id FROM whatsapp_accounts '
                . 'INNER JOIN campaigns ON campaigns.client_id = whatsapp_accounts.client_id '
                . 'WHERE campaigns.id = :campaign_id AND whatsapp_accounts.connection_id = :connection_id LIMIT 1'
            );
            foreach ($results as $result) {
                if (!is_array($result)) {
                    continue;
                }
                $communityId = is_string($result['communityId'] ?? null) ? $result['communityId'] : '';
                $resultStatus = is_string($result['status'] ?? null) ? $result['status'] : '';
                $targetStatus = match ($resultStatus) {
                    'confirmed' => 'sent',
                    'failed' => 'failed',
                    'unconfirmed' => 'unconfirmed',
                    'retrying' => 'scheduled',
                    default => null,
                };
                if ($communityId === '' || $targetStatus === null) {
                    continue;
                }
                $senderAccountId = null;
                if (is_string($result['connectionId'] ?? null)) {
                    $senderAccount->execute([
                        'campaign_id' => (int) ($broadcast['campaign_id'] ?? 0),
                        'connection_id' => $result['connectionId'],
                    ]);
                    $resolvedSenderAccountId = $senderAccount->fetchColumn();
                    $senderAccountId = $resolvedSenderAccountId === false ? null : (int) $resolvedSenderAccountId;
                }
                $targetUpdate->execute([
                    'destination_jid' => is_string($result['destinationId'] ?? null) ? substr($result['destinationId'], 0, 100) : null,
                    'status' => $targetStatus,
                    'whatsapp_account_id' => $senderAccountId,
                    'provider_message_id' => is_string($result['messageId'] ?? null) ? substr($result['messageId'], 0, 160) : null,
                    'error_detail' => is_string($result['error'] ?? null) ? substr($result['error'], 0, 255) : null,
                    'was_sent' => $targetStatus === 'sent' ? 1 : 0,
                    'broadcast_id' => $broadcastId,
                    'community_jid' => $communityId,
                ]);
            }
            // A retry job only carries the resent Communities: the history's outcome counts every target.
            if ($terminal && $broadcast['retry_operation_id'] !== null) {
                $counts = $pdo->prepare('SELECT COUNT(*) AS total, SUM(CASE WHEN status = :sent THEN 1 ELSE 0 END) AS sent FROM campaign_broadcast_targets WHERE broadcast_id = :id');
                $counts->execute(['sent' => 'sent', 'id' => $broadcastId]);
                $count = $counts->fetch();
                $sentCount = (int) ($count['sent'] ?? 0);
                $overall = $sentCount > 0 && $sentCount === (int) ($count['total'] ?? 0) ? 'completed' : ($sentCount > 0 ? 'partially_sent' : $jobStatus);
                $pdo->prepare('UPDATE campaign_broadcasts SET status = :status WHERE id = :id')->execute(['status' => $overall, 'id' => $broadcastId]);
            }

            $pdo->commit();
            return true;
        } catch (Throwable $exception) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $exception;
        }
    }

    /**
     * @return array{items: list<array<string, mixed>>, page: int, pages: int, total: int, per_page: int}
     */
    public static function pollsForUser(int $campaignId, int $userId, int $page = 1, int $perPage = 5): array
    {
        $page = max(1, $page);
        $perPage = max(1, min(5, $perPage));
        if (self::forUser($campaignId, $userId) === false) {
            return ['items' => [], 'page' => 1, 'pages' => 1, 'total' => 0, 'per_page' => $perPage];
        }

        $count = Database::connection()->prepare(
            'SELECT COUNT(*) FROM campaign_broadcasts WHERE campaign_id = :campaign_id AND poll_options_json IS NOT NULL'
        );
        $count->execute(['campaign_id' => $campaignId]);
        $total = (int) $count->fetchColumn();
        $pages = max(1, (int) ceil($total / $perPage));
        $page = min($page, $pages);

        $statement = Database::connection()->prepare(
            'SELECT campaign_broadcasts.id, campaign_broadcasts.message_text, campaign_broadcasts.poll_options_json, '
            . 'campaign_broadcasts.poll_selectable_count, campaign_broadcasts.status, campaign_broadcasts.delivery_mode, '
            . 'campaign_broadcasts.target_count, campaign_broadcasts.scheduled_for, campaign_broadcasts.completed_at, campaign_broadcasts.created_at, campaign_broadcasts.revoked_at, '
            . '(SELECT COUNT(*) FROM campaign_broadcast_targets AS poll_targets WHERE poll_targets.broadcast_id = campaign_broadcasts.id AND poll_targets.status = :sent_status) AS sent_target_count, '
            . "(SELECT COUNT(*) FROM campaign_broadcast_targets AS failed_targets WHERE failed_targets.broadcast_id = campaign_broadcasts.id AND failed_targets.status = 'failed') AS failed_target_count, "
            . '(SELECT COUNT(*) FROM campaign_poll_responses AS poll_responses INNER JOIN campaign_broadcast_targets AS response_targets ON response_targets.id = poll_responses.broadcast_target_id WHERE response_targets.broadcast_id = campaign_broadcasts.id) AS response_count '
            . 'FROM campaign_broadcasts WHERE campaign_broadcasts.campaign_id = :campaign_id AND campaign_broadcasts.poll_options_json IS NOT NULL '
            . 'ORDER BY COALESCE(campaign_broadcasts.completed_at, campaign_broadcasts.scheduled_for, campaign_broadcasts.created_at) DESC, campaign_broadcasts.id DESC '
            . 'LIMIT :poll_limit OFFSET :poll_offset'
        );
        $statement->bindValue(':sent_status', 'sent');
        $statement->bindValue(':campaign_id', $campaignId, PDO::PARAM_INT);
        $statement->bindValue(':poll_limit', $perPage, PDO::PARAM_INT);
        $statement->bindValue(':poll_offset', ($page - 1) * $perPage, PDO::PARAM_INT);
        $statement->execute();
        $items = $statement->fetchAll();
        foreach ($items as &$item) {
            $options = self::decodePollOptions($item['poll_options_json'] ?? null);
            $item['id'] = (int) ($item['id'] ?? 0);
            $item['poll_selectable_count'] = max(1, (int) ($item['poll_selectable_count'] ?? 1));
            $item['option_count'] = count($options);
            $item['target_count'] = (int) ($item['target_count'] ?? 0);
            $item['sent_target_count'] = (int) ($item['sent_target_count'] ?? 0);
            $item['response_count'] = (int) ($item['response_count'] ?? 0);
            $item['revoked'] = $item['revoked_at'] !== null;
            $item['can_retry'] = (int) ($item['failed_target_count'] ?? 0) > 0 && !$item['revoked']
                && in_array((string) $item['status'], self::BROADCAST_RETRYABLE_STATUSES, true);
            unset($item['poll_options_json'], $item['revoked_at'], $item['failed_target_count']);
        }
        unset($item);

        return ['items' => $items, 'page' => $page, 'pages' => $pages, 'total' => $total, 'per_page' => $perPage];
    }

    /** Broadcasts (text, image or voice; not polls or drafts) for the history list. @return array<string,mixed> */
    public static function broadcastsForUser(int $campaignId, int $userId, int $page = 1, int $perPage = 5): array
    {
        $page = max(1, $page);
        $perPage = max(1, min(5, $perPage));
        if (self::forUser($campaignId, $userId) === false) {
            return ['items' => [], 'page' => 1, 'pages' => 1, 'total' => 0, 'per_page' => $perPage];
        }
        $where = "campaign_broadcasts.campaign_id = :campaign_id AND campaign_broadcasts.poll_options_json IS NULL AND campaign_broadcasts.status <> 'draft'";
        $count = Database::connection()->prepare('SELECT COUNT(*) FROM campaign_broadcasts WHERE ' . $where);
        $count->execute(['campaign_id' => $campaignId]);
        $total = (int) $count->fetchColumn();
        $pages = max(1, (int) ceil($total / $perPage));
        $page = min($page, $pages);
        $statement = Database::connection()->prepare(
            'SELECT campaign_broadcasts.id, campaign_broadcasts.message_text, campaign_broadcasts.image_path, campaign_broadcasts.audio_path, '
            . 'campaign_broadcasts.status, campaign_broadcasts.delivery_mode, campaign_broadcasts.target_count, campaign_broadcasts.scheduled_for, '
            . 'campaign_broadcasts.completed_at, campaign_broadcasts.created_at, campaign_broadcasts.revoked_at, '
            . '(SELECT COUNT(*) FROM campaign_broadcast_targets AS sent_targets WHERE sent_targets.broadcast_id = campaign_broadcasts.id AND sent_targets.status = :sent_status) AS sent_target_count, '
            . "(SELECT COUNT(*) FROM campaign_broadcast_targets AS failed_targets WHERE failed_targets.broadcast_id = campaign_broadcasts.id AND failed_targets.status = 'failed') AS failed_target_count "
            . 'FROM campaign_broadcasts WHERE ' . $where . ' '
            . 'ORDER BY COALESCE(campaign_broadcasts.completed_at, campaign_broadcasts.scheduled_for, campaign_broadcasts.created_at) DESC, campaign_broadcasts.id DESC '
            . 'LIMIT :broadcast_limit OFFSET :broadcast_offset'
        );
        $statement->bindValue(':sent_status', 'sent');
        $statement->bindValue(':campaign_id', $campaignId, PDO::PARAM_INT);
        $statement->bindValue(':broadcast_limit', $perPage, PDO::PARAM_INT);
        $statement->bindValue(':broadcast_offset', ($page - 1) * $perPage, PDO::PARAM_INT);
        $statement->execute();
        $items = array_map(static fn (array $row): array => [
            'id' => (int) $row['id'],
            'message_text' => (string) ($row['message_text'] ?? ''),
            'content_type' => !empty($row['audio_path']) ? 'audio' : (!empty($row['image_path']) ? 'image' : 'text'),
            'status' => (string) $row['status'],
            'delivery_mode' => (string) $row['delivery_mode'],
            'target_count' => (int) ($row['target_count'] ?? 0),
            'sent_target_count' => (int) ($row['sent_target_count'] ?? 0),
            'can_retry' => (int) ($row['failed_target_count'] ?? 0) > 0 && $row['revoked_at'] === null
                && in_array((string) $row['status'], self::BROADCAST_RETRYABLE_STATUSES, true),
            'scheduled_for' => $row['scheduled_for'],
            'completed_at' => $row['completed_at'],
            'created_at' => $row['created_at'],
            'revoked' => $row['revoked_at'] !== null,
        ], $statement->fetchAll());
        return ['items' => $items, 'page' => $page, 'pages' => $pages, 'total' => $total, 'per_page' => $perPage];
    }

    /** WhatsApp honours "delete for everyone" only for a limited time; stay inside it. */
    public const BROADCAST_REVOKE_WINDOW_SECONDS = 48 * 3600;

    /** One broadcast with its per-Community delivery, for the history detail view. @return array<string,mixed>|false */
    public static function broadcastDetailForUser(int $broadcastId, int $campaignId, int $userId): array|false
    {
        if (self::forUser($campaignId, $userId) === false) {
            return false;
        }
        $statement = Database::connection()->prepare('SELECT id, message_text, image_path, audio_path, poll_options_json, poll_selectable_count, disable_replies, status, '
            . 'delivery_mode, target_count, scheduled_for, completed_at, created_at, revoked_at, whatsapp_account_id, retry_operation_id FROM campaign_broadcasts '
            . "WHERE id = :id AND campaign_id = :campaign_id AND status <> 'draft'");
        $statement->execute(['id' => $broadcastId, 'campaign_id' => $campaignId]);
        $broadcast = $statement->fetch();
        if (!is_array($broadcast)) {
            return false;
        }
        $targets = Database::connection()->prepare('SELECT t.id, t.status, t.community_jid, t.destination_jid, t.provider_message_id, t.sent_at, t.revoked_at, '
            . 'COALESCE(t.whatsapp_account_id, :fallback_account) AS whatsapp_account_id, i.community_name, w.connection_id '
            . 'FROM campaign_broadcast_targets t LEFT JOIN campaign_community_instances i ON i.id = t.community_instance_id '
            . 'LEFT JOIN whatsapp_accounts w ON w.id = COALESCE(t.whatsapp_account_id, :fallback_account_join) '
            . 'WHERE t.broadcast_id = :id ORDER BY i.community_sequence ASC, t.id ASC');
        $targets->execute(['id' => $broadcastId, 'fallback_account' => $broadcast['whatsapp_account_id'], 'fallback_account_join' => $broadcast['whatsapp_account_id']]);
        $broadcast['targets'] = $targets->fetchAll();
        return $broadcast;
    }

    /** Targets of a broadcast that can still be deleted for everyone. @param array<string,mixed> $broadcast @return list<array<string,mixed>> */
    public static function revocableBroadcastTargets(array $broadcast): array
    {
        // Age from when the message could first go out (creation, or the scheduled time). sent_at and completed_at
        // are rewritten whenever the connector re-syncs a job, so they cannot date the message.
        $base = strtotime((string) (($broadcast['scheduled_for'] ?? null) ?: ($broadcast['created_at'] ?? '')));
        if ($base === false || $base < time() - self::BROADCAST_REVOKE_WINDOW_SECONDS) {
            return [];
        }
        return array_values(array_filter($broadcast['targets'] ?? [], static fn (array $target): bool =>
            $target['revoked_at'] === null && is_string($target['provider_message_id']) && $target['provider_message_id'] !== ''
            && is_string($target['destination_jid']) && $target['destination_jid'] !== '' && is_string($target['connection_id'])));
    }

    /** @param list<int> $targetIds */
    public static function markBroadcastTargetsRevoked(int $broadcastId, array $targetIds): void
    {
        if ($targetIds === []) {
            return;
        }
        $pdo = Database::connection();
        $now = gmdate('Y-m-d H:i:s');
        $mark = $pdo->prepare('UPDATE campaign_broadcast_targets SET revoked_at = :now WHERE id = :id AND broadcast_id = :broadcast AND revoked_at IS NULL');
        foreach ($targetIds as $id) {
            $mark->execute(['now' => $now, 'id' => $id, 'broadcast' => $broadcastId]);
        }
        $pdo->prepare('UPDATE campaign_broadcasts SET revoked_at = COALESCE(revoked_at, :now) WHERE id = :id')->execute(['now' => $now, 'id' => $broadcastId]);
    }

    /** Broadcast states after which the connector job is over, so a retry cannot race the original. */
    public const BROADCAST_RETRYABLE_STATUSES = ['completed', 'partially_sent', 'failed'];

    /** Targets whose delivery definitely failed; unconfirmed ones may have arrived and are never resent. @param array<string,mixed> $broadcast @return list<array<string,mixed>> */
    public static function retryableBroadcastTargets(array $broadcast): array
    {
        if ($broadcast['revoked_at'] !== null || !in_array((string) $broadcast['status'], self::BROADCAST_RETRYABLE_STATUSES, true)) {
            return [];
        }
        return array_values(array_filter($broadcast['targets'] ?? [], static fn (array $target): bool =>
            $target['status'] === 'failed' && $target['revoked_at'] === null && is_string($target['community_jid']) && $target['community_jid'] !== ''));
    }

    /**
     * Put the failed targets of a finished broadcast back in the queue under a new connector operation. Their
     * sender is cleared so the routing picks a number that is connected now. Returns the Community JIDs to resend.
     * @return list<string>
     */
    public static function beginBroadcastRetry(int $broadcastId, int $campaignId, int $userId, string $operationId): array
    {
        $pdo = Database::connection();
        $pdo->beginTransaction();
        try {
            if (self::ownedCampaignForUpdate($pdo, $campaignId, $userId) === false) {
                throw new LogicException('Esta campanha não está disponível.');
            }
            $lock = $pdo->prepare('SELECT status, revoked_at FROM campaign_broadcasts WHERE id = :id AND campaign_id = :campaign_id'
                . (Database::supportsForUpdate() ? ' FOR UPDATE' : ''));
            $lock->execute(['id' => $broadcastId, 'campaign_id' => $campaignId]);
            $row = $lock->fetch();
            if (!is_array($row) || $row['revoked_at'] !== null || !in_array((string) $row['status'], self::BROADCAST_RETRYABLE_STATUSES, true)) {
                throw new LogicException(__('campaigns.detail.interface.broadcast_retry_unavailable'));
            }
            $failed = $pdo->prepare("SELECT community_jid FROM campaign_broadcast_targets WHERE broadcast_id = :id AND status = 'failed' AND revoked_at IS NULL ORDER BY id");
            $failed->execute(['id' => $broadcastId]);
            $communityIds = array_values(array_map('strval', $failed->fetchAll(PDO::FETCH_COLUMN)));
            if ($communityIds === []) {
                throw new LogicException(__('campaigns.detail.interface.broadcast_retry_unavailable'));
            }
            $pdo->prepare("UPDATE campaign_broadcast_targets SET status = 'pending', error_detail = NULL, provider_message_id = NULL, whatsapp_account_id = NULL "
                . "WHERE broadcast_id = :id AND status = 'failed' AND revoked_at IS NULL")->execute(['id' => $broadcastId]);
            $pdo->prepare("UPDATE campaign_broadcasts SET status = 'sending', connector_job_id = NULL, retry_operation_id = :operation, "
                . 'last_error = NULL, completed_at = NULL WHERE id = :id')->execute(['operation' => $operationId, 'id' => $broadcastId]);
            $pdo->commit();
            return $communityIds;
        } catch (Throwable $exception) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $exception;
        }
    }

    /** @return array<string, mixed>|false */
    public static function pollDetailsForUser(int $pollId, int $campaignId, int $userId): array|false
    {
        $statement = Database::connection()->prepare(
            'SELECT campaign_broadcasts.id, campaign_broadcasts.message_text, campaign_broadcasts.poll_options_json, '
            . 'campaign_broadcasts.poll_selectable_count, campaign_broadcasts.status, campaign_broadcasts.delivery_mode, '
            . 'campaign_broadcasts.target_count, campaign_broadcasts.scheduled_for, campaign_broadcasts.completed_at, campaign_broadcasts.created_at '
            . 'FROM campaign_broadcasts INNER JOIN campaigns ON campaigns.id = campaign_broadcasts.campaign_id '
            . 'INNER JOIN clients ON clients.id = campaigns.client_id '
            . 'WHERE campaign_broadcasts.id = :poll_id AND campaign_broadcasts.campaign_id = :campaign_id '
            . 'AND campaign_broadcasts.poll_options_json IS NOT NULL '
            . 'AND EXISTS (SELECT 1 FROM effective_client_access AS eca WHERE eca.client_id = clients.id AND eca.user_id = :user_id) LIMIT 1'
        );
        $statement->execute(['poll_id' => $pollId, 'campaign_id' => $campaignId, 'user_id' => $userId]);
        $poll = $statement->fetch();
        if (!is_array($poll)) {
            return false;
        }

        $options = self::decodePollOptions($poll['poll_options_json'] ?? null);
        $responses = Database::connection()->prepare(
            'SELECT campaign_poll_responses.selected_options_json FROM campaign_poll_responses '
            . 'INNER JOIN campaign_broadcast_targets ON campaign_broadcast_targets.id = campaign_poll_responses.broadcast_target_id '
            . 'WHERE campaign_broadcast_targets.broadcast_id = :poll_id'
        );
        $responses->execute(['poll_id' => $pollId]);
        $votesByOption = array_fill_keys($options, 0);
        $responseCount = 0;
        foreach ($responses->fetchAll() as $response) {
            $selected = self::decodePollOptions($response['selected_options_json'] ?? null);
            if ($selected === []) {
                continue;
            }
            $responseCount++;
            foreach (array_unique($selected) as $selectedOption) {
                if (array_key_exists($selectedOption, $votesByOption)) {
                    $votesByOption[$selectedOption]++;
                }
            }
        }

        $targetCounts = Database::connection()->prepare(
            'SELECT status, COUNT(*) AS total FROM campaign_broadcast_targets WHERE broadcast_id = :poll_id GROUP BY status'
        );
        $targetCounts->execute(['poll_id' => $pollId]);
        $targets = ['sent' => 0, 'scheduled' => 0, 'pending' => 0, 'unconfirmed' => 0, 'failed' => 0];
        foreach ($targetCounts->fetchAll() as $targetCount) {
            $status = (string) ($targetCount['status'] ?? '');
            if (array_key_exists($status, $targets)) {
                $targets[$status] = (int) ($targetCount['total'] ?? 0);
            }
        }

        $poll['id'] = (int) ($poll['id'] ?? 0);
        $poll['poll_selectable_count'] = max(1, (int) ($poll['poll_selectable_count'] ?? 1));
        $poll['target_count'] = (int) ($poll['target_count'] ?? 0);
        $poll['response_count'] = $responseCount;
        $poll['targets'] = $targets;
        $poll['options'] = array_map(
            static function (string $option) use ($votesByOption, $responseCount): array {
                $votes = (int) ($votesByOption[$option] ?? 0);
                return [
                    'name' => $option,
                    'votes' => $votes,
                    'percentage' => $responseCount === 0 ? 0.0 : round(($votes / $responseCount) * 100, 1),
                ];
            },
            $options,
        );
        unset($poll['poll_options_json']);
        return $poll;
    }

    /** @return list<array<string, mixed>>|false */
    public static function pollResponsesForExport(int $pollId, int $campaignId, int $userId): array|false
    {
        if (self::pollDetailsForUser($pollId, $campaignId, $userId) === false) {
            return false;
        }
        $statement = Database::connection()->prepare(
            'SELECT campaign_poll_responses.participant_name, campaign_poll_responses.participant_phone, '
            . 'campaign_poll_responses.participant_jid, campaign_poll_responses.selected_options_json, campaign_poll_responses.voted_at, '
            . 'campaign_community_instances.community_name, contacts.name AS contact_name '
            . 'FROM campaign_poll_responses '
            . 'INNER JOIN campaign_broadcast_targets ON campaign_broadcast_targets.id = campaign_poll_responses.broadcast_target_id '
            . 'INNER JOIN campaign_broadcasts ON campaign_broadcasts.id = campaign_broadcast_targets.broadcast_id '
            . 'INNER JOIN campaigns ON campaigns.id = campaign_broadcasts.campaign_id '
            . 'LEFT JOIN campaign_community_instances ON campaign_community_instances.id = campaign_broadcast_targets.community_instance_id '
            . 'LEFT JOIN contacts ON contacts.client_id = campaigns.client_id AND contacts.phone_normalized = campaign_poll_responses.participant_phone '
            . 'WHERE campaign_broadcasts.id = :poll_id AND campaign_broadcasts.campaign_id = :campaign_id '
            . 'ORDER BY campaign_poll_responses.voted_at ASC, campaign_poll_responses.id ASC'
        );
        $statement->execute(['poll_id' => $pollId, 'campaign_id' => $campaignId]);
        $rows = $statement->fetchAll();
        foreach ($rows as &$row) {
            $row['selected_options'] = self::decodePollOptions($row['selected_options_json'] ?? null);
            unset($row['selected_options_json']);
        }
        unset($row);
        return $rows;
    }

    /** Receives one authenticated, decrypted vote from the local WhatsApp connector. */
    public static function synchronizePollResponse(string $connectionId, array $response): bool
    {
        $messageId = is_string($response['messageId'] ?? null) ? trim($response['messageId']) : '';
        $destinationJid = is_string($response['destinationJid'] ?? null) ? trim($response['destinationJid']) : '';
        $participantJid = is_string($response['participantJid'] ?? null) ? trim($response['participantJid']) : '';
        $participantPhone = is_string($response['participantPhone'] ?? null)
            ? preg_replace('/\D+/', '', $response['participantPhone'])
            : null;
        $participantName = is_string($response['participantName'] ?? null)
            ? trim(preg_replace('/\s+/u', ' ', $response['participantName']) ?? '')
            : null;
        $selectedOptions = is_array($response['selectedOptions'] ?? null) ? $response['selectedOptions'] : null;
        if ($messageId === '' || strlen($messageId) > 160
            || preg_match('/^[0-9-]{8,96}@g\.us$/', $destinationJid) !== 1
            || preg_match('/^[0-9A-Za-z._:-]{1,128}@(s\.whatsapp\.net|lid)$/', $participantJid) !== 1
            || !is_array($selectedOptions)) {
            return false;
        }
        if (!is_string($participantPhone) || preg_match('/^[0-9]{8,20}$/', $participantPhone) !== 1) {
            $participantPhone = null;
        }
        if ($participantName === '') {
            $participantName = null;
        } elseif (Security::stringLength($participantName) > 120 || preg_match('/\p{C}/u', $participantName) === 1) {
            $participantName = null;
        }

        try {
            $votedAt = new DateTimeImmutable((string) ($response['votedAt'] ?? ''), new DateTimeZone('UTC'));
            if ($votedAt > new DateTimeImmutable('+10 minutes', new DateTimeZone('UTC'))) {
                return false;
            }
            $votedAtSql = $votedAt->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
        } catch (Throwable) {
            return false;
        }

        $pdo = Database::connection();
        $pdo->beginTransaction();
        try {
            $targetSql = 'SELECT campaign_broadcast_targets.id, campaign_broadcasts.poll_options_json '
                . 'FROM campaign_broadcast_targets '
                . 'INNER JOIN campaign_broadcasts ON campaign_broadcasts.id = campaign_broadcast_targets.broadcast_id '
                . 'INNER JOIN campaigns ON campaigns.id = campaign_broadcasts.campaign_id '
                . 'INNER JOIN whatsapp_accounts ON whatsapp_accounts.id = COALESCE(campaign_broadcast_targets.whatsapp_account_id, campaign_broadcasts.whatsapp_account_id, campaigns.whatsapp_account_id) '
                . 'WHERE whatsapp_accounts.connection_id = :connection_id '
                . 'AND campaign_broadcast_targets.provider_message_id = :message_id '
                . 'AND campaign_broadcast_targets.destination_jid = :destination_jid '
                . 'AND campaign_broadcasts.poll_options_json IS NOT NULL LIMIT 1';
            if (Database::supportsForUpdate()) {
                $targetSql .= ' FOR UPDATE';
            }
            $target = $pdo->prepare($targetSql);
            $target->execute(['connection_id' => $connectionId, 'message_id' => $messageId, 'destination_jid' => $destinationJid]);
            $pollTarget = $target->fetch();
            if (!is_array($pollTarget)) {
                $pdo->rollBack();
                return false;
            }
            $allowedOptions = self::decodePollOptions($pollTarget['poll_options_json'] ?? null);
            $requested = [];
            foreach ($selectedOptions as $selectedOption) {
                if (is_string($selectedOption) && in_array($selectedOption, $allowedOptions, true)) {
                    $requested[$selectedOption] = true;
                }
            }
            $normalizedOptions = array_values(array_filter(
                $allowedOptions,
                static fn (string $option): bool => isset($requested[$option]),
            ));
            $targetId = (int) ($pollTarget['id'] ?? 0);
            if ($normalizedOptions === []) {
                $delete = $pdo->prepare('DELETE FROM campaign_poll_responses WHERE broadcast_target_id = :target_id AND participant_jid = :participant_jid');
                $delete->execute(['target_id' => $targetId, 'participant_jid' => $participantJid]);
                $pdo->commit();
                try {
                    CampaignEngagementRepository::recordPollResponseForTarget($targetId, $participantJid, $participantPhone, $participantName, false, $votedAtSql);
                } catch (Throwable $exception) {
                    error_log('Falha ao atualizar engajamento da enquete: ' . $exception->getMessage());
                }
                return true;
            }

            $existing = $pdo->prepare('SELECT id FROM campaign_poll_responses WHERE broadcast_target_id = :target_id AND participant_jid = :participant_jid LIMIT 1');
            $existing->execute(['target_id' => $targetId, 'participant_jid' => $participantJid]);
            $responseId = $existing->fetchColumn();
            $optionsJson = json_encode($normalizedOptions, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
            if ($responseId !== false) {
                $update = $pdo->prepare(
                    'UPDATE campaign_poll_responses SET participant_phone = :participant_phone, participant_name = :participant_name, '
                    . 'selected_options_json = :selected_options_json, voted_at = :voted_at, updated_at = CURRENT_TIMESTAMP WHERE id = :response_id'
                );
                $update->execute([
                    'participant_phone' => $participantPhone,
                    'participant_name' => $participantName,
                    'selected_options_json' => $optionsJson,
                    'voted_at' => $votedAtSql,
                    'response_id' => (int) $responseId,
                ]);
            } else {
                $insert = $pdo->prepare(
                    'INSERT INTO campaign_poll_responses (broadcast_target_id, participant_jid, participant_phone, participant_name, selected_options_json, voted_at) '
                    . 'VALUES (:target_id, :participant_jid, :participant_phone, :participant_name, :selected_options_json, :voted_at)'
                );
                $insert->execute([
                    'target_id' => $targetId,
                    'participant_jid' => $participantJid,
                    'participant_phone' => $participantPhone,
                    'participant_name' => $participantName,
                    'selected_options_json' => $optionsJson,
                    'voted_at' => $votedAtSql,
                ]);
            }
            $pdo->commit();
            try {
                CampaignEngagementRepository::recordPollResponseForTarget($targetId, $participantJid, $participantPhone, $participantName, true, $votedAtSql);
            } catch (Throwable $exception) {
                error_log('Falha ao atualizar engajamento da enquete: ' . $exception->getMessage());
            }
            return true;
        } catch (Throwable $exception) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $exception;
        }
    }

    private static function connectorDateToDatabase(mixed $value): ?string
    {
        if (!is_string($value) || $value === '') {
            return null;
        }
        try {
            return (new DateTimeImmutable($value))->setTimezone(new DateTimeZone('America/Sao_Paulo'))->format('Y-m-d H:i:s');
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * @return list<array{id: int, message_text: string, image_path: ?string, audio_path: ?string, disable_replies: int, target_count: int, created_at: string, community_instance_ids: list<int>}>
     */
    public static function broadcastDraftsForUser(int $campaignId, int $userId): array
    {
        $statement = Database::connection()->prepare(
            'SELECT campaign_broadcasts.id, campaign_broadcasts.message_text, campaign_broadcasts.image_path, campaign_broadcasts.audio_path, campaign_broadcasts.disable_replies, campaign_broadcasts.target_count, campaign_broadcasts.created_at '
            . 'FROM campaign_broadcasts '
            . 'INNER JOIN campaigns ON campaigns.id = campaign_broadcasts.campaign_id '
            . 'INNER JOIN clients ON clients.id = campaigns.client_id '
            . 'WHERE campaign_broadcasts.campaign_id = :campaign_id AND campaign_broadcasts.status = :status AND EXISTS (SELECT 1 FROM effective_client_access AS eca WHERE eca.client_id = clients.id AND eca.user_id = :user_id) '
            . 'ORDER BY campaign_broadcasts.created_at DESC, campaign_broadcasts.id DESC'
        );
        $statement->execute(['campaign_id' => $campaignId, 'status' => 'draft', 'user_id' => $userId]);
        /** @var list<array{id: int, message_text: string, image_path: ?string, audio_path: ?string, disable_replies: int, target_count: int, created_at: string}> $drafts */
        $drafts = $statement->fetchAll();
        if ($drafts === []) {
            return [];
        }

        $placeholders = [];
        $parameters = [];
        foreach ($drafts as $index => $draft) {
            $placeholder = 'broadcast_' . $index;
            $placeholders[] = ':' . $placeholder;
            $parameters[$placeholder] = (int) $draft['id'];
            $drafts[$index]['community_instance_ids'] = [];
        }
        $targets = Database::connection()->prepare(
            'SELECT broadcast_id, community_instance_id FROM campaign_broadcast_targets '
            . 'WHERE broadcast_id IN (' . implode(', ', $placeholders) . ') ORDER BY id ASC'
        );
        $targets->execute($parameters);
        $targetMap = [];
        foreach ($targets->fetchAll() as $target) {
            $targetMap[(int) $target['broadcast_id']][] = (int) $target['community_instance_id'];
        }
        foreach ($drafts as $index => $draft) {
            $drafts[$index]['community_instance_ids'] = $targetMap[(int) $draft['id']] ?? [];
        }
        return $drafts;
    }

    /** Returns a media path only when it belongs to one of this user's drafts. */
    public static function draftBroadcastImagePathForUser(int $broadcastId, int $campaignId, int $userId): ?string
    {
        if ($broadcastId < 1) {
            return null;
        }
        $statement = Database::connection()->prepare(
            'SELECT campaign_broadcasts.image_path FROM campaign_broadcasts '
            . 'INNER JOIN campaigns ON campaigns.id = campaign_broadcasts.campaign_id '
            . 'INNER JOIN clients ON clients.id = campaigns.client_id '
            . "WHERE campaign_broadcasts.id = :broadcast_id AND campaign_broadcasts.campaign_id = :campaign_id AND campaign_broadcasts.status = 'draft' "
            . 'AND EXISTS (SELECT 1 FROM effective_client_access AS eca WHERE eca.client_id = clients.id AND eca.user_id = :user_id) LIMIT 1'
        );
        $statement->execute(['broadcast_id' => $broadcastId, 'campaign_id' => $campaignId, 'user_id' => $userId]);
        $path = $statement->fetchColumn();
        return is_string($path) && $path !== '' ? $path : null;
    }

    /** Returns a voice-note path only when the broadcast belongs to this user. */
    public static function broadcastAudioPathForUser(int $broadcastId, int $campaignId, int $userId): ?string
    {
        if ($broadcastId < 1) {
            return null;
        }
        $statement = Database::connection()->prepare(
            'SELECT campaign_broadcasts.audio_path FROM campaign_broadcasts '
            . 'INNER JOIN campaigns ON campaigns.id = campaign_broadcasts.campaign_id '
            . 'INNER JOIN clients ON clients.id = campaigns.client_id '
            . 'WHERE campaign_broadcasts.id = :broadcast_id AND campaign_broadcasts.campaign_id = :campaign_id '
            . 'AND EXISTS (SELECT 1 FROM effective_client_access AS eca WHERE eca.client_id = clients.id AND eca.user_id = :user_id) LIMIT 1'
        );
        $statement->execute(['broadcast_id' => $broadcastId, 'campaign_id' => $campaignId, 'user_id' => $userId]);
        $path = $statement->fetchColumn();
        return is_string($path) && $path !== '' ? $path : null;
    }

    /**
     * Returns one owned draft with its original targets, ready to be queued without recreating it.
     *
     * @return array{message_text: string, image_path: ?string, audio_path: ?string, disable_replies: int, community_instance_ids: list<int>}|false
     */
    public static function draftBroadcastForUser(int $broadcastId, int $campaignId, int $userId): array|false
    {
        if ($broadcastId < 1) {
            return false;
        }

        $statement = Database::connection()->prepare(
            'SELECT campaign_broadcasts.message_text, campaign_broadcasts.image_path, campaign_broadcasts.audio_path, campaign_broadcasts.disable_replies, campaign_broadcasts.poll_options_json, campaign_broadcasts.poll_selectable_count '
            . 'FROM campaign_broadcasts '
            . 'INNER JOIN campaigns ON campaigns.id = campaign_broadcasts.campaign_id '
            . 'INNER JOIN clients ON clients.id = campaigns.client_id '
            . "WHERE campaign_broadcasts.id = :broadcast_id AND campaign_broadcasts.campaign_id = :campaign_id AND campaign_broadcasts.status = 'draft' "
            . 'AND EXISTS (SELECT 1 FROM effective_client_access AS eca WHERE eca.client_id = clients.id AND eca.user_id = :user_id) LIMIT 1'
        );
        $statement->execute(['broadcast_id' => $broadcastId, 'campaign_id' => $campaignId, 'user_id' => $userId]);
        $draft = $statement->fetch();
        if (!is_array($draft)) {
            return false;
        }

        $targets = Database::connection()->prepare(
            'SELECT community_instance_id FROM campaign_broadcast_targets WHERE broadcast_id = :broadcast_id ORDER BY id ASC'
        );
        $targets->execute(['broadcast_id' => $broadcastId]);
        $draft['community_instance_ids'] = array_values(array_filter(
            array_map(static fn (array $target): int => (int) ($target['community_instance_id'] ?? 0), $targets->fetchAll()),
            static fn (int $instanceId): bool => $instanceId > 0,
        ));

        return $draft;
    }

    /** Updates only a text-only draft in place; never schedules or sends it. */
    public static function updateTextDraftIfCurrent(int $broadcastId, int $campaignId, int $userId, string $expectedMessage, string $message): bool
    {
        $statement = Database::connection()->prepare(
            'UPDATE campaign_broadcasts SET message_text = :message, updated_at = CURRENT_TIMESTAMP '
            . 'WHERE id = :broadcast_id AND campaign_id = :campaign_id AND status = :status AND delivery_mode = :delivery_mode '
            . 'AND message_text = :expected_message AND image_path IS NULL AND audio_path IS NULL AND poll_options_json IS NULL '
            . 'AND campaign_id IN (SELECT campaigns.id FROM campaigns INNER JOIN clients ON clients.id = campaigns.client_id '
            . 'WHERE EXISTS (SELECT 1 FROM effective_client_access AS eca WHERE eca.client_id = clients.id AND eca.user_id = :user_id))'
        );
        $statement->execute([
            'message' => $message, 'broadcast_id' => $broadcastId, 'campaign_id' => $campaignId,
            'status' => 'draft', 'delivery_mode' => 'draft', 'expected_message' => $expectedMessage, 'user_id' => $userId,
        ]);
        return $statement->rowCount() === 1;
    }

    /** Deletes an owned draft only; queued, scheduled and sent broadcasts remain untouched. */
    public static function deleteDraftBroadcastForUser(int $broadcastId, int $campaignId, int $userId, ?string $expectedMessage = null): bool
    {
        if ($broadcastId < 1) {
            return false;
        }

        $sql =
            'DELETE campaign_broadcasts FROM campaign_broadcasts '
            . 'INNER JOIN campaigns ON campaigns.id = campaign_broadcasts.campaign_id '
            . 'INNER JOIN clients ON clients.id = campaigns.client_id '
            . 'WHERE campaign_broadcasts.id = :broadcast_id AND campaign_broadcasts.campaign_id = :campaign_id '
            . "AND campaign_broadcasts.status = 'draft' "
            . ($expectedMessage !== null ? 'AND campaign_broadcasts.message_text = :expected_message ' : '')
            . 'AND EXISTS (SELECT 1 FROM effective_client_access AS eca WHERE eca.client_id = clients.id AND eca.user_id = :user_id)';
        if (!Database::isMySql()) {
            $sql = 'DELETE FROM campaign_broadcasts WHERE id = :broadcast_id AND campaign_id = :campaign_id AND status = :status '
                . ($expectedMessage !== null ? 'AND message_text = :expected_message ' : '')
                . 'AND campaign_id IN (SELECT campaigns.id FROM campaigns INNER JOIN clients ON clients.id = campaigns.client_id WHERE EXISTS (SELECT 1 FROM effective_client_access AS eca WHERE eca.client_id = clients.id AND eca.user_id = :user_id))';
        }
        $statement = Database::connection()->prepare($sql);
        $statement->execute([
            'broadcast_id' => $broadcastId,
            'campaign_id' => $campaignId,
            'user_id' => $userId,
            ...($expectedMessage !== null ? ['expected_message' => $expectedMessage] : []),
            ...(!Database::isMySql() ? ['status' => 'draft'] : []),
        ]);
        return $statement->rowCount() === 1;
    }

    /** @return list<array{id: int, model_name: string, model_description: string, model_image_path: ?string, general_chat_enabled: int, target_count: int, created_at: string}> */
    public static function communityTemplateDraftsForUser(int $campaignId, int $userId): array
    {
        $statement = Database::connection()->prepare(
            'SELECT campaign_community_model_updates.id, campaign_community_model_updates.model_name, campaign_community_model_updates.model_description, '
            . 'campaign_community_model_updates.model_image_path, campaign_community_model_updates.general_chat_enabled, '
            . 'campaign_community_model_updates.target_count, campaign_community_model_updates.created_at '
            . 'FROM campaign_community_model_updates '
            . 'INNER JOIN campaigns ON campaigns.id = campaign_community_model_updates.campaign_id '
            . 'INNER JOIN clients ON clients.id = campaigns.client_id '
            . "WHERE campaign_community_model_updates.campaign_id = :campaign_id AND campaign_community_model_updates.status = 'draft' AND EXISTS (SELECT 1 FROM effective_client_access AS eca WHERE eca.client_id = clients.id AND eca.user_id = :user_id) "
            . 'ORDER BY campaign_community_model_updates.created_at DESC, campaign_community_model_updates.id DESC'
        );
        $statement->execute(['campaign_id' => $campaignId, 'user_id' => $userId]);
        return $statement->fetchAll();
    }

    /** @return array{model_name: string, model_description: string, model_image_path: ?string, general_chat_enabled: int}|false */
    public static function communityTemplateDraftForUser(int $draftId, int $campaignId, int $userId): array|false
    {
        if ($draftId < 1) {
            return false;
        }
        $statement = Database::connection()->prepare(
            'SELECT campaign_community_model_updates.model_name, campaign_community_model_updates.model_description, '
            . 'campaign_community_model_updates.model_image_path, campaign_community_model_updates.general_chat_enabled '
            . 'FROM campaign_community_model_updates '
            . 'INNER JOIN campaigns ON campaigns.id = campaign_community_model_updates.campaign_id '
            . 'INNER JOIN clients ON clients.id = campaigns.client_id '
            . "WHERE campaign_community_model_updates.id = :draft_id AND campaign_community_model_updates.campaign_id = :campaign_id "
            . "AND campaign_community_model_updates.status = 'draft' AND EXISTS (SELECT 1 FROM effective_client_access AS eca WHERE eca.client_id = clients.id AND eca.user_id = :user_id) LIMIT 1"
        );
        $statement->execute(['draft_id' => $draftId, 'campaign_id' => $campaignId, 'user_id' => $userId]);
        return $statement->fetch();
    }

    public static function completeCommunityTemplateDraftForUser(int $draftId, int $campaignId, int $userId): bool
    {
        $statement = Database::connection()->prepare(
            'UPDATE campaign_community_model_updates '
            . 'INNER JOIN campaigns ON campaigns.id = campaign_community_model_updates.campaign_id '
            . 'INNER JOIN clients ON clients.id = campaigns.client_id '
            . "SET campaign_community_model_updates.status = 'completed', campaign_community_model_updates.completed_at = CURRENT_TIMESTAMP "
            . 'WHERE campaign_community_model_updates.id = :draft_id AND campaign_community_model_updates.campaign_id = :campaign_id '
            . "AND campaign_community_model_updates.status = 'draft' AND EXISTS (SELECT 1 FROM effective_client_access AS eca WHERE eca.client_id = clients.id AND eca.user_id = :user_id)"
        );
        if (!Database::isMySql()) {
            $statement = Database::connection()->prepare(
                "UPDATE campaign_community_model_updates SET status = 'completed', completed_at = CURRENT_TIMESTAMP WHERE id = :draft_id AND campaign_id = :campaign_id AND status = 'draft' "
                . 'AND campaign_id IN (SELECT campaigns.id FROM campaigns INNER JOIN clients ON clients.id = campaigns.client_id WHERE EXISTS (SELECT 1 FROM effective_client_access AS eca WHERE eca.client_id = clients.id AND eca.user_id = :user_id))'
            );
        }
        $statement->execute(['draft_id' => $draftId, 'campaign_id' => $campaignId, 'user_id' => $userId]);
        return $statement->rowCount() === 1;
    }

    public static function deleteCommunityTemplateDraftForUser(int $draftId, int $campaignId, int $userId): bool
    {
        return self::withWelcomeBarrier($campaignId, static fn (): bool => self::deleteCommunityTemplateDraftRecord($draftId, $campaignId, $userId));
    }

    private static function deleteCommunityTemplateDraftRecord(int $draftId, int $campaignId, int $userId): bool
    {
        if ($draftId < 1) {
            return false;
        }
        $sql =
            'DELETE campaign_community_model_updates FROM campaign_community_model_updates '
            . 'INNER JOIN campaigns ON campaigns.id = campaign_community_model_updates.campaign_id '
            . 'INNER JOIN clients ON clients.id = campaigns.client_id '
            . 'WHERE campaign_community_model_updates.id = :draft_id AND campaign_community_model_updates.campaign_id = :campaign_id '
            . "AND campaign_community_model_updates.status = 'draft' AND EXISTS (SELECT 1 FROM effective_client_access AS eca WHERE eca.client_id = clients.id AND eca.user_id = :user_id)";
        if (!Database::isMySql()) {
            $sql =
                "DELETE FROM campaign_community_model_updates WHERE id = :draft_id AND campaign_id = :campaign_id AND status = 'draft' "
                . 'AND campaign_id IN (SELECT campaigns.id FROM campaigns INNER JOIN clients ON clients.id = campaigns.client_id WHERE EXISTS (SELECT 1 FROM effective_client_access AS eca WHERE eca.client_id = clients.id AND eca.user_id = :user_id))';
        }
        $statement = Database::connection()->prepare($sql);
        $statement->execute(['draft_id' => $draftId, 'campaign_id' => $campaignId, 'user_id' => $userId]);
        return $statement->rowCount() === 1;
    }

    /** @return list<array<string, mixed>> */
    public static function pendingSchedulesForUser(int $campaignId, int $userId): array
    {
        $broadcasts = Database::connection()->prepare(
            "SELECT campaign_broadcasts.id, campaign_broadcasts.scheduled_for, campaign_broadcasts.target_count, campaign_broadcasts.message_text, "
            . "campaign_broadcasts.image_path, campaign_broadcasts.audio_path, campaign_broadcasts.disable_replies, campaign_broadcasts.poll_options_json, campaign_broadcasts.poll_selectable_count, campaign_broadcasts.connector_job_id, "
            . "CASE WHEN campaign_broadcasts.poll_options_json IS NULL THEN 'broadcast' ELSE 'poll' END AS schedule_type "
            . 'FROM campaign_broadcasts '
            . 'INNER JOIN campaigns ON campaigns.id = campaign_broadcasts.campaign_id '
            . 'INNER JOIN clients ON clients.id = campaigns.client_id '
            . "WHERE campaign_broadcasts.campaign_id = :campaign_id AND EXISTS (SELECT 1 FROM effective_client_access AS eca WHERE eca.client_id = clients.id AND eca.user_id = :user_id) AND campaign_broadcasts.status = 'scheduled' "
            . "AND campaign_broadcasts.delivery_mode = 'scheduled' AND campaign_broadcasts.connector_job_id IS NOT NULL AND campaign_broadcasts.connector_job_id <> ''"
        );
        $broadcasts->execute(['campaign_id' => $campaignId, 'user_id' => $userId]);

        $modelUpdates = Database::connection()->prepare(
            "SELECT campaign_community_model_updates.id, campaign_community_model_updates.scheduled_for, campaign_community_model_updates.target_count, "
            . "campaign_community_model_updates.model_name, campaign_community_model_updates.model_description, campaign_community_model_updates.model_image_path, "
            . "campaign_community_model_updates.general_chat_enabled, campaign_community_model_updates.connector_job_id, 'model_update' AS schedule_type "
            . 'FROM campaign_community_model_updates '
            . 'INNER JOIN campaigns ON campaigns.id = campaign_community_model_updates.campaign_id '
            . 'INNER JOIN clients ON clients.id = campaigns.client_id '
            . "WHERE campaign_community_model_updates.campaign_id = :campaign_id AND EXISTS (SELECT 1 FROM effective_client_access AS eca WHERE eca.client_id = clients.id AND eca.user_id = :user_id) AND campaign_community_model_updates.status = 'scheduled' "
            . "AND campaign_community_model_updates.connector_job_id IS NOT NULL AND campaign_community_model_updates.connector_job_id <> ''"
        );
        $modelUpdates->execute(['campaign_id' => $campaignId, 'user_id' => $userId]);

        $broadcastSchedules = $broadcasts->fetchAll();
        $targetStatement = Database::connection()->prepare(
            'SELECT community_instance_id FROM campaign_broadcast_targets WHERE broadcast_id = :broadcast_id ORDER BY id ASC'
        );
        foreach ($broadcastSchedules as &$broadcastSchedule) {
            $targetStatement->execute(['broadcast_id' => (int) ($broadcastSchedule['id'] ?? 0)]);
            $broadcastSchedule['community_instance_ids'] = array_values(array_filter(
                array_map(static fn (array $target): int => (int) ($target['community_instance_id'] ?? 0), $targetStatement->fetchAll()),
                static fn (int $instanceId): bool => $instanceId > 0,
            ));
            $broadcastSchedule['poll_options'] = self::decodePollOptions($broadcastSchedule['poll_options_json'] ?? null);
        }
        unset($broadcastSchedule);

        $schedules = [...$broadcastSchedules, ...$modelUpdates->fetchAll()];
        usort($schedules, static fn (array $left, array $right): int => strcmp((string) $left['scheduled_for'], (string) $right['scheduled_for']));
        return $schedules;
    }

    /** @return array<string, mixed>|false */
    public static function scheduledBroadcastForUser(int $broadcastId, int $campaignId, int $userId): array|false
    {
        $statement = Database::connection()->prepare(
            'SELECT campaign_broadcasts.*, whatsapp_accounts.connection_id '
            . 'FROM campaign_broadcasts '
            . 'INNER JOIN campaigns ON campaigns.id = campaign_broadcasts.campaign_id '
            . 'INNER JOIN clients ON clients.id = campaigns.client_id '
            . 'INNER JOIN whatsapp_accounts ON whatsapp_accounts.id = COALESCE(campaign_broadcasts.whatsapp_account_id, campaigns.whatsapp_account_id) '
            . "WHERE campaign_broadcasts.id = :broadcast_id AND campaign_broadcasts.campaign_id = :campaign_id AND EXISTS (SELECT 1 FROM effective_client_access AS eca WHERE eca.client_id = clients.id AND eca.user_id = :user_id) "
            . "AND campaign_broadcasts.status = 'scheduled' AND campaign_broadcasts.delivery_mode = 'scheduled' "
            . "AND campaign_broadcasts.connector_job_id IS NOT NULL AND campaign_broadcasts.connector_job_id <> '' LIMIT 1"
        );
        $statement->execute(['broadcast_id' => $broadcastId, 'campaign_id' => $campaignId, 'user_id' => $userId]);
        $schedule = $statement->fetch();
        if (!is_array($schedule)) {
            return false;
        }
        // PostgreSQL stores connection_id in CHAR(32); connector identities and
        // dispatch-guard lookups must use the unpadded value.
        $schedule['connection_id'] = rtrim((string) $schedule['connection_id']);
        $targets = Database::connection()->prepare(
            'SELECT community_instance_id FROM campaign_broadcast_targets WHERE broadcast_id = :broadcast_id ORDER BY id ASC'
        );
        $targets->execute(['broadcast_id' => $broadcastId]);
        $schedule['community_instance_ids'] = array_values(array_filter(
            array_map(static fn (array $target): int => (int) ($target['community_instance_id'] ?? 0), $targets->fetchAll()),
            static fn (int $instanceId): bool => $instanceId > 0,
        ));
        $schedule['schedule_type'] = ($schedule['poll_options_json'] ?? null) === null ? 'broadcast' : 'poll';
        $schedule['poll_options'] = self::decodePollOptions($schedule['poll_options_json'] ?? null);
        return $schedule;
    }

    /** @return list<string> */
    private static function decodePollOptions(mixed $value): array
    {
        if (!is_string($value) || trim($value) === '') {
            return [];
        }
        try {
            $decoded = json_decode($value, true, 32, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return [];
        }
        if (!is_array($decoded)) {
            return [];
        }
        return array_values(array_filter(
            array_map(static fn (mixed $option): string => is_string($option) ? trim($option) : '', $decoded),
            static fn (string $option): bool => $option !== '',
        ));
    }

    /** @return array<string, mixed>|false */
    public static function scheduledCommunityTemplateUpdateForUser(int $updateId, int $campaignId, int $userId): array|false
    {
        $statement = Database::connection()->prepare(
            'SELECT campaign_community_model_updates.*, whatsapp_accounts.connection_id '
            . 'FROM campaign_community_model_updates '
            . 'INNER JOIN campaigns ON campaigns.id = campaign_community_model_updates.campaign_id '
            . 'INNER JOIN clients ON clients.id = campaigns.client_id '
            . 'INNER JOIN whatsapp_accounts ON whatsapp_accounts.id = campaigns.whatsapp_account_id '
            . "WHERE campaign_community_model_updates.id = :update_id AND campaign_community_model_updates.campaign_id = :campaign_id AND EXISTS (SELECT 1 FROM effective_client_access AS eca WHERE eca.client_id = clients.id AND eca.user_id = :user_id) "
            . "AND campaign_community_model_updates.status = 'scheduled' AND campaign_community_model_updates.connector_job_id IS NOT NULL "
            . "AND campaign_community_model_updates.connector_job_id <> '' LIMIT 1"
        );
        $statement->execute(['update_id' => $updateId, 'campaign_id' => $campaignId, 'user_id' => $userId]);
        return $statement->fetch();
    }

    public static function rescheduleBroadcastForUser(int $broadcastId, int $campaignId, int $userId, string $scheduledFor): bool
    {
        $sql =
            'UPDATE campaign_broadcasts '
            . 'INNER JOIN campaigns ON campaigns.id = campaign_broadcasts.campaign_id '
            . 'INNER JOIN clients ON clients.id = campaigns.client_id '
            . 'SET campaign_broadcasts.scheduled_for = :scheduled_for '
            . "WHERE campaign_broadcasts.id = :broadcast_id AND campaign_broadcasts.campaign_id = :campaign_id AND EXISTS (SELECT 1 FROM effective_client_access AS eca WHERE eca.client_id = clients.id AND eca.user_id = :user_id) AND campaign_broadcasts.status = 'scheduled'";
        if (!Database::isMySql()) {
            $sql =
                'UPDATE campaign_broadcasts SET scheduled_for = :scheduled_for WHERE id = :broadcast_id AND campaign_id = :campaign_id '
                . "AND status = 'scheduled' AND campaign_id IN (SELECT campaigns.id FROM campaigns INNER JOIN clients ON clients.id = campaigns.client_id WHERE EXISTS (SELECT 1 FROM effective_client_access AS eca WHERE eca.client_id = clients.id AND eca.user_id = :user_id))";
        }
        $statement = Database::connection()->prepare($sql);
        $statement->execute(['scheduled_for' => $scheduledFor, 'broadcast_id' => $broadcastId, 'campaign_id' => $campaignId, 'user_id' => $userId]);
        return $statement->rowCount() === 1 || self::scheduledBroadcastForUser($broadcastId, $campaignId, $userId) !== false;
    }

    public static function rescheduleCommunityTemplateUpdateForUser(int $updateId, int $campaignId, int $userId, string $scheduledFor): bool
    {
        $sql =
            'UPDATE campaign_community_model_updates '
            . 'INNER JOIN campaigns ON campaigns.id = campaign_community_model_updates.campaign_id '
            . 'INNER JOIN clients ON clients.id = campaigns.client_id '
            . 'SET campaign_community_model_updates.scheduled_for = :scheduled_for '
            . "WHERE campaign_community_model_updates.id = :update_id AND campaign_community_model_updates.campaign_id = :campaign_id AND EXISTS (SELECT 1 FROM effective_client_access AS eca WHERE eca.client_id = clients.id AND eca.user_id = :user_id) AND campaign_community_model_updates.status = 'scheduled'";
        if (!Database::isMySql()) {
            $sql =
                'UPDATE campaign_community_model_updates SET scheduled_for = :scheduled_for WHERE id = :update_id AND campaign_id = :campaign_id '
                . "AND status = 'scheduled' AND campaign_id IN (SELECT campaigns.id FROM campaigns INNER JOIN clients ON clients.id = campaigns.client_id WHERE EXISTS (SELECT 1 FROM effective_client_access AS eca WHERE eca.client_id = clients.id AND eca.user_id = :user_id))";
        }
        $statement = Database::connection()->prepare($sql);
        $statement->execute(['scheduled_for' => $scheduledFor, 'update_id' => $updateId, 'campaign_id' => $campaignId, 'user_id' => $userId]);
        return $statement->rowCount() === 1 || self::scheduledCommunityTemplateUpdateForUser($updateId, $campaignId, $userId) !== false;
    }

    public static function deleteScheduledBroadcastForUser(int $broadcastId, int $campaignId, int $userId): bool
    {
        $sql = Database::isMySql() ?
            'DELETE campaign_broadcasts FROM campaign_broadcasts '
            . 'INNER JOIN campaigns ON campaigns.id = campaign_broadcasts.campaign_id '
            . 'INNER JOIN clients ON clients.id = campaigns.client_id '
            . 'WHERE campaign_broadcasts.id = :broadcast_id AND campaign_broadcasts.campaign_id = :campaign_id AND EXISTS (SELECT 1 FROM effective_client_access AS eca WHERE eca.client_id = clients.id AND eca.user_id = :user_id) AND campaign_broadcasts.status = :status'
            : 'DELETE FROM campaign_broadcasts WHERE id = :broadcast_id AND campaign_id = :campaign_id AND status = :status '
            . 'AND campaign_id IN (SELECT campaigns.id FROM campaigns INNER JOIN clients ON clients.id = campaigns.client_id WHERE EXISTS (SELECT 1 FROM effective_client_access AS eca WHERE eca.client_id = clients.id AND eca.user_id = :user_id))';
        $statement = Database::connection()->prepare($sql);
        $statement->execute(['broadcast_id' => $broadcastId, 'campaign_id' => $campaignId, 'user_id' => $userId, 'status' => 'scheduled']);
        return $statement->rowCount() === 1;
    }

    public static function deleteScheduledCommunityTemplateUpdateForUser(int $updateId, int $campaignId, int $userId): bool
    {
        $sql = Database::isMySql() ?
            'DELETE campaign_community_model_updates FROM campaign_community_model_updates '
            . 'INNER JOIN campaigns ON campaigns.id = campaign_community_model_updates.campaign_id '
            . 'INNER JOIN clients ON clients.id = campaigns.client_id '
            . 'WHERE campaign_community_model_updates.id = :update_id AND campaign_community_model_updates.campaign_id = :campaign_id AND EXISTS (SELECT 1 FROM effective_client_access AS eca WHERE eca.client_id = clients.id AND eca.user_id = :user_id) AND campaign_community_model_updates.status = :status'
            : 'DELETE FROM campaign_community_model_updates WHERE id = :update_id AND campaign_id = :campaign_id AND status = :status '
            . 'AND campaign_id IN (SELECT campaigns.id FROM campaigns INNER JOIN clients ON clients.id = campaigns.client_id WHERE EXISTS (SELECT 1 FROM effective_client_access AS eca WHERE eca.client_id = clients.id AND eca.user_id = :user_id))';
        $statement = Database::connection()->prepare($sql);
        $statement->execute(['update_id' => $updateId, 'campaign_id' => $campaignId, 'user_id' => $userId, 'status' => 'scheduled']);
        return $statement->rowCount() === 1;
    }

    /**
     * @return array{instance_id: int, connection_id: string, creation_key: string, community_name: string, community_description: string, community_image_path: ?string, general_chat_enabled: bool, sequence: int}
     */
    public static function reserveNextCommunity(int $campaignId, int $userId): array
    {
        $pdo = Database::connection();
        $pdo->beginTransaction();
        try {
            $query = 'SELECT campaigns.id, campaigns.community_jid, campaigns.community_name, campaigns.community_description, campaigns.community_image_path, campaigns.community_settings, '
                . 'whatsapp_accounts.connection_id FROM campaigns '
                . 'INNER JOIN clients ON clients.id = campaigns.client_id '
                . 'INNER JOIN whatsapp_accounts ON whatsapp_accounts.id = campaigns.whatsapp_account_id '
                . 'WHERE campaigns.id = :campaign_id AND EXISTS (SELECT 1 FROM effective_client_access AS eca WHERE eca.client_id = clients.id AND eca.user_id = :user_id) '
                . 'AND whatsapp_accounts.connection_status = :connection_status LIMIT 1';
            if (Database::supportsForUpdate()) {
                $query .= ' FOR UPDATE';
            }
            $campaignQuery = $pdo->prepare($query);
            $campaignQuery->execute(['campaign_id' => $campaignId, 'user_id' => $userId, 'connection_status' => 'connected']);
            $campaign = $campaignQuery->fetch();
            if (!is_array($campaign) || !is_string($campaign['community_jid']) || $campaign['community_jid'] === '') {
                throw new LogicException('Conecte o WhatsApp e crie a primeira Comunidade antes de adicionar outra.');
            }
            CampaignWhatsAppAccountRepository::assertNoPendingNumberAddition($pdo, $campaignId);

            $initialPending = $pdo->prepare("SELECT id FROM campaign_community_creation_operations WHERE campaign_id = :campaign_id "
                . "AND operation_kind = 'initial' AND progress NOT IN ('completed','retired_uncertain') LIMIT 1");
            $initialPending->execute(['campaign_id' => $campaignId]);
            if ($initialPending->fetchColumn() !== false) {
                throw new LogicException('Conclua a reconciliação da Comunidade principal antes de criar outra.');
            }

            $baseName = trim((string) ($campaign['community_name'] ?? ''));
            if ($baseName === '') {
                throw new LogicException('Configure o modelo da Comunidade antes de adicionar outra.');
            }
            $unfinished = $pdo->prepare('SELECT operations.instance_id,operations.creation_key,operations.connection_id,operations.payload_json,'
                . 'instances.community_sequence,instances.community_name,instances.community_description,instances.community_image_path '
                . 'FROM campaign_community_creation_operations AS operations '
                . 'INNER JOIN campaign_community_instances AS instances ON instances.id = operations.instance_id '
                . "WHERE operations.campaign_id = :campaign_id AND operations.operation_kind = 'additional' "
                . "AND operations.progress NOT IN ('completed','retired_uncertain') ORDER BY operations.id ASC LIMIT 2");
            $unfinished->execute(['campaign_id' => $campaignId]);
            $unfinishedRows = $unfinished->fetchAll();
            if (count($unfinishedRows) > 1) {
                throw new LogicException('Há múltiplas criações pendentes; reconcilie-as antes de criar outra Comunidade.');
            }
            $unfinishedRow = $unfinishedRows[0] ?? null;
            if (is_array($unfinishedRow)) {
                if (!hash_equals(
                    rtrim((string) $unfinishedRow['connection_id']),
                    rtrim((string) $campaign['connection_id'])
                )) {
                    throw new LogicException('A criação pendente requer a conexão WhatsApp original.');
                }
                $payload = json_decode((string) $unfinishedRow['payload_json'], true);
                if (!is_array($payload)) {
                    throw new LogicException('Parâmetros da criação pendente estão indisponíveis.');
                }
                $pdo->commit();
                return ['instance_id' => (int) $unfinishedRow['instance_id'],
                    'connection_id' => rtrim((string) $unfinishedRow['connection_id']),
                    'creation_key' => rtrim((string) $unfinishedRow['creation_key']),
                    'community_name' => (string) $unfinishedRow['community_name'],
                    'community_description' => (string) ($unfinishedRow['community_description'] ?? ''),
                    'community_image_path' => $unfinishedRow['community_image_path'],
                    'general_chat_enabled' => ($payload['generalChatEnabled'] ?? false) === true,
                    'creation_payload' => $payload,
                    'sequence' => (int) $unfinishedRow['community_sequence']];
            }
            $creating = $pdo->prepare('SELECT id,community_jid,creation_key,reservation_connection_id,community_sequence,community_name,community_description,community_image_path '
                . 'FROM campaign_community_instances WHERE campaign_id = :campaign_id AND status = :status ORDER BY id ASC LIMIT 2');
            $creating->execute(['campaign_id' => $campaignId, 'status' => 'creating']);
            $pendingRows = $creating->fetchAll();
            if (count($pendingRows) > 1) {
                throw new LogicException('Há múltiplas Comunidades pendentes; reconcilie-as antes de criar outra.');
            }
            $pending = $pendingRows[0] ?? null;
            if (is_array($pending)) {
                if ($pending['community_jid'] !== null
                    || (string) ($pending['reservation_connection_id'] ?? '') === ''
                    || !hash_equals(
                        rtrim((string) ($pending['reservation_connection_id'] ?? '')),
                        rtrim((string) $campaign['connection_id'])
                    )
                    || !is_string($pending['creation_key'] ?? null)
                    || preg_match('/^[a-f0-9]{32}$/D', $pending['creation_key']) !== 1) {
                    throw new LogicException('Uma importação ou criação anterior requer reconciliação antes de adicionar outra Comunidade.');
                }
                $savedSettings = is_string($campaign['community_settings'] ?? null)
                    ? json_decode($campaign['community_settings'], true) : [];
                $pdo->commit();
                return ['instance_id' => (int) $pending['id'],
                    'connection_id' => rtrim((string) $pending['reservation_connection_id']),
                    'creation_key' => (string) $pending['creation_key'],
                    'community_name' => (string) $pending['community_name'],
                    'community_description' => (string) ($pending['community_description'] ?? ''),
                    'community_image_path' => is_string($pending['community_image_path'] ?? null)
                        ? $pending['community_image_path'] : null,
                    'general_chat_enabled' => is_array($savedSettings) && ($savedSettings['generalChatEnabled'] ?? false) === true,
                    'sequence' => (int) $pending['community_sequence']];
            }

            $sequenceQuery = $pdo->prepare('SELECT COALESCE(MAX(community_sequence), 0) + 1 FROM campaign_community_instances WHERE campaign_id = :campaign_id');
            $sequenceQuery->execute(['campaign_id' => $campaignId]);
            $sequence = max(2, (int) $sequenceQuery->fetchColumn());
            $creationKey = bin2hex(random_bytes(16));
            $fullName = $baseName . ' #' . $sequence;
            $insert = $pdo->prepare(
                'INSERT INTO campaign_community_instances (campaign_id, community_sequence, community_name, community_description, community_image_path, creation_key, reservation_connection_id, status) '
                . 'VALUES (:campaign_id, :sequence, :community_name, :community_description, :community_image_path, :creation_key, :reservation_connection_id, :status)'
            );
            $insert->execute([
                'campaign_id' => $campaignId,
                'sequence' => $sequence,
                'community_name' => $fullName,
                'community_description' => (string) ($campaign['community_description'] ?? ''),
                'community_image_path' => is_string($campaign['community_image_path'] ?? null) ? $campaign['community_image_path'] : null,
                'creation_key' => $creationKey,
                'reservation_connection_id' => rtrim((string) $campaign['connection_id']),
                'status' => 'creating',
            ]);
            $instanceId = (int) Database::lastInsertId($pdo);
            $savedSettings = is_string($campaign['community_settings'] ?? null) ? json_decode($campaign['community_settings'], true) : [];
            $generalChatEnabled = is_array($savedSettings) && ($savedSettings['generalChatEnabled'] ?? false) === true;
            $pdo->commit();
            return [
                'instance_id' => $instanceId,
                'connection_id' => rtrim((string) $campaign['connection_id']),
                'creation_key' => $creationKey,
                'community_name' => $fullName,
                'community_description' => (string) ($campaign['community_description'] ?? ''),
                'community_image_path' => is_string($campaign['community_image_path'] ?? null) ? $campaign['community_image_path'] : null,
                'general_chat_enabled' => $generalChatEnabled,
                'sequence' => $sequence,
            ];
        } catch (Throwable $exception) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $exception;
        }
    }

    public static function activateReservedCommunity(int $instanceId, int $campaignId, int $userId, string $communityId, ?string $inviteUrl = null): void
    {
        self::withWelcomeBarrier($campaignId, static fn () => self::persistReservedCommunity($instanceId, $campaignId, $userId, $communityId, $inviteUrl));
    }

    private static function persistReservedCommunity(int $instanceId, int $campaignId, int $userId, string $communityId, ?string $inviteUrl = null): void
    {
        if ($inviteUrl !== null && preg_match('#^https://chat\.whatsapp\.com/[A-Za-z0-9_-]{8,64}$#D', $inviteUrl) !== 1) {
            throw new InvalidArgumentException('Convite da Comunidade inválido.');
        }
        $sql = Database::isMySql() ? (
            'UPDATE campaign_community_instances '
            . 'INNER JOIN campaigns ON campaigns.id = campaign_community_instances.campaign_id '
            . 'INNER JOIN clients ON clients.id = campaigns.client_id '
            . 'SET campaign_community_instances.community_jid = :community_jid, campaign_community_instances.invite_url = :invite_url, campaign_community_instances.status = :active_status '
            . 'WHERE campaign_community_instances.id = :instance_id AND campaign_community_instances.campaign_id = :campaign_id '
            . 'AND campaign_community_instances.status = :creating_status AND EXISTS (SELECT 1 FROM effective_client_access AS eca WHERE eca.client_id = clients.id AND eca.user_id = :user_id)'
        ) : (
            'UPDATE campaign_community_instances SET community_jid = :community_jid, invite_url = :invite_url, status = :active_status '
                . 'WHERE id = :instance_id AND campaign_id = :campaign_id AND status = :creating_status '
                . 'AND campaign_id IN (SELECT campaigns.id FROM campaigns INNER JOIN clients ON clients.id = campaigns.client_id WHERE EXISTS (SELECT 1 FROM effective_client_access AS eca WHERE eca.client_id = clients.id AND eca.user_id = :user_id))'
        );
        $statement = Database::connection()->prepare($sql);
        $statement->execute([
            'community_jid' => $communityId,
            'invite_url' => $inviteUrl,
            'active_status' => 'active',
            'creating_status' => 'creating',
            'instance_id' => $instanceId,
            'campaign_id' => $campaignId,
            'user_id' => $userId,
        ]);
        if ($statement->rowCount() !== 1) {
            $already = Database::connection()->prepare('SELECT community_jid,invite_url,status FROM campaign_community_instances '
                . 'WHERE id = :instance_id AND campaign_id = :campaign_id '
                . 'AND campaign_id IN (SELECT campaigns.id FROM campaigns INNER JOIN clients ON clients.id = campaigns.client_id '
                . 'WHERE EXISTS (SELECT 1 FROM effective_client_access AS eca WHERE eca.client_id = clients.id AND eca.user_id = :user_id))');
            $already->execute(['instance_id' => $instanceId, 'campaign_id' => $campaignId, 'user_id' => $userId]);
            $row = $already->fetch();
            if (is_array($row) && (string) $row['status'] === 'active'
                && (string) $row['community_jid'] === $communityId
                && (string) ($row['invite_url'] ?? '') === (string) ($inviteUrl ?? '')) {
                return;
            }
            throw new LogicException('Não foi possível confirmar a nova Comunidade desta campanha.');
        }
    }

    public static function markReservedCommunityFailed(int $instanceId, int $campaignId, int $userId): void
    {
        if (Database::isMySql()) {
            $statement = Database::connection()->prepare(
                'UPDATE campaign_community_instances '
                . 'INNER JOIN campaigns ON campaigns.id = campaign_community_instances.campaign_id '
                . 'INNER JOIN clients ON clients.id = campaigns.client_id SET campaign_community_instances.status = :failed_status '
                . 'WHERE campaign_community_instances.id = :instance_id AND campaign_community_instances.campaign_id = :campaign_id '
                . 'AND campaign_community_instances.status = :creating_status AND EXISTS (SELECT 1 FROM effective_client_access AS eca WHERE eca.client_id = clients.id AND eca.user_id = :user_id)'
            );
        } else {
            $statement = Database::connection()->prepare(
                'UPDATE campaign_community_instances SET status = :failed_status WHERE id = :instance_id AND campaign_id = :campaign_id '
                . 'AND status = :creating_status AND campaign_id IN (SELECT campaigns.id FROM campaigns INNER JOIN clients ON clients.id = campaigns.client_id WHERE EXISTS (SELECT 1 FROM effective_client_access AS eca WHERE eca.client_id = clients.id AND eca.user_id = :user_id))'
            );
        }
        $statement->execute([
            'failed_status' => 'failed',
            'creating_status' => 'creating',
            'instance_id' => $instanceId,
            'campaign_id' => $campaignId,
            'user_id' => $userId,
        ]);
    }

    public static function updateCommunityInvite(int $campaignId, int $sequence, string $inviteUrl): void
    {
        $statement = Database::connection()->prepare(
            'UPDATE campaign_community_instances SET invite_url = :invite_url WHERE campaign_id = :campaign_id AND community_sequence = :sequence '
            . 'AND status = :status'
        );
        $statement->execute(['invite_url' => $inviteUrl, 'campaign_id' => $campaignId, 'sequence' => $sequence, 'status' => 'active']);
    }

    public static function markCommunityFull(int $campaignId, int $sequence): void
    {
        $statement = Database::connection()->prepare(
            'UPDATE campaign_community_instances SET status = :full_status WHERE campaign_id = :campaign_id AND community_sequence = :sequence '
            . 'AND status = :active_status'
        );
        $statement->execute(['full_status' => 'full', 'active_status' => 'active', 'campaign_id' => $campaignId, 'sequence' => $sequence]);
    }

    /** @return array{connection_id: string, creation_key: string} */
    public static function beginCommunityCreation(
        int $campaignId,
        int $userId,
        string $communityName,
        string $communityDescription,
        ?string $expectedCreationKey = null
    ): array {
        if ($expectedCreationKey !== null && preg_match('/^[a-f0-9]{32}$/D', $expectedCreationKey) !== 1) {
            throw new InvalidArgumentException('Identidade de criação inválida.');
        }
        $pdo = Database::connection();
        $pdo->beginTransaction();
        try {
            $query = 'SELECT campaigns.id, campaigns.status, campaigns.community_jid, campaigns.creation_key, campaigns.creation_connection_id, whatsapp_accounts.connection_id FROM campaigns '
                . 'INNER JOIN clients ON clients.id = campaigns.client_id '
                . 'INNER JOIN whatsapp_accounts ON whatsapp_accounts.id = campaigns.whatsapp_account_id '
                . 'WHERE campaigns.id = :campaign_id AND EXISTS (SELECT 1 FROM effective_client_access AS eca WHERE eca.client_id = clients.id AND eca.user_id = :user_id) '
                . 'AND whatsapp_accounts.connection_status = :connection_status LIMIT 1';
            if (Database::supportsForUpdate()) {
                $query .= ' FOR UPDATE';
            }
            $statement = $pdo->prepare($query);
            $statement->execute([
                'campaign_id' => $campaignId,
                'user_id' => $userId,
                'connection_status' => 'connected',
            ]);
            $campaign = $statement->fetch();
            if (!is_array($campaign) || !in_array((string) $campaign['status'], ['draft', 'failed', 'creating'], true)) {
                throw new LogicException('Esta campanha não está disponível para criar uma Comunidade agora.');
            }
            CampaignWhatsAppAccountRepository::assertNoPendingNumberAddition($pdo, $campaignId);
            if (is_string($campaign['community_jid']) && $campaign['community_jid'] !== '') {
                throw new LogicException('Esta campanha já possui uma Comunidade vinculada.');
            }
            $group = $pdo->prepare('SELECT id FROM campaign_group_instances WHERE campaign_id = :campaign_id LIMIT 1');
            $group->execute(['campaign_id' => $campaignId]);
            if ($group->fetch()) {
                throw new LogicException('Crie a Comunidade antes do primeiro grupo desta campanha.');
            }

            if ((string) $campaign['status'] === 'creating') {
                if (!is_string($campaign['creation_key'] ?? null)
                    || preg_match('/^[a-f0-9]{32}$/D', $campaign['creation_key']) !== 1
                    || ($expectedCreationKey !== null && !hash_equals($campaign['creation_key'], $expectedCreationKey))
                    || !is_string($campaign['creation_connection_id'] ?? null)
                    || !hash_equals(rtrim($campaign['creation_connection_id']), rtrim((string) $campaign['connection_id']))) {
                    throw new LogicException('A criação pendente requer reconciliação na conexão original.');
                }
                $payloadQuery = $pdo->prepare('SELECT payload_json FROM campaign_community_creation_operations '
                    . 'WHERE campaign_id = :campaign_id AND creation_key = :creation_key AND operation_kind = :kind');
                $payloadQuery->execute(['campaign_id' => $campaignId,
                    'creation_key' => $campaign['creation_key'], 'kind' => 'initial']);
                $savedPayload = $payloadQuery->fetchColumn();
                $payload = is_string($savedPayload) ? json_decode($savedPayload, true) : null;
                $pdo->commit();
                return ['connection_id' => rtrim($campaign['creation_connection_id']),
                    'creation_key' => $campaign['creation_key'],
                    'creation_payload' => is_array($payload) ? $payload : null];
            }

            $creationKey = $expectedCreationKey ?? bin2hex(random_bytes(16));
            $update = $pdo->prepare(
                'UPDATE campaigns SET status = :status, structure_type = :structure_type, community_name = :community_name, '
                . 'community_description = :community_description, creation_key = :creation_key, '
                . 'creation_connection_id = :creation_connection_id WHERE id = :campaign_id'
            );
            $update->execute([
                'status' => 'creating',
                'structure_type' => 'community',
                'community_name' => $communityName,
                'community_description' => $communityDescription,
                'creation_key' => $creationKey,
                'creation_connection_id' => rtrim((string) $campaign['connection_id']),
                'campaign_id' => $campaignId,
            ]);
            $pdo->commit();
            return ['connection_id' => rtrim((string) $campaign['connection_id']),
                'creation_key' => $creationKey, 'creation_payload' => null];
        } catch (Throwable $exception) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $exception;
        }
    }

    public static function activateCommunity(int $campaignId, int $userId, string $communityId, ?string $inviteUrl = null): void
    {
        if ($inviteUrl !== null && preg_match('#^https://chat\.whatsapp\.com/[A-Za-z0-9_-]{8,64}$#D', $inviteUrl) !== 1) {
            throw new InvalidArgumentException('Convite da Comunidade inválido.');
        }
        $pdo = Database::connection();
        $pdo->beginTransaction();
        try {
            $smartLinkToken = bin2hex(random_bytes(16));
            CampaignWhatsAppAccountRepository::assertCampaignWelcomeAvailable($pdo, $campaignId);
            $sql = Database::isMySql() ? (
                'UPDATE campaigns INNER JOIN clients ON clients.id = campaigns.client_id '
                . 'SET campaigns.status = :active_status, campaigns.structure_type = :structure_type, campaigns.community_jid = :community_jid, '
                . 'campaigns.smart_link_token = COALESCE(campaigns.smart_link_token, :smart_link_token), campaigns.activated_at = CURRENT_TIMESTAMP '
                . 'WHERE campaigns.id = :campaign_id AND EXISTS (SELECT 1 FROM effective_client_access AS eca WHERE eca.client_id = clients.id AND eca.user_id = :user_id) AND campaigns.status = :creating_status'
            ) : (
                'UPDATE campaigns SET status = :active_status, structure_type = :structure_type, community_jid = :community_jid, '
                    . 'smart_link_token = COALESCE(smart_link_token, :smart_link_token), activated_at = CURRENT_TIMESTAMP WHERE id = :campaign_id '
                    . 'AND status = :creating_status AND client_id IN (SELECT client_id FROM effective_client_access WHERE user_id = :user_id)'
            );
            $statement = $pdo->prepare($sql);
            $statement->execute([
                'active_status' => 'active',
                'structure_type' => 'community',
                'community_jid' => $communityId,
                'smart_link_token' => $smartLinkToken,
                'creating_status' => 'creating',
                'campaign_id' => $campaignId,
                'user_id' => $userId,
            ]);
            if ($statement->rowCount() !== 1) {
                throw new LogicException('Não foi possível confirmar a Comunidade desta campanha.');
            }

            $campaign = self::forUser($campaignId, $userId);
            if (!is_array($campaign)) {
                throw new LogicException('Não foi possível registrar a Comunidade desta campanha.');
            }
            $instanceQuery = match (Database::driver()) {
                'mysql' => 'INSERT INTO campaign_community_instances (campaign_id, community_jid, community_sequence, community_name, community_description, community_image_path, invite_url, status) '
                    . 'VALUES (:campaign_id, :community_jid, 1, :community_name, :community_description, :community_image_path, :invite_url, :status) '
                    . 'ON DUPLICATE KEY UPDATE community_jid = VALUES(community_jid), invite_url = VALUES(invite_url), status = VALUES(status)',
                'pgsql' => 'INSERT INTO campaign_community_instances (campaign_id, community_jid, community_sequence, community_name, community_description, community_image_path, invite_url, status) '
                    . 'VALUES (:campaign_id, :community_jid, 1, :community_name, :community_description, :community_image_path, :invite_url, :status) '
                    . 'ON CONFLICT (campaign_id, community_sequence) DO UPDATE SET community_jid = excluded.community_jid, invite_url = excluded.invite_url, status = excluded.status',
                default => 'INSERT OR IGNORE INTO campaign_community_instances (campaign_id, community_jid, community_sequence, community_name, community_description, community_image_path, invite_url, status) '
                    . 'VALUES (:campaign_id, :community_jid, 1, :community_name, :community_description, :community_image_path, :invite_url, :status)',
            };
            $instance = Database::connection()->prepare($instanceQuery);
            $instance->execute([
                'campaign_id' => $campaignId,
                'community_jid' => $communityId,
                'community_name' => trim((string) $campaign['community_name']) . ' #1',
                'community_description' => (string) ($campaign['community_description'] ?? ''),
                'community_image_path' => is_string($campaign['community_image_path'] ?? null) ? $campaign['community_image_path'] : null,
                'invite_url' => $inviteUrl,
                'status' => 'active',
            ]);
            $pdo->commit();
        } catch (Throwable $exception) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $exception;
        }
    }

    /**
     * @param array{group_name: string, group_description: string, access_mode: string, admin_only: bool, group_capacity: int, group_image_path: ?string} $group
     * @return array{connection_id: string, creation_key: string, smart_link_token: string, community_jid: ?string}
     */
    public static function beginInitialGroupCreation(int $campaignId, int $userId, array $group, ?string $operationKey = null): array
    {
        if ($operationKey !== null && preg_match('/^[a-f0-9]{32}$/D', $operationKey) !== 1) {
            throw new InvalidArgumentException('Identidade de criação inválida.');
        }
        $pdo = Database::connection();
        $pdo->beginTransaction();
        try {
            $query = 'SELECT campaigns.id, campaigns.status, campaigns.community_jid, whatsapp_accounts.connection_id FROM campaigns '
                . 'INNER JOIN clients ON clients.id = campaigns.client_id '
                . 'INNER JOIN whatsapp_accounts ON whatsapp_accounts.id = campaigns.whatsapp_account_id '
                . 'WHERE campaigns.id = :campaign_id AND EXISTS (SELECT 1 FROM effective_client_access AS eca WHERE eca.client_id = clients.id AND eca.user_id = :user_id) '
                . 'AND whatsapp_accounts.connection_status = :connection_status LIMIT 1';
            if (Database::supportsForUpdate()) {
                $query .= ' FOR UPDATE';
            }
            $statement = $pdo->prepare($query);
            $statement->execute([
                'campaign_id' => $campaignId,
                'user_id' => $userId,
                'connection_status' => 'connected',
            ]);
            $campaign = $statement->fetch();
            if (!is_array($campaign) || !in_array((string) $campaign['status'], ['draft', 'failed'], true)) {
                throw new LogicException('Esta campanha não está disponível para criar um grupo agora.');
            }
            CampaignWhatsAppAccountRepository::assertNoPendingNumberAddition($pdo, $campaignId);
            $existingGroup = $pdo->prepare('SELECT id FROM campaign_group_instances WHERE campaign_id = :campaign_id LIMIT 1');
            $existingGroup->execute(['campaign_id' => $campaignId]);
            if ($existingGroup->fetch()) {
                throw new LogicException('Esta campanha já possui um grupo de entrada.');
            }

            $creationKey = $operationKey ?? bin2hex(random_bytes(16));
            $smartLinkToken = bin2hex(random_bytes(16));
            $communityId = is_string($campaign['community_jid']) && $campaign['community_jid'] !== '' ? $campaign['community_jid'] : null;
            $update = $pdo->prepare(
                'UPDATE campaigns SET status = :status, structure_type = :structure_type, group_name = :group_name, '
                . 'group_description = :group_description, group_access_mode = :group_access_mode, '
                . 'group_admin_only = :group_admin_only, group_capacity = :group_capacity, smart_link_token = :smart_link_token, '
                . 'creation_key = :creation_key, group_image_path = :group_image_path WHERE id = :campaign_id'
            );
            $update->execute([
                'status' => 'creating',
                'structure_type' => $communityId === null ? 'group' : 'community',
                'group_name' => $group['group_name'],
                'group_description' => $group['group_description'],
                'group_access_mode' => $group['access_mode'],
                'group_admin_only' => $group['admin_only'] ? 1 : 0,
                'group_capacity' => $group['group_capacity'],
                'smart_link_token' => $smartLinkToken,
                'creation_key' => $creationKey,
                'group_image_path' => $group['group_image_path'],
                'campaign_id' => $campaignId,
            ]);
            $payload = ['groupName' => $group['group_name'],'description' => $group['group_description'],
                'accessMode' => $group['access_mode'],'adminOnly' => (bool)$group['admin_only'],'picturePath' => $group['group_image_path']];
            if ($communityId !== null) {
                $payload['communityId'] = $communityId;
            }
            CampaignGroupProvisionWorkflow::enqueue(
                $pdo,
                $campaignId,
                $userId,
                $creationKey,
                'initial',
                rtrim((string)$campaign['connection_id']),
                null,
                $payload
            );
            $pdo->commit();
            return [
                'connection_id' => rtrim((string) $campaign['connection_id']),
                'creation_key' => $creationKey,
                'smart_link_token' => $smartLinkToken,
                'community_jid' => $communityId,
            ];
        } catch (Throwable $exception) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $exception;
        }
    }

    /** @param array{group_id: string, invite_url: ?string, member_count: int, community_id: ?string} $group */
    public static function activateInitialGroup(int $campaignId, int $userId, array $group): void
    {
        $pdo = Database::connection();
        $ownsTransaction = !$pdo->inTransaction();
        if ($ownsTransaction) {
            $pdo->beginTransaction();
        }
        try {
            $campaign = self::ownedCampaignForUpdate($pdo, $campaignId, $userId);
            if (!is_array($campaign) || (string) $campaign['status'] !== 'creating') {
                throw new LogicException('Esta criação de grupo não está mais disponível.');
            }

            $insert = $pdo->prepare(
                'INSERT INTO campaign_group_instances (campaign_id, group_jid, invite_url, group_sequence, member_count, status, last_members_checked_at) '
                . 'VALUES (:campaign_id, :group_jid, :invite_url, 1, :member_count, :status, CURRENT_TIMESTAMP)'
            );
            $insert->execute([
                'campaign_id' => $campaignId,
                'group_jid' => $group['group_id'],
                'invite_url' => $group['invite_url'],
                'member_count' => max(0, $group['member_count']),
                'status' => 'active',
            ]);

            $update = $pdo->prepare(
                'UPDATE campaigns SET status = :status, community_jid = :community_jid, activated_at = CURRENT_TIMESTAMP WHERE id = :campaign_id'
            );
            $update->execute([
                'status' => 'active',
                'community_jid' => $group['community_id'],
                'campaign_id' => $campaignId,
            ]);
            if ($ownsTransaction) {
                $pdo->commit();
            }
        } catch (Throwable $exception) {
            if ($ownsTransaction && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $exception;
        }
    }

    public static function markInitialCreationFailed(int $campaignId, int $userId): void
    {
        CampaignGroupProvisionWorkflow::assertNoPending(Database::connection(), $campaignId);
        $statement = Database::connection()->prepare(
            'UPDATE campaigns INNER JOIN clients ON clients.id = campaigns.client_id '
            . 'SET campaigns.status = :failed_status WHERE campaigns.id = :campaign_id AND EXISTS (SELECT 1 FROM effective_client_access AS eca WHERE eca.client_id = clients.id AND eca.user_id = :user_id) AND campaigns.status = :creating_status'
        );
        if (!Database::isMySql()) {
            $statement = Database::connection()->prepare(
                'UPDATE campaigns SET status = :failed_status WHERE id = :campaign_id AND status = :creating_status '
                . 'AND client_id IN (SELECT client_id FROM effective_client_access WHERE user_id = :user_id)'
            );
        }
        $statement->execute([
            'failed_status' => 'failed',
            'creating_status' => 'creating',
            'campaign_id' => $campaignId,
            'user_id' => $userId,
        ]);
    }

    /** @return array<string, mixed>|false */
    public static function smartLinkTarget(string $token): array|false
    {
        $communityTarget = Database::connection()->prepare(
            'SELECT campaigns.id AS campaign_id, :structure_type AS structure_type, whatsapp_accounts.connection_id, '
            . 'campaign_community_instances.id AS community_instance_id, campaign_community_instances.community_jid, '
            . 'campaign_community_instances.invite_url, campaign_community_instances.community_sequence '
            . 'FROM campaigns INNER JOIN whatsapp_accounts ON whatsapp_accounts.id = campaigns.whatsapp_account_id '
            . 'INNER JOIN campaign_community_instances ON campaign_community_instances.campaign_id = campaigns.id '
            . 'WHERE campaigns.smart_link_token = :token AND campaigns.status = :campaign_status '
            . 'AND campaign_community_instances.status = :community_status '
            . 'AND campaign_community_instances.entries_paused = FALSE '
            . 'ORDER BY campaign_community_instances.community_sequence ASC LIMIT 1'
        );
        $communityTarget->execute([
            'structure_type' => 'community',
            'token' => $token,
            'campaign_status' => 'active',
            'community_status' => 'active',
        ]);
        $target = $communityTarget->fetch();
        if (is_array($target)) {
            return $target;
        }

        $statement = Database::connection()->prepare(
            'SELECT campaigns.id AS campaign_id, campaigns.structure_type, campaigns.community_jid, campaigns.group_capacity, '
            . 'campaigns.group_name, campaigns.group_description, campaigns.group_access_mode, campaigns.group_admin_only, campaigns.group_image_path, '
            . 'whatsapp_accounts.connection_id, campaign_group_instances.id AS group_instance_id, '
            . 'campaign_group_instances.group_jid, campaign_group_instances.invite_url, campaign_group_instances.member_count '
            . 'FROM campaigns INNER JOIN whatsapp_accounts ON whatsapp_accounts.id = campaigns.whatsapp_account_id '
            . "INNER JOIN campaign_group_instances ON campaign_group_instances.campaign_id = campaigns.id AND campaign_group_instances.status = 'active' "
            . "WHERE campaigns.smart_link_token = :token AND campaigns.status = :status AND campaigns.structure_type = 'group' "
            . 'ORDER BY campaign_group_instances.group_sequence ASC LIMIT 1'
        );
        $statement->execute(['token' => $token, 'status' => 'active']);
        return $statement->fetch();
    }

    public static function updateMemberCount(int $groupInstanceId, int $memberCount): void
    {
        $statement = Database::connection()->prepare(
            'UPDATE campaign_group_instances SET member_count = :member_count, last_members_checked_at = CURRENT_TIMESTAMP WHERE id = :group_instance_id'
        );
        $statement->execute(['group_instance_id' => $groupInstanceId, 'member_count' => max(0, $memberCount)]);
    }

    /** Only campaign-link admission changes; WhatsApp membership and delivery stay intact. */
    public static function setCommunityEntriesPaused(int $instanceId, int $campaignId, int $userId, bool $paused): void
    {
        $statement = Database::connection()->prepare(
            'UPDATE campaign_community_instances SET entries_paused = :paused, updated_at = CURRENT_TIMESTAMP '
            . "WHERE id = :instance_id AND campaign_id = :campaign_id AND status IN ('active','full') "
            . 'AND EXISTS (SELECT 1 FROM campaigns WHERE campaigns.id = campaign_community_instances.campaign_id '
            . 'AND '.CampaignOperationalState::sqlPredicate().' AND EXISTS (SELECT 1 FROM effective_client_access AS eca '
            . 'WHERE eca.client_id = campaigns.client_id AND eca.user_id = :user_id))'
        );
        $statement->bindValue(':paused', $paused, PDO::PARAM_BOOL);
        $statement->bindValue(':instance_id', $instanceId, PDO::PARAM_INT);
        $statement->bindValue(':campaign_id', $campaignId, PDO::PARAM_INT);
        $statement->bindValue(':user_id', $userId, PDO::PARAM_INT);
        $statement->execute();
        if ($statement->rowCount() !== 1) {
            throw new DomainException(__('campaigns.entry_pause.unavailable'));
        }
    }

    /** @return list<string> */
    public static function assignedGroupJidsForUser(int $userId): array
    {
        $statement = Database::connection()->prepare(
            'SELECT campaign_group_instances.group_jid FROM campaign_group_instances '
            . 'INNER JOIN campaigns ON campaigns.id = campaign_group_instances.campaign_id '
            . 'INNER JOIN clients ON clients.id = campaigns.client_id '
            . 'WHERE EXISTS (SELECT 1 FROM effective_client_access AS eca WHERE eca.client_id = clients.id AND eca.user_id = :user_id) AND campaign_group_instances.group_jid IS NOT NULL '
            . "AND campaign_group_instances.status IN ('creating', 'active', 'full')"
        );
        $statement->execute(['user_id' => $userId]);
        return array_values(array_filter(array_map(
            static fn (mixed $value): string => is_string($value) ? $value : '',
            $statement->fetchAll(PDO::FETCH_COLUMN)
        ), static fn (string $groupId): bool => $groupId !== ''));
    }

    /** @return list<string> */
    public static function assignedCommunityJidsForUser(int $userId): array
    {
        $statement = Database::connection()->prepare(
            'SELECT campaigns.community_jid AS community_jid FROM campaigns '
            . 'INNER JOIN clients ON clients.id = campaigns.client_id '
            . 'WHERE EXISTS (SELECT 1 FROM effective_client_access AS eca WHERE eca.client_id = clients.id AND eca.user_id = ?) AND campaigns.community_jid IS NOT NULL AND campaigns.community_jid <> \'\' '
            . 'UNION '
            . 'SELECT campaign_community_instances.community_jid AS community_jid FROM campaign_community_instances '
            . 'INNER JOIN campaigns ON campaigns.id = campaign_community_instances.campaign_id '
            . 'INNER JOIN clients ON clients.id = campaigns.client_id '
            . 'WHERE EXISTS (SELECT 1 FROM effective_client_access AS eca WHERE eca.client_id = clients.id AND eca.user_id = ?) AND campaign_community_instances.community_jid IS NOT NULL AND campaign_community_instances.community_jid <> \'\' '
            . "AND campaign_community_instances.status IN ('creating', 'active', 'full')"
        );
        $statement->execute([$userId, $userId]);
        return array_values(array_filter(array_map(
            static fn (mixed $value): string => is_string($value) ? $value : '',
            $statement->fetchAll(PDO::FETCH_COLUMN)
        ), static fn (string $communityId): bool => $communityId !== ''));
    }

    public static function nextGroupSequenceForUser(int $campaignId, int $userId): int
    {
        $statement = Database::connection()->prepare(
            'SELECT COALESCE(MAX(campaign_group_instances.group_sequence), 0) + 1 FROM campaign_group_instances '
            . 'INNER JOIN campaigns ON campaigns.id = campaign_group_instances.campaign_id '
            . 'INNER JOIN clients ON clients.id = campaigns.client_id '
            . 'WHERE campaign_group_instances.campaign_id = :campaign_id AND EXISTS (SELECT 1 FROM effective_client_access AS eca WHERE eca.client_id = clients.id AND eca.user_id = :user_id)'
        );
        $statement->execute(['campaign_id' => $campaignId, 'user_id' => $userId]);
        return max(1, (int) $statement->fetchColumn());
    }

    /**
     * Reserves an existing WhatsApp group while its campaign model is applied remotely.
     *
     * @return array{instance_id: int, connection_id: string, group_name: string, group_description: string, group_image_path: ?string, group_capacity: int, sequence: int, creation_key: string}
     */
    public static function reserveExistingGroup(int $campaignId, int $userId, string $groupId, ?string $operationKey = null): array
    {
        if ($operationKey !== null && preg_match('/^[a-f0-9]{32}$/D', $operationKey) !== 1) {
            throw new InvalidArgumentException('Identidade de importação inválida.');
        }
        $pdo = Database::connection();
        $pdo->beginTransaction();
        try {
            $query = 'SELECT campaigns.*, whatsapp_accounts.connection_id FROM campaigns '
                . 'INNER JOIN clients ON clients.id = campaigns.client_id '
                . 'INNER JOIN whatsapp_accounts ON whatsapp_accounts.id = campaigns.whatsapp_account_id '
                . 'WHERE campaigns.id = :campaign_id AND EXISTS (SELECT 1 FROM effective_client_access AS eca WHERE eca.client_id = clients.id AND eca.user_id = :user_id) LIMIT 1';
            if (Database::supportsForUpdate()) {
                $query .= ' FOR UPDATE';
            }
            $statement = $pdo->prepare($query);
            $statement->execute(['campaign_id' => $campaignId, 'user_id' => $userId]);
            $campaign = $statement->fetch();
            if (!is_array($campaign) || (string) $campaign['status'] !== 'active' || (string) $campaign['structure_type'] !== 'group'
                || (is_string($campaign['community_jid'] ?? null) && $campaign['community_jid'] !== '')) {
                throw new LogicException('Grupos existentes só podem ser adicionados a campanhas de grupos ativas.');
            }
            CampaignWhatsAppAccountRepository::assertNoPendingNumberAddition($pdo, $campaignId);

            $baseName = self::baseGroupName((string) ($campaign['group_name'] ?? ''));
            if (self::stringLength($baseName) < 2 || self::stringLength($baseName) > 120) {
                throw new LogicException('Configure primeiro o modelo do grupo desta campanha.');
            }
            $alreadyAssigned = $pdo->prepare('SELECT id FROM campaign_group_instances WHERE group_jid = :group_jid LIMIT 1');
            $alreadyAssigned->execute(['group_jid' => $groupId]);
            if ($alreadyAssigned->fetch()) {
                throw new LogicException('Este grupo já está vinculado a uma campanha.');
            }

            $nextSequence = $pdo->prepare('SELECT COALESCE(MAX(group_sequence), 0) + 1 FROM campaign_group_instances WHERE campaign_id = :campaign_id');
            $nextSequence->execute(['campaign_id' => $campaignId]);
            $sequence = max(1, (int) $nextSequence->fetchColumn());
            $creationKey = $operationKey ?? bin2hex(random_bytes(16));
            $insert = $pdo->prepare(
                'INSERT INTO campaign_group_instances (campaign_id, group_jid, group_sequence, creation_key, status) '
                . 'VALUES (:campaign_id, :group_jid, :group_sequence, :creation_key, :status)'
            );
            $insert->execute([
                'campaign_id' => $campaignId,
                'group_jid' => $groupId,
                'group_sequence' => $sequence,
                'creation_key' => $creationKey,
                'status' => 'creating',
            ]);
            $instanceId = (int) Database::lastInsertId($pdo);
            CampaignGroupProvisionWorkflow::enqueue(
                $pdo,
                $campaignId,
                $userId,
                $creationKey,
                'import',
                rtrim((string)$campaign['connection_id']),
                $instanceId,
                [
                    'groupId' => $groupId,'groupName' => $baseName.' #'.$sequence,
                    'description' => (string)($campaign['group_description'] ?? ''),'accessMode' => 'private','adminOnly' => true,
                    'picturePath' => $campaign['group_image_path'] ?? null,'capacity' => max(1, (int)$campaign['group_capacity'])]
            );
            $pdo->commit();

            return [
                'instance_id' => $instanceId,
                'creation_key' => $creationKey,
                'connection_id' => rtrim((string) $campaign['connection_id']),
                'group_name' => $baseName . ' #' . $sequence,
                'group_description' => (string) ($campaign['group_description'] ?? ''),
                'group_image_path' => is_string($campaign['group_image_path'] ?? null) && $campaign['group_image_path'] !== '' ? $campaign['group_image_path'] : null,
                'group_capacity' => max(1, (int) ($campaign['group_capacity'] ?? 1)),
                'sequence' => $sequence,
            ];
        } catch (Throwable $exception) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $exception;
        }
    }

    public static function activateExistingGroup(int $instanceId, int $campaignId, int $userId, ?string $inviteUrl, int $memberCount, int $capacity): void
    {
        $status = $memberCount >= max(1, $capacity) ? 'full' : 'active';
        $sql =
            'UPDATE campaign_group_instances INNER JOIN campaigns ON campaigns.id = campaign_group_instances.campaign_id '
            . 'INNER JOIN clients ON clients.id = campaigns.client_id '
            . 'SET campaign_group_instances.invite_url = :invite_url, campaign_group_instances.member_count = :member_count, '
            . 'campaign_group_instances.status = :active_status, campaign_group_instances.last_members_checked_at = CURRENT_TIMESTAMP '
            . 'WHERE campaign_group_instances.id = :instance_id AND campaign_group_instances.campaign_id = :campaign_id '
            . 'AND campaign_group_instances.status = :creating_status AND EXISTS (SELECT 1 FROM effective_client_access AS eca WHERE eca.client_id = clients.id AND eca.user_id = :user_id)'
        ;
        if (!Database::isMySql()) {
            $sql =
                'UPDATE campaign_group_instances SET invite_url = :invite_url, member_count = :member_count, status = :active_status, '
                . 'last_members_checked_at = CURRENT_TIMESTAMP WHERE id = :instance_id AND campaign_id = :campaign_id '
                . 'AND status = :creating_status AND campaign_id IN (SELECT campaigns.id FROM campaigns INNER JOIN clients ON clients.id = campaigns.client_id WHERE EXISTS (SELECT 1 FROM effective_client_access AS eca WHERE eca.client_id = clients.id AND eca.user_id = :user_id))'
            ;
        }
        $statement = Database::connection()->prepare($sql);
        $statement->execute([
            'invite_url' => $inviteUrl,
            'member_count' => max(0, $memberCount),
            'active_status' => $status,
            'creating_status' => 'creating',
            'instance_id' => $instanceId,
            'campaign_id' => $campaignId,
            'user_id' => $userId,
        ]);
        if ($statement->rowCount() !== 1) {
            throw new LogicException('Não foi possível vincular este grupo à campanha.');
        }
    }

    public static function discardExistingGroupReservation(int $instanceId, int $campaignId, int $userId): void
    {
        CampaignGroupProvisionWorkflow::assertNoPending(Database::connection(), $campaignId);
        $statement = Database::connection()->prepare(
            'DELETE campaign_group_instances FROM campaign_group_instances '
            . 'INNER JOIN campaigns ON campaigns.id = campaign_group_instances.campaign_id '
            . 'INNER JOIN clients ON clients.id = campaigns.client_id '
            . 'WHERE campaign_group_instances.id = :instance_id AND campaign_group_instances.campaign_id = :campaign_id '
            . 'AND campaign_group_instances.status = :status AND EXISTS (SELECT 1 FROM effective_client_access AS eca WHERE eca.client_id = clients.id AND eca.user_id = :user_id)'
        );
        if (!Database::isMySql()) {
            $statement = Database::connection()->prepare(
                'DELETE FROM campaign_group_instances WHERE id = :instance_id AND campaign_id = :campaign_id AND status = :status '
                . 'AND campaign_id IN (SELECT campaigns.id FROM campaigns INNER JOIN clients ON clients.id = campaigns.client_id WHERE EXISTS (SELECT 1 FROM effective_client_access AS eca WHERE eca.client_id = clients.id AND eca.user_id = :user_id))'
            );
        }
        $statement->execute(['instance_id' => $instanceId, 'campaign_id' => $campaignId, 'status' => 'creating', 'user_id' => $userId]);
    }

    /**
     * Reserves an existing WhatsApp Community while the campaign model is applied remotely.
     *
     * @return array{instance_id: int, connection_id: string, creation_key: string, community_id: string, community_name: string, community_description: string, community_image_path: ?string, sequence: int}
     */
    public static function reserveExistingCommunity(int $campaignId, int $userId, string $communityId): array
    {
        $pdo = Database::connection();
        $pdo->beginTransaction();
        try {
            $query = 'SELECT campaigns.*, whatsapp_accounts.connection_id FROM campaigns '
                . 'INNER JOIN clients ON clients.id = campaigns.client_id '
                . 'INNER JOIN whatsapp_accounts ON whatsapp_accounts.id = campaigns.whatsapp_account_id '
                . 'WHERE campaigns.id = :campaign_id AND EXISTS (SELECT 1 FROM effective_client_access AS eca WHERE eca.client_id = clients.id AND eca.user_id = :user_id) '
                . 'AND whatsapp_accounts.connection_status = :connection_status LIMIT 1';
            if (Database::supportsForUpdate()) {
                $query .= ' FOR UPDATE';
            }
            $statement = $pdo->prepare($query);
            $statement->execute([
                'campaign_id' => $campaignId,
                'user_id' => $userId,
                'connection_status' => 'connected',
            ]);
            $campaign = $statement->fetch();
            if (!is_array($campaign)
                || (string) $campaign['status'] !== 'active'
                || (string) $campaign['structure_type'] !== 'community'
                || !is_string($campaign['community_jid'] ?? null)
                || $campaign['community_jid'] === '') {
                throw new LogicException('Comunidades existentes só podem ser adicionadas a campanhas de Comunidade ativas.');
            }
            CampaignWhatsAppAccountRepository::assertNoPendingNumberAddition($pdo, $campaignId);

            $initialPending = $pdo->prepare("SELECT id FROM campaign_community_creation_operations WHERE campaign_id = :campaign_id "
                . "AND operation_kind = 'initial' AND progress NOT IN ('completed','retired_uncertain') LIMIT 1");
            $initialPending->execute(['campaign_id' => $campaignId]);
            if ($initialPending->fetchColumn() !== false) {
                throw new LogicException('Conclua a reconciliação da Comunidade principal antes de importar outra.');
            }

            $baseName = self::baseGroupName((string) ($campaign['community_name'] ?? ''));
            if (self::stringLength($baseName) < 2 || self::stringLength($baseName) > 120) {
                throw new LogicException('Configure primeiro o modelo da Comunidade desta campanha.');
            }
            $alreadyAssigned = $pdo->prepare('SELECT id,campaign_id,status,creation_key,reservation_connection_id,import_progress,community_sequence,community_name,community_description,community_image_path '
                . 'FROM campaign_community_instances WHERE community_jid = :community_jid LIMIT 1');
            $alreadyAssigned->execute(['community_jid' => $communityId]);
            $existing = $alreadyAssigned->fetch();
            if (is_array($existing) && (int) $existing['campaign_id'] === $campaignId
                && ((string) $existing['status'] === 'creating'
                    || ((string) $existing['status'] === 'active'
                        && is_string($existing['import_progress'] ?? null)
                        && !in_array($existing['import_progress'], ['completed', ''], true)))
                && (string) ($existing['reservation_connection_id'] ?? '') !== ''
                && hash_equals(
                    rtrim((string) ($existing['reservation_connection_id'] ?? '')),
                    rtrim((string) $campaign['connection_id'])
                )
                && is_string($existing['creation_key'] ?? null)
                && preg_match('/^[a-f0-9]{32}$/D', $existing['creation_key']) === 1) {
                $pdo->commit();
                return ['instance_id' => (int) $existing['id'], 'connection_id' => rtrim((string) $existing['reservation_connection_id']),
                    'creation_key' => (string) $existing['creation_key'], 'community_id' => $communityId,
                    'community_name' => (string) $existing['community_name'],
                    'community_description' => (string) $existing['community_description'],
                    'community_image_path' => is_string($existing['community_image_path'] ?? null)
                        ? $existing['community_image_path'] : null,
                    'sequence' => (int) $existing['community_sequence']];
            }
            if (is_array($existing)) {
                throw new LogicException('Esta Comunidade já está vinculada a uma campanha.');
            }

            $nextSequence = $pdo->prepare('SELECT COALESCE(MAX(community_sequence), 0) + 1 FROM campaign_community_instances WHERE campaign_id = :campaign_id');
            $nextSequence->execute(['campaign_id' => $campaignId]);
            $sequence = max(2, (int) $nextSequence->fetchColumn());
            $fullName = $baseName . ' #' . $sequence;
            $creationKey = bin2hex(random_bytes(16));
            $insert = $pdo->prepare(
                'INSERT INTO campaign_community_instances (campaign_id, community_jid, community_sequence, community_name, community_description, community_image_path, creation_key, reservation_connection_id, import_progress, import_progress_updated_at, status) '
                . 'VALUES (:campaign_id, :community_jid, :community_sequence, :community_name, :community_description, :community_image_path, :creation_key, :reservation_connection_id, :import_progress, CURRENT_TIMESTAMP, :status)'
            );
            $insert->execute([
                'campaign_id' => $campaignId,
                'community_jid' => $communityId,
                'community_sequence' => $sequence,
                'community_name' => $fullName,
                'community_description' => (string) ($campaign['community_description'] ?? ''),
                'community_image_path' => is_string($campaign['community_image_path'] ?? null) && $campaign['community_image_path'] !== ''
                    ? $campaign['community_image_path']
                    : null,
                'creation_key' => $creationKey,
                'reservation_connection_id' => rtrim((string) $campaign['connection_id']),
                'import_progress' => 'reserved',
                'status' => 'creating',
            ]);
            $instanceId = (int) Database::lastInsertId($pdo);
            $pdo->commit();

            return [
                'instance_id' => $instanceId,
                'connection_id' => rtrim((string) $campaign['connection_id']),
                'creation_key' => $creationKey,
                'community_id' => $communityId,
                'community_name' => $fullName,
                'community_description' => (string) ($campaign['community_description'] ?? ''),
                'community_image_path' => is_string($campaign['community_image_path'] ?? null) && $campaign['community_image_path'] !== ''
                    ? $campaign['community_image_path']
                    : null,
                'sequence' => $sequence,
            ];
        } catch (Throwable $exception) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $exception;
        }
    }

    public static function discardExistingCommunityReservation(int $instanceId, int $campaignId, int $userId): void
    {
        $statement = Database::connection()->prepare(
            'DELETE campaign_community_instances FROM campaign_community_instances '
            . 'INNER JOIN campaigns ON campaigns.id = campaign_community_instances.campaign_id '
            . 'INNER JOIN clients ON clients.id = campaigns.client_id '
            . 'WHERE campaign_community_instances.id = :instance_id AND campaign_community_instances.campaign_id = :campaign_id '
            . 'AND campaign_community_instances.status = :status AND EXISTS (SELECT 1 FROM effective_client_access AS eca WHERE eca.client_id = clients.id AND eca.user_id = :user_id)'
        );
        if (!Database::isMySql()) {
            $statement = Database::connection()->prepare(
                'DELETE FROM campaign_community_instances WHERE id = :instance_id AND campaign_id = :campaign_id AND status = :status '
                . 'AND campaign_id IN (SELECT campaigns.id FROM campaigns INNER JOIN clients ON clients.id = campaigns.client_id WHERE EXISTS (SELECT 1 FROM effective_client_access AS eca WHERE eca.client_id = clients.id AND eca.user_id = :user_id))'
            );
        }
        $statement->execute(['instance_id' => $instanceId, 'campaign_id' => $campaignId, 'status' => 'creating', 'user_id' => $userId]);
    }

    /**
     * @return array{instance_id: int, connection_id: string, creation_key: string, structure_type: string, community_jid: ?string, group_name: string, group_description: string, group_access_mode: string, group_admin_only: bool, group_image_path: ?string}|null
     */
    public static function reserveNextGroup(int $campaignId, int $activeGroupId, int $observedMemberCount): ?array
    {
        $pdo = Database::connection();
        $pdo->beginTransaction();
        try {
            $campaignQuery = 'SELECT campaigns.*, whatsapp_accounts.connection_id FROM campaigns '
                . 'INNER JOIN whatsapp_accounts ON whatsapp_accounts.id = campaigns.whatsapp_account_id '
                . 'WHERE campaigns.id = :campaign_id AND campaigns.status = :campaign_status LIMIT 1';
            if (Database::supportsForUpdate()) {
                $campaignQuery .= ' FOR UPDATE';
            }
            $campaignStatement = $pdo->prepare($campaignQuery);
            $campaignStatement->execute(['campaign_id' => $campaignId, 'campaign_status' => 'active']);
            $campaign = $campaignStatement->fetch();
            if (!is_array($campaign) || $observedMemberCount < (int) $campaign['group_capacity']) {
                $pdo->commit();
                return null;
            }

            $groupQuery = 'SELECT id FROM campaign_group_instances WHERE id = :group_id AND campaign_id = :campaign_id AND status = :status LIMIT 1';
            CampaignWhatsAppAccountRepository::assertNoPendingNumberAddition($pdo, $campaignId);
            if (Database::supportsForUpdate()) {
                $groupQuery .= ' FOR UPDATE';
            }
            $groupStatement = $pdo->prepare($groupQuery);
            $groupStatement->execute(['group_id' => $activeGroupId, 'campaign_id' => $campaignId, 'status' => 'active']);
            if (!$groupStatement->fetch()) {
                $pdo->commit();
                return null;
            }

            $nextActiveGroup = $pdo->prepare(
                'SELECT id FROM campaign_group_instances WHERE campaign_id = :campaign_id AND status = :status AND id <> :group_id '
                . 'ORDER BY group_sequence ASC LIMIT 1'
            );
            $nextActiveGroup->execute(['campaign_id' => $campaignId, 'status' => 'active', 'group_id' => $activeGroupId]);
            if ($nextActiveGroup->fetch()) {
                $markFull = $pdo->prepare('UPDATE campaign_group_instances SET status = :full_status, member_count = :member_count, last_members_checked_at = CURRENT_TIMESTAMP WHERE id = :group_id');
                $markFull->execute(['full_status' => 'full', 'member_count' => $observedMemberCount, 'group_id' => $activeGroupId]);
                $pdo->commit();
                return null;
            }

            $previousCreating = $pdo->prepare('SELECT id FROM campaign_group_instances WHERE campaign_id = :campaign_id AND status = :status LIMIT 1');
            $previousCreating->execute(['campaign_id' => $campaignId, 'status' => 'creating']);
            if ($previousCreating->fetch()) {
                $pdo->commit();
                return null;
            }

            $nextSequence = $pdo->prepare('SELECT COALESCE(MAX(group_sequence), 0) + 1 FROM campaign_group_instances WHERE campaign_id = :campaign_id');
            $nextSequence->execute(['campaign_id' => $campaignId]);
            $sequence = (int) $nextSequence->fetchColumn();
            $creationKey = bin2hex(random_bytes(16));

            $markFull = $pdo->prepare('UPDATE campaign_group_instances SET status = :full_status, member_count = :member_count, last_members_checked_at = CURRENT_TIMESTAMP WHERE id = :group_id');
            $markFull->execute(['full_status' => 'full', 'member_count' => $observedMemberCount, 'group_id' => $activeGroupId]);
            $insert = $pdo->prepare(
                'INSERT INTO campaign_group_instances (campaign_id, group_jid, group_sequence, creation_key, status) VALUES (:campaign_id, NULL, :sequence, :creation_key, :status)'
            );
            $insert->execute(['campaign_id' => $campaignId, 'sequence' => $sequence, 'creation_key' => $creationKey, 'status' => 'creating']);
            $instanceId = (int) Database::lastInsertId($pdo);
            $owner = $pdo->prepare('SELECT user_id FROM clients WHERE id=?');
            $owner->execute([$campaign['client_id']]);
            $payload = ['groupName' => (string)$campaign['group_name'].' #'.$sequence,
                'description' => (string)($campaign['group_description'] ?? ''),'accessMode' => (string)$campaign['group_access_mode'],
                'adminOnly' => (bool)$campaign['group_admin_only'],'picturePath' => $campaign['group_image_path'] ?? null];
            if (is_string($campaign['community_jid']) && $campaign['community_jid'] !== '') {
                $payload['communityId'] = $campaign['community_jid'];
            }
            CampaignGroupProvisionWorkflow::enqueue(
                $pdo,
                $campaignId,
                (int)$owner->fetchColumn(),
                $creationKey,
                'additional',
                rtrim((string)$campaign['connection_id']),
                $instanceId,
                $payload
            );
            $pdo->commit();

            return [
                'instance_id' => $instanceId,
                'connection_id' => rtrim((string) $campaign['connection_id']),
                'creation_key' => $creationKey,
                'structure_type' => (string) $campaign['structure_type'],
                'community_jid' => is_string($campaign['community_jid']) && $campaign['community_jid'] !== '' ? $campaign['community_jid'] : null,
                'group_name' => (string) $campaign['group_name'] . ' #' . $sequence,
                'group_description' => (string) ($campaign['group_description'] ?? ''),
                'group_access_mode' => (string) $campaign['group_access_mode'],
                'group_admin_only' => (bool) $campaign['group_admin_only'],
                'group_image_path' => is_string($campaign['group_image_path']) ? $campaign['group_image_path'] : null,
            ];
        } catch (Throwable $exception) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $exception;
        }
    }

    /** @param array{group_id: string, invite_url: ?string, member_count: int} $group */
    public static function activateReservedGroup(int $instanceId, array $group): void
    {
        $statement = Database::connection()->prepare(
            'UPDATE campaign_group_instances SET group_jid = :group_jid, invite_url = :invite_url, member_count = :member_count, '
            . 'status = :active_status, last_members_checked_at = CURRENT_TIMESTAMP WHERE id = :instance_id AND status = :creating_status'
        );
        $statement->execute([
            'group_jid' => $group['group_id'],
            'invite_url' => $group['invite_url'],
            'member_count' => max(0, $group['member_count']),
            'active_status' => 'active',
            'creating_status' => 'creating',
            'instance_id' => $instanceId,
        ]);
        if ($statement->rowCount() !== 1) {
            throw new LogicException('Não foi possível ativar o novo grupo.');
        }
    }

    public static function markReservedGroupFailed(int $instanceId): void
    {
        $check = Database::connection()->prepare('SELECT campaign_id FROM campaign_group_instances WHERE id=?');
        $check->execute([$instanceId]);
        $campaignId = $check->fetchColumn();
        if ($campaignId !== false) {
            CampaignGroupProvisionWorkflow::assertNoPending(Database::connection(), (int)$campaignId);
        }
        $statement = Database::connection()->prepare('UPDATE campaign_group_instances SET status = :failed_status WHERE id = :instance_id AND status = :creating_status');
        $statement->execute(['failed_status' => 'failed', 'creating_status' => 'creating', 'instance_id' => $instanceId]);
    }

    public static function campaignImagePathForUser(int $campaignId, int $userId): string|false
    {
        $statement = Database::connection()->prepare(
            'SELECT campaigns.campaign_image_path FROM campaigns INNER JOIN clients ON clients.id = campaigns.client_id '
            . 'WHERE campaigns.id = :campaign_id AND EXISTS (SELECT 1 FROM effective_client_access AS eca WHERE eca.client_id = clients.id AND eca.user_id = :user_id) LIMIT 1'
        );
        $statement->execute(['campaign_id' => $campaignId, 'user_id' => $userId]);
        $path = $statement->fetchColumn();
        return is_string($path) && $path !== '' ? $path : false;
    }

    public static function communityImagePathForUser(int $campaignId, int $userId): string|false
    {
        $statement = Database::connection()->prepare(
            'SELECT campaigns.community_image_path FROM campaigns INNER JOIN clients ON clients.id = campaigns.client_id '
            . 'WHERE campaigns.id = :campaign_id AND EXISTS (SELECT 1 FROM effective_client_access AS eca WHERE eca.client_id = clients.id AND eca.user_id = :user_id) LIMIT 1'
        );
        $statement->execute(['campaign_id' => $campaignId, 'user_id' => $userId]);
        $path = $statement->fetchColumn();
        return is_string($path) && $path !== '' ? $path : false;
    }

    public static function deleteOwned(int $campaignId, int $userId): bool
    {
        return self::withWelcomeBarrier($campaignId, static fn (): bool => self::persistDeleteOwned($campaignId, $userId));
    }

    private static function persistDeleteOwned(int $campaignId, int $userId): bool
    {
        if (Database::isMySql()) {
            $statement = Database::connection()->prepare(
                'DELETE campaigns FROM campaigns INNER JOIN clients ON clients.id = campaigns.client_id '
                . 'WHERE campaigns.id = :campaign_id AND EXISTS (SELECT 1 FROM effective_client_access AS eca WHERE eca.client_id = clients.id AND eca.user_id = :user_id)'
            );
        } else {
            $statement = Database::connection()->prepare(
                'DELETE FROM campaigns WHERE id = :campaign_id AND client_id IN '
                . '(SELECT client_id FROM effective_client_access WHERE user_id = :user_id)'
            );
        }
        $statement->execute(['campaign_id' => $campaignId, 'user_id' => $userId]);
        return $statement->rowCount() === 1;
    }

    private static function withWelcomeBarrier(int $campaignId, Closure $operation, ?string $modelOperationId = null, ?string $configurationOperationId = null): mixed
    {
        $pdo = Database::connection();
        $owns = !$pdo->inTransaction();
        if ($owns) {
            $pdo->beginTransaction();
        }
        try {
            $modelLock = $pdo->prepare('SELECT * FROM campaigns WHERE id=?'.(Database::supportsForUpdate() ? ' FOR UPDATE' : ''));
            $modelLock->execute([$campaignId]);
            $operationalCampaign = $modelLock->fetch(PDO::FETCH_ASSOC);
            if (is_array($operationalCampaign) && ($operationalCampaign['deleted_at'] ?? null) !== null) {
                throw new DomainException('A campanha foi excluída do uso operacional.');
            }
            CampaignCommunityConfigurationWorkflow::assertCampaignAvailable($pdo, $campaignId, $configurationOperationId);
            CampaignModelWorkflow::assertAvailable($pdo, $campaignId, $modelOperationId, $configurationOperationId);
            CampaignWhatsAppAccountRepository::assertCampaignWelcomeAvailable($pdo, $campaignId, $modelOperationId, $configurationOperationId);
            CampaignGroupProvisionWorkflow::assertNoPending($pdo, $campaignId);
            $result = $operation();
            if ($owns) {
                $pdo->commit();
            }
            return $result;
        } catch (Throwable $error) {
            if ($owns && $pdo->inTransaction()) {
                $pdo->rollBack();
            } throw $error;
        }
    }

    private static function assertCampaignCreationLimit(PDO $pdo, int $clientId, int $userId): void
    {
        $sql = 'SELECT organizations.id AS organization_id, users.id AS owner_user_id, users.plan_code FROM clients '
            . 'INNER JOIN users ON users.id = clients.user_id INNER JOIN organizations ON organizations.owner_user_id = users.id '
            . 'WHERE clients.id = :client_id AND EXISTS (SELECT 1 FROM effective_client_access WHERE effective_client_access.client_id = clients.id AND effective_client_access.user_id = :user_id) LIMIT 1';
        if (Database::supportsForUpdate()) {
            $sql .= ' FOR UPDATE';
        }
        $owner = $pdo->prepare($sql);
        $owner->execute(['client_id' => $clientId, 'user_id' => $userId]);
        $context = $owner->fetch();
        if (!is_array($context)) {
            throw new LogicException('Cliente não encontrado para esta empresa.');
        }
        $limit = PlanRepository::effectiveLimitValue((string) $context['plan_code'], 'campaigns', (int) $context['organization_id']);
        if ($limit === null) {
            return;
        }
        $count = $pdo->prepare('SELECT COUNT(*) FROM campaigns INNER JOIN clients ON clients.id = campaigns.client_id WHERE clients.user_id = :owner_id');
        $count->execute(['owner_id' => (int) $context['owner_user_id']]);
        if ((int) $count->fetchColumn() >= $limit) {
            throw new LogicException(sprintf('O plano %s permite até %d campanhas, incluindo limites extras.', Plan::label((string) $context['plan_code']), $limit));
        }
    }

    /** @return array<string, mixed>|false */
    private static function ownedCampaignForUpdate(PDO $pdo, int $campaignId, int $userId): array|false
    {
        $query = 'SELECT campaigns.* FROM campaigns INNER JOIN clients ON clients.id = campaigns.client_id '
            . 'WHERE campaigns.id = :campaign_id AND EXISTS (SELECT 1 FROM effective_client_access AS eca WHERE eca.client_id = clients.id AND eca.user_id = :user_id) LIMIT 1';
        if (Database::supportsForUpdate()) {
            $query .= ' FOR UPDATE';
        }
        $statement = $pdo->prepare($query);
        $statement->execute(['campaign_id' => $campaignId, 'user_id' => $userId]);
        $campaign = $statement->fetch();
        return is_array($campaign) && ($campaign['deleted_at'] ?? null) !== null ? false : $campaign;
    }

    private static function baseGroupName(string $value): string
    {
        $withoutSequence = preg_replace('/\s+#\d+\s*$/u', '', trim($value));
        return trim(is_string($withoutSequence) ? $withoutSequence : $value);
    }

    private static function stringLength(string $value): int
    {
        return function_exists('mb_strlen') ? mb_strlen($value) : strlen($value);
    }
}
