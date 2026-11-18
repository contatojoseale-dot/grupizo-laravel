<?php

declare(strict_types=1);

final class CampaignWhatsAppAccountRepository
{
    /** @return list<array<string, mixed>> */
    public static function allForCampaign(int $campaignId, int $userId): array
    {
        $statement = Database::connection()->prepare(
            'SELECT campaign_whatsapp_accounts.id AS association_id, campaign_whatsapp_accounts.campaign_id, '
            . 'campaign_whatsapp_accounts.whatsapp_account_id, campaign_whatsapp_accounts.execution_weight, '
            . 'campaign_whatsapp_accounts.is_primary, campaign_whatsapp_accounts.provisioning_status, '
            . 'campaign_whatsapp_accounts.last_error, campaign_whatsapp_accounts.last_provisioned_at, '
            . 'whatsapp_accounts.id, whatsapp_accounts.connection_id, whatsapp_accounts.display_name, '
            . 'whatsapp_accounts.phone_number, whatsapp_accounts.connection_status '
            . 'FROM campaign_whatsapp_accounts '
            . 'INNER JOIN campaigns ON campaigns.id = campaign_whatsapp_accounts.campaign_id '
            . 'INNER JOIN clients ON clients.id = campaigns.client_id '
            . 'INNER JOIN whatsapp_accounts ON whatsapp_accounts.id = campaign_whatsapp_accounts.whatsapp_account_id '
            . 'WHERE campaign_whatsapp_accounts.campaign_id = :campaign_id '
            . 'AND EXISTS (SELECT 1 FROM effective_client_access AS eca WHERE eca.client_id = clients.id AND eca.user_id = :user_id) '
            . 'ORDER BY campaign_whatsapp_accounts.is_primary DESC, campaign_whatsapp_accounts.id ASC'
        );
        $statement->execute(['campaign_id' => $campaignId, 'user_id' => $userId]);
        return array_map(static function (array $account): array {
            $account['connection_id'] = rtrim((string) $account['connection_id']);
            return $account;
        }, $statement->fetchAll());
    }

    /** @return list<array<string, mixed>> */
    public static function availableForCampaign(int $campaignId, int $userId): array
    {
        $statement = Database::connection()->prepare(
            'SELECT whatsapp_accounts.id, whatsapp_accounts.connection_id, whatsapp_accounts.display_name, '
            . 'whatsapp_accounts.phone_number, whatsapp_accounts.connection_status '
            . 'FROM campaigns '
            . 'INNER JOIN clients ON clients.id = campaigns.client_id '
            . 'INNER JOIN whatsapp_accounts ON whatsapp_accounts.client_id = campaigns.client_id '
            . 'LEFT JOIN campaign_whatsapp_accounts ON campaign_whatsapp_accounts.campaign_id = campaigns.id '
            . 'AND campaign_whatsapp_accounts.whatsapp_account_id = whatsapp_accounts.id '
            . 'WHERE campaigns.id = :campaign_id AND campaign_whatsapp_accounts.id IS NULL '
            . 'AND EXISTS (SELECT 1 FROM effective_client_access AS eca WHERE eca.client_id = clients.id AND eca.user_id = :user_id) '
            . 'ORDER BY CASE WHEN whatsapp_accounts.connection_status = :connected THEN 0 ELSE 1 END, whatsapp_accounts.display_name ASC, whatsapp_accounts.id ASC'
        );
        $statement->execute(['campaign_id' => $campaignId, 'user_id' => $userId, 'connected' => 'connected']);
        return $statement->fetchAll();
    }

    /** Read-only preview of the exact WhatsApp effects required before a new sender may route messages. */
    public static function previewAddition(int $campaignId, int $whatsappAccountId, int $userId): array
    {
        $campaign = CampaignRepository::forUser($campaignId, $userId);
        if (!is_array($campaign)) {
            throw new LogicException('Esta campanha não está disponível.');
        }
        $accounts = self::allForCampaign($campaignId, $userId);
        $actor = null;
        foreach ($accounts as $candidate) {
            if ((int) $candidate['whatsapp_account_id'] === $whatsappAccountId) {
                throw new LogicException((string) $candidate['provisioning_status'] === 'active'
                    ? 'Este número já participa da campanha.'
                    : 'Há provisionamento anterior deste número. Reconcilie-o antes de iniciar outro.');
            }
            if ($actor === null && (int) $candidate['whatsapp_account_id'] !== $whatsappAccountId
                && (string) $candidate['provisioning_status'] === 'active'
                && (string) $candidate['connection_status'] === 'connected') {
                $actor = $candidate;
            }
        }
        if ($actor === null) {
            throw new LogicException('Conecte um número que já administra esta campanha antes de adicionar outro.');
        }
        $target = null;
        foreach (WhatsAppAccountRepository::allForClientOwned((int)$campaign['client_id'], $userId) as $candidate) {
            if ((int)$candidate['id'] === $whatsappAccountId) {
                $target = $candidate;
                break;
            }
        }
        if (!is_array($target) || (string)$target['connection_status'] !== 'connected'
            || preg_match('/^[0-9]{8,20}$/', (string)($target['phone_number'] ?? '')) !== 1) {
            throw new LogicException('O número que será adicionado precisa estar conectado e com o telefone confirmado.');
        }
        return ['actor' => ['id' => (int)$actor['whatsapp_account_id'], 'connection_id' => (string)$actor['connection_id']],
            'account' => ['id' => $whatsappAccountId, 'connection_id' => (string)$target['connection_id'],
                'phone_number' => (string)$target['phone_number']],
            'targets' => self::provisioningTargets(Database::connection(), $campaignId)];
    }

    public static function ensurePrimaryAccount(PDO $pdo, int $campaignId, int $whatsappAccountId): void
    {
        $sql = match (Database::driver()) {
            'mysql' => 'INSERT IGNORE INTO campaign_whatsapp_accounts (campaign_id, whatsapp_account_id, execution_weight, is_primary, provisioning_status, last_provisioned_at) '
                . 'VALUES (:campaign_id, :account_id, 100, 1, :status, CURRENT_TIMESTAMP)',
            'pgsql' => 'INSERT INTO campaign_whatsapp_accounts (campaign_id, whatsapp_account_id, execution_weight, is_primary, provisioning_status, last_provisioned_at) '
                . 'VALUES (:campaign_id, :account_id, 100, TRUE, :status, CURRENT_TIMESTAMP) ON CONFLICT (campaign_id, whatsapp_account_id) DO NOTHING',
            default => 'INSERT OR IGNORE INTO campaign_whatsapp_accounts (campaign_id, whatsapp_account_id, execution_weight, is_primary, provisioning_status, last_provisioned_at) '
                . 'VALUES (:campaign_id, :account_id, 100, 1, :status, CURRENT_TIMESTAMP)',
        };
        $statement = $pdo->prepare($sql);
        $statement->execute(['campaign_id' => $campaignId, 'account_id' => $whatsappAccountId, 'status' => 'active']);
    }

    /**
     * Persists a pending association and returns the connected administrator and targets used for provisioning.
     *
     * @return array{account: array<string,mixed>, actor: array<string,mixed>, targets: list<array{type:string,id:string}>}
     */
    public static function beginAddition(
        int $campaignId,
        int $whatsappAccountId,
        int $userId,
        ?string $mcpApprovalId = null
    ): array {
        $pdo = Database::connection();
        $ownsTransaction = !$pdo->inTransaction();
        if ($ownsTransaction) {
            $pdo->beginTransaction();
        }
        try {
            $campaignSql = 'SELECT campaigns.id, campaigns.client_id, campaigns.whatsapp_account_id FROM campaigns '
                . 'INNER JOIN clients ON clients.id = campaigns.client_id '
                . 'WHERE campaigns.id = :campaign_id '
                . 'AND EXISTS (SELECT 1 FROM effective_client_access AS eca WHERE eca.client_id = clients.id AND eca.user_id = :user_id) LIMIT 1';
            if (Database::supportsForUpdate()) {
                $campaignSql .= ' FOR UPDATE';
            }
            $campaignStatement = $pdo->prepare($campaignSql);
            $campaignStatement->execute(['campaign_id' => $campaignId, 'user_id' => $userId]);
            $campaign = $campaignStatement->fetch();
            if (!is_array($campaign)) {
                throw new LogicException('Esta campanha não está disponível.');
            }
            if (self::guardTableExists($pdo, 'mcp_campaign_number_additions')) {
                $guard = $pdo->prepare('SELECT approval_id FROM mcp_campaign_number_additions '
                    . 'WHERE active_campaign_id=:campaign_id AND active_account_id=:account_id LIMIT 1'
                    . (Database::supportsForUpdate() ? ' FOR UPDATE' : ''));
                $guard->execute(['campaign_id' => $campaignId, 'account_id' => $whatsappAccountId]);
                $activeApproval = $guard->fetchColumn();
                if ($activeApproval !== false && $activeApproval !== $mcpApprovalId) {
                    throw new DomainException('Há provisionamento MCP pendente para este número. Reconcilie-o antes de tentar novamente.');
                }
            }
            self::ensurePrimaryAccount($pdo, $campaignId, (int) $campaign['whatsapp_account_id']);

            $account = $pdo->prepare(
                'SELECT id, connection_id, display_name, phone_number, connection_status FROM whatsapp_accounts '
                . 'WHERE id = :account_id AND client_id = :client_id LIMIT 1'
            );
            $account->execute(['account_id' => $whatsappAccountId, 'client_id' => (int) $campaign['client_id']]);
            $targetAccount = $account->fetch();
            if (!is_array($targetAccount) || (string) ($targetAccount['connection_status'] ?? '') !== 'connected'
                || preg_match('/^[0-9]{8,20}$/', (string) ($targetAccount['phone_number'] ?? '')) !== 1) {
                throw new LogicException('O número que será adicionado precisa estar conectado e com o telefone confirmado.');
            }

            $actor = $pdo->prepare(
                'SELECT whatsapp_accounts.id, whatsapp_accounts.connection_id, whatsapp_accounts.display_name, whatsapp_accounts.phone_number '
                . 'FROM campaign_whatsapp_accounts '
                . 'INNER JOIN whatsapp_accounts ON whatsapp_accounts.id = campaign_whatsapp_accounts.whatsapp_account_id '
                . 'WHERE campaign_whatsapp_accounts.campaign_id = :campaign_id '
                . "AND campaign_whatsapp_accounts.provisioning_status = 'active' AND whatsapp_accounts.connection_status = 'connected' "
                . 'AND whatsapp_accounts.id <> :account_id '
                . 'ORDER BY campaign_whatsapp_accounts.is_primary DESC, campaign_whatsapp_accounts.id ASC LIMIT 1'
            );
            $actor->execute(['campaign_id' => $campaignId, 'account_id' => $whatsappAccountId]);
            $actorAccount = $actor->fetch();
            if (!is_array($actorAccount)) {
                throw new LogicException('Conecte um número que já administra esta campanha antes de adicionar outro.');
            }

            $existing = $pdo->prepare(
                'SELECT id, provisioning_status FROM campaign_whatsapp_accounts WHERE campaign_id = :campaign_id AND whatsapp_account_id = :account_id LIMIT 1'
            );
            $existing->execute(['campaign_id' => $campaignId, 'account_id' => $whatsappAccountId]);
            $existingAssociation = $existing->fetch();
            if (is_array($existingAssociation) && (string) $existingAssociation['provisioning_status'] === 'active') {
                throw new LogicException('Este número já participa da campanha.');
            }
            if ($mcpApprovalId !== null && is_array($existingAssociation)) {
                throw new DomainException('Há provisionamento anterior deste número. Reconcilie-o antes de tentar novamente.');
            }

            if (is_array($existingAssociation)) {
                $pending = $pdo->prepare(
                    "UPDATE campaign_whatsapp_accounts SET provisioning_status = 'pending', last_error = NULL WHERE id = :id"
                );
                $pending->execute(['id' => (int) $existingAssociation['id']]);
            } else {
                $pending = $pdo->prepare(
                    'INSERT INTO campaign_whatsapp_accounts (campaign_id, whatsapp_account_id, execution_weight, is_primary, provisioning_status) '
                    . 'VALUES (:campaign_id, :account_id, 0, :is_primary, :status)'
                );
                $pending->execute([
                    'campaign_id' => $campaignId,
                    'account_id' => $whatsappAccountId,
                    'is_primary' => 0,
                    'status' => 'pending',
                ]);
            }

            $targets = self::provisioningTargets($pdo, $campaignId);
            if ($ownsTransaction) {
                $pdo->commit();
            }
            return ['account' => $targetAccount, 'actor' => $actorAccount, 'targets' => $targets];
        } catch (Throwable $exception) {
            if ($ownsTransaction && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $exception;
        }
    }

    public static function markProvisioned(int $campaignId, int $whatsappAccountId, int $userId): void
    {
        $pdo = Database::connection();
        $ownsTransaction = !$pdo->inTransaction();
        if ($ownsTransaction) {
            $pdo->beginTransaction();
        }
        try {
            self::assertOwnedCampaign($pdo, $campaignId, $userId, true);
            $update = $pdo->prepare(
                "UPDATE campaign_whatsapp_accounts SET provisioning_status = 'active', last_error = NULL, last_provisioned_at = CURRENT_TIMESTAMP "
                . 'WHERE campaign_id = :campaign_id AND whatsapp_account_id = :account_id'
            );
            $update->execute(['campaign_id' => $campaignId, 'account_id' => $whatsappAccountId]);
            if ($update->rowCount() !== 1) {
                throw new LogicException('Não foi possível confirmar o número nesta campanha.');
            }
            self::rebalanceEvenly($pdo, $campaignId);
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

    public static function markProvisioningFailed(int $campaignId, int $whatsappAccountId, string $message): void
    {
        $pdo = Database::connection();
        $pdo->beginTransaction();
        try {
            $statement = $pdo->prepare(
                "UPDATE campaign_whatsapp_accounts SET provisioning_status = 'failed', execution_weight = 0, last_error = :last_error "
                . 'WHERE campaign_id = :campaign_id AND whatsapp_account_id = :account_id AND is_primary = :is_primary'
            );
            $statement->execute([
                'last_error' => substr(trim($message), 0, 255),
                'campaign_id' => $campaignId,
                'account_id' => $whatsappAccountId,
                'is_primary' => 0,
            ]);
            if ($statement->rowCount() === 1) {
                self::rebalanceEvenly($pdo, $campaignId);
            }
            $pdo->commit();
        } catch (Throwable $exception) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $exception;
        }
    }

    /** @param array<int, int> $weights @param ?array<int, int> $expectedWeights */
    public static function updateWeights(int $campaignId, int $userId, array $weights, ?array $expectedWeights = null, ?Closure $onApplied = null, string $distributionMode = 'custom'): void
    {
        if (!in_array($distributionMode, ['equal', 'custom'], true)) {
            throw new InvalidArgumentException('Modo de distribuição inválido.');
        }
        $pdo = Database::connection();
        $pdo->beginTransaction();
        try {
            self::assertOwnedCampaign($pdo, $campaignId, $userId, true);
            $accounts = $pdo->prepare(
                "SELECT whatsapp_account_id, execution_weight FROM campaign_whatsapp_accounts WHERE campaign_id = :campaign_id AND provisioning_status = 'active' ORDER BY id ASC"
            );
            $accounts->execute(['campaign_id' => $campaignId]);
            $currentWeights = [];
            foreach ($accounts->fetchAll() as $account) {
                $currentWeights[(int) $account['whatsapp_account_id']] = (int) $account['execution_weight'];
            }
            if ($expectedWeights !== null) {
                ksort($currentWeights);
                ksort($expectedWeights);
                if ($currentWeights !== $expectedWeights) {
                    throw new DomainException('A distribuição mudou. Consulte os números novamente.');
                }
            }
            $accountIds = array_keys($currentWeights);
            sort($accountIds);
            $receivedIds = array_keys($weights);
            sort($receivedIds);
            if ($distributionMode === 'equal') {
                $weights = array_fill_keys($receivedIds, 1);
            }
            if ($accountIds === [] || $receivedIds !== $accountIds || ($distributionMode === 'custom' && array_sum($weights) !== 100)) {
                throw new LogicException('Distribua exatamente 100% entre todos os números ativos.');
            }
            foreach ($weights as $weight) {
                if (!is_int($weight) || $weight < 0 || $weight > 100) {
                    throw new LogicException('Cada percentual deve ficar entre 0% e 100%.');
                }
            }
            $update = $pdo->prepare(
                'UPDATE campaign_whatsapp_accounts SET execution_weight = :weight WHERE campaign_id = :campaign_id AND whatsapp_account_id = :account_id'
            );
            foreach ($weights as $accountId => $weight) {
                $update->execute(['weight' => $weight, 'campaign_id' => $campaignId, 'account_id' => $accountId]);
            }
            ksort($currentWeights);
            $normalizedWeights = array_map(static fn (int $weight): int => $weight, $weights);
            ksort($normalizedWeights);
            // Keep the campaign cursor continuous; existing destination routes are immutable here.
            if ($onApplied !== null) {
                $onApplied($currentWeights, $normalizedWeights);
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
     * Removes only the campaign association. The WhatsApp account and its memberships remain untouched.
     *
     * @return array{removed_account_id:int,replacement_account_id:int}
     */
    public static function removeFromCampaign(int $campaignId, int $whatsappAccountId, int $userId, ?Closure $onApplied = null): array
    {
        $pdo = Database::connection();
        $ownsTransaction = !$pdo->inTransaction();
        if ($ownsTransaction) {
            $pdo->beginTransaction();
        }
        try {
            $campaign = self::assertOwnedCampaign($pdo, $campaignId, $userId, true);
            self::assertNoPendingNumberAddition($pdo, $campaignId);
            $accountsSql = "SELECT id, whatsapp_account_id, is_primary, execution_weight FROM campaign_whatsapp_accounts "
                . "WHERE campaign_id = :campaign_id AND provisioning_status = 'active' ORDER BY is_primary DESC, id ASC";
            if (Database::supportsForUpdate()) {
                $accountsSql .= ' FOR UPDATE';
            }
            $accounts = $pdo->prepare($accountsSql);
            $accounts->execute(['campaign_id' => $campaignId]);
            $activeAccounts = $accounts->fetchAll();

            if (count($activeAccounts) <= 1) {
                throw new LogicException('A campanha precisa manter pelo menos um número ativo.');
            }

            $association = null;
            foreach ($activeAccounts as $account) {
                if ((int) $account['whatsapp_account_id'] === $whatsappAccountId) {
                    $association = $account;
                    break;
                }
            }
            if (!is_array($association)) {
                throw new LogicException('Este número não está ativo nesta campanha.');
            }

            // A sender cannot disappear while a scheduled/uncertain route may still use it.
            $pendingBroadcast = $pdo->prepare("SELECT 1 FROM campaign_broadcasts WHERE campaign_id = :campaign_id "
                . "AND status IN ('scheduled','retrying','sending','unconfirmed') LIMIT 1");
            $pendingBroadcast->execute(['campaign_id' => $campaignId]);
            if ($pendingBroadcast->fetchColumn() !== false) {
                throw new DomainException('Há disparos pendentes ou incertos. Conclua ou cancele antes de remover o número.');
            }
            $pendingModel = $pdo->prepare("SELECT 1 FROM campaign_community_model_updates WHERE campaign_id = :campaign_id "
                . "AND status IN ('scheduled','retrying','sending') LIMIT 1");
            $pendingModel->execute(['campaign_id' => $campaignId]);
            if ($pendingModel->fetchColumn() !== false) {
                throw new DomainException('Há atualizações de modelo pendentes. Conclua ou cancele antes de remover o número.');
            }
            foreach ([
                'mcp_community_text_sends' => "'queued','dispatching','uncertain'",
                'mcp_direct_messages' => "'queued','dispatching','uncertain'",
                'mcp_broadcast_sends' => "'pending_routing','ready','dispatching','uncertain'",
                'mcp_poll_sends' => "'pending_routing','ready','dispatching','uncertain'",
                'mcp_schedule_creations' => "'pending_routing','ready','dispatching','uncertain'",
                'mcp_schedule_route_edits' => "'pending','dispatching','uncertain'",
            ] as $table => $statuses) {
                if (!self::guardTableExists($pdo, $table)) {
                    continue;
                }
                $pending = $pdo->prepare("SELECT 1 FROM {$table} WHERE campaign_id = :campaign_id "
                    . "AND status IN ({$statuses}) LIMIT 1");
                $pending->execute(['campaign_id' => $campaignId]);
                if ($pending->fetchColumn() !== false) {
                    throw new DomainException('Há operação MCP pendente ou incerta. Reconcilie antes de remover o número.');
                }
            }

            $remainingAccountIds = array_values(array_map(
                static fn (array $account): int => (int) $account['whatsapp_account_id'],
                array_filter(
                    $activeAccounts,
                    static fn (array $account): bool => (int) $account['whatsapp_account_id'] !== $whatsappAccountId,
                ),
            ));
            $replacementAccountId = $remainingAccountIds[0];
            $removingPrimary = (int) ($campaign['whatsapp_account_id'] ?? 0) === $whatsappAccountId
                || (bool) $association['is_primary'];
            if ($removingPrimary) {
                $welcome = $pdo->prepare('SELECT welcome_private_enabled,welcome_full_enabled FROM campaigns WHERE id=?');
                $welcome->execute([$campaignId]);
                $flags = $welcome->fetch();
                if ((int)$flags['welcome_private_enabled'] === 1 || (int)$flags['welcome_full_enabled'] === 1) {
                    throw new DomainException('Desative e sincronize as boas-vindas antes de trocar o número principal.');
                }
                $q = $pdo->prepare('SELECT connection_id FROM whatsapp_accounts WHERE id=?'.(Database::supportsForUpdate() ? ' FOR UPDATE' : ''));
                $q->execute([$replacementAccountId]);
                self::assertWelcomeConfigurationAvailable($pdo, rtrim((string)$q->fetchColumn()));
            }

            $delete = $pdo->prepare(
                'DELETE FROM campaign_whatsapp_accounts WHERE campaign_id = :campaign_id '
                . "AND whatsapp_account_id = :account_id AND provisioning_status = 'active'"
            );
            $delete->execute(['campaign_id' => $campaignId, 'account_id' => $whatsappAccountId]);
            if ($delete->rowCount() !== 1) {
                throw new LogicException('Não foi possível remover este número da campanha.');
            }

            if ($removingPrimary) {
                $updateCampaign = $pdo->prepare('UPDATE campaigns SET whatsapp_account_id = :account_id WHERE id = :campaign_id');
                $updateCampaign->execute(['account_id' => $replacementAccountId, 'campaign_id' => $campaignId]);

                $falseLiteral = Database::isPostgreSql() ? 'FALSE' : '0';
                $trueLiteral = Database::isPostgreSql() ? 'TRUE' : '1';
                $pdo->prepare("UPDATE campaign_whatsapp_accounts SET is_primary = {$falseLiteral} WHERE campaign_id = :campaign_id")
                    ->execute(['campaign_id' => $campaignId]);
                $promote = $pdo->prepare(
                    "UPDATE campaign_whatsapp_accounts SET is_primary = {$trueLiteral} "
                    . 'WHERE campaign_id = :campaign_id AND whatsapp_account_id = :account_id'
                );
                $promote->execute(['campaign_id' => $campaignId, 'account_id' => $replacementAccountId]);
                if ($promote->rowCount() !== 1) {
                    throw new LogicException('Não foi possível definir o novo número principal da campanha.');
                }
            }

            self::rebalanceEvenly($pdo, $campaignId);
            if ($onApplied !== null) {
                $onApplied($association, $replacementAccountId, $removingPrimary, $activeAccounts);
            }
            if ($ownsTransaction) {
                $pdo->commit();
            }
            return [
                'removed_account_id' => $whatsappAccountId,
                'replacement_account_id' => $replacementAccountId,
            ];
        } catch (Throwable $exception) {
            if ($ownsTransaction && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $exception;
        }
    }

    /** @return array{id:int,connection_id:string,display_name:string,phone_number:?string,execution_weight:int} */
    public static function assignBroadcastAccount(int $broadcastId, int $campaignId, int $userId): array
    {
        return self::assignBroadcastTargets($broadcastId, $campaignId, $userId)['coordinator'];
    }

    /**
     * Assigns a sender to every destination exactly once and advances the weighted cursor per action.
     * Persisted target assignments make retries idempotent while the broadcast sender coordinates callbacks.
     *
     * @return array{coordinator:array{id:int,connection_id:string,display_name:string,phone_number:?string,execution_weight:int},routes:list<array{communityId:string,connectionId:string,whatsappAccountId:int,fallbackConnectionIds:list<string>>}
     */
    public static function assignBroadcastTargets(int $broadcastId, int $campaignId, int $userId): array
    {
        $pdo = Database::connection();
        $pdo->beginTransaction();
        try {
            self::assertOwnedCampaign($pdo, $campaignId, $userId, true);
            $broadcastSql = 'SELECT whatsapp_account_id FROM campaign_broadcasts WHERE id = :broadcast_id AND campaign_id = :campaign_id LIMIT 1';
            if (Database::supportsForUpdate()) {
                $broadcastSql .= ' FOR UPDATE';
            }
            $broadcast = $pdo->prepare($broadcastSql);
            $broadcast->execute(['broadcast_id' => $broadcastId, 'campaign_id' => $campaignId]);
            $broadcastRow = $broadcast->fetch();
            if (!is_array($broadcastRow)) {
                throw new LogicException('Este disparo não está disponível.');
            }

            $targetSql = 'SELECT id, community_jid, whatsapp_account_id FROM campaign_broadcast_targets '
                . 'WHERE broadcast_id = :broadcast_id ORDER BY id ASC';
            if (Database::supportsForUpdate()) {
                $targetSql .= ' FOR UPDATE';
            }
            $targetStatement = $pdo->prepare($targetSql);
            $targetStatement->execute(['broadcast_id' => $broadcastId]);
            $targets = $targetStatement->fetchAll();
            if ($targets === []) {
                throw new LogicException('Este disparo não possui Comunidades disponíveis.');
            }

            $accounts = $pdo->prepare(
                'SELECT whatsapp_accounts.id, whatsapp_accounts.connection_id, whatsapp_accounts.display_name, whatsapp_accounts.phone_number, '
                . 'campaign_whatsapp_accounts.execution_weight '
                . 'FROM campaign_whatsapp_accounts '
                . 'INNER JOIN whatsapp_accounts ON whatsapp_accounts.id = campaign_whatsapp_accounts.whatsapp_account_id '
                . 'WHERE campaign_whatsapp_accounts.campaign_id = :campaign_id '
                . "AND campaign_whatsapp_accounts.provisioning_status = 'active' AND campaign_whatsapp_accounts.execution_weight > 0 "
                . "AND whatsapp_accounts.connection_status = 'connected' "
                . 'ORDER BY campaign_whatsapp_accounts.is_primary DESC, campaign_whatsapp_accounts.id ASC'
            );
            $accounts->execute(['campaign_id' => $campaignId]);
            $eligible = $accounts->fetchAll();
            if ($eligible === []) {
                throw new LogicException('Nenhum número ativo desta campanha está conectado para executar o disparo.');
            }

            $accountsById = [];
            $divisor = 0;
            foreach ($eligible as $account) {
                $accountsById[(int) $account['id']] = $account;
                $divisor = self::greatestCommonDivisor($divisor, (int) $account['execution_weight']);
            }
            $divisor = max(1, $divisor);
            $slots = [];
            foreach ($eligible as $account) {
                $repetitions = max(1, intdiv((int) $account['execution_weight'], $divisor));
                for ($index = 0; $index < $repetitions; $index++) {
                    $slots[] = $account;
                }
            }

            $stateSql = 'SELECT next_slot FROM campaign_whatsapp_routing_state WHERE campaign_id = :campaign_id LIMIT 1';
            if (Database::supportsForUpdate()) {
                $stateSql .= ' FOR UPDATE';
            }
            $state = $pdo->prepare($stateSql);
            $state->execute(['campaign_id' => $campaignId]);
            $nextSlotValue = $state->fetchColumn();
            $nextSlot = $nextSlotValue === false ? 0 : max(0, (int) $nextSlotValue);
            $targetUpdate = $pdo->prepare(
                'UPDATE campaign_broadcast_targets SET whatsapp_account_id = :account_id '
                . 'WHERE id = :target_id AND whatsapp_account_id IS NULL'
            );
            $newAssignments = 0;
            foreach ($targets as &$target) {
                $accountId = (int) ($target['whatsapp_account_id'] ?? 0);
                if ($accountId > 0) {
                    if (!isset($accountsById[$accountId])) {
                        $persisted = self::accountById($pdo, $campaignId, $accountId);
                        if (!is_array($persisted)) {
                            throw new LogicException('Um número definido para este disparo não está mais disponível.');
                        }
                        $accountsById[$accountId] = $persisted;
                    }
                    continue;
                }
                $selected = $slots[($nextSlot + $newAssignments) % count($slots)];
                $accountId = (int) $selected['id'];
                $targetUpdate->execute(['account_id' => $accountId, 'target_id' => (int) $target['id']]);
                if ($targetUpdate->rowCount() !== 1) {
                    throw new LogicException('Não foi possível definir o número de uma Comunidade deste disparo.');
                }
                $target['whatsapp_account_id'] = $accountId;
                $newAssignments++;
            }
            unset($target);

            if ($nextSlotValue === false) {
                $insertState = $pdo->prepare(
                    'INSERT INTO campaign_whatsapp_routing_state (campaign_id, next_slot) VALUES (:campaign_id, :next_slot)'
                );
                $insertState->execute(['campaign_id' => $campaignId, 'next_slot' => $nextSlot + $newAssignments]);
            } elseif ($newAssignments > 0) {
                $updateState = $pdo->prepare(
                    'UPDATE campaign_whatsapp_routing_state SET next_slot = :next_slot, updated_at = CURRENT_TIMESTAMP WHERE campaign_id = :campaign_id'
                );
                $updateState->execute(['campaign_id' => $campaignId, 'next_slot' => $nextSlot + $newAssignments]);
            }

            $coordinatorAccountId = (int) ($broadcastRow['whatsapp_account_id'] ?? 0);
            if ($coordinatorAccountId <= 0) {
                $coordinatorAccountId = (int) $targets[0]['whatsapp_account_id'];
                $assign = $pdo->prepare(
                    'UPDATE campaign_broadcasts SET whatsapp_account_id = :account_id WHERE id = :broadcast_id AND campaign_id = :campaign_id AND whatsapp_account_id IS NULL'
                );
                $assign->execute(['account_id' => $coordinatorAccountId, 'broadcast_id' => $broadcastId, 'campaign_id' => $campaignId]);
                if ($assign->rowCount() !== 1) {
                    throw new LogicException('Não foi possível definir o coordenador deste disparo.');
                }
            }

            $coordinator = $accountsById[$coordinatorAccountId] ?? self::accountById($pdo, $campaignId, $coordinatorAccountId);
            if (!is_array($coordinator)) {
                throw new LogicException('O número coordenador deste disparo não está mais disponível.');
            }
            $routes = [];
            $eligibleConnectionIds = array_values(array_map(
                static fn (array $eligibleAccount): string => rtrim((string) $eligibleAccount['connection_id']),
                $eligible,
            ));
            foreach ($targets as $target) {
                $accountId = (int) $target['whatsapp_account_id'];
                $account = $accountsById[$accountId] ?? self::accountById($pdo, $campaignId, $accountId);
                if (!is_array($account)) {
                    throw new LogicException('Um número definido para este disparo não está mais disponível.');
                }
                $accountsById[$accountId] = $account;
                $routes[] = [
                    'communityId' => (string) $target['community_jid'],
                    'connectionId' => rtrim((string) $account['connection_id']),
                    'whatsappAccountId' => $accountId,
                    'fallbackConnectionIds' => array_values(array_filter(
                        $eligibleConnectionIds,
                        static fn (string $connectionId): bool => $connectionId !== rtrim((string) $account['connection_id']),
                    )),
                ];
            }
            $pdo->commit();
            return ['coordinator' => self::normalizeAccount($coordinator), 'routes' => $routes];
        } catch (Throwable $exception) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $exception;
        }
    }

    /** @return list<array<string,mixed>> */
    public static function activeSecondaryAccounts(int $campaignId): array
    {
        $statement = Database::connection()->prepare(
            'SELECT whatsapp_accounts.id, whatsapp_accounts.connection_id, whatsapp_accounts.display_name, whatsapp_accounts.phone_number '
            . 'FROM campaign_whatsapp_accounts '
            . 'INNER JOIN whatsapp_accounts ON whatsapp_accounts.id = campaign_whatsapp_accounts.whatsapp_account_id '
            . 'WHERE campaign_whatsapp_accounts.campaign_id = :campaign_id AND campaign_whatsapp_accounts.is_primary = '
            . (Database::isPostgreSql() ? 'FALSE ' : '0 ')
            . "AND campaign_whatsapp_accounts.provisioning_status = 'active' ORDER BY campaign_whatsapp_accounts.id ASC"
        );
        $statement->execute(['campaign_id' => $campaignId]);
        return $statement->fetchAll();
    }

    /** Ensures active secondary senders also administer a destination created after their association. */
    /** @return array{target_count:int,confirmed:int,failed:int,results:list<array{account_id:int,status:string}>} */
    public static function provisionActiveSecondariesForTarget(
        int $campaignId,
        string $administratorConnectionId,
        string $targetType,
        string $targetId,
        ?string $inviteUrl = null,
    ): array {
        if ($targetId === '' || !in_array($targetType, ['community', 'group'], true)) {
            return ['target_count' => 0, 'confirmed' => 0, 'failed' => 0, 'results' => []];
        }
        if ($targetType === 'group' && self::campaignHasCommunityDestinations($campaignId)) {
            return ['target_count' => 0, 'confirmed' => 0, 'failed' => 0, 'results' => []];
        }
        $results = [];
        foreach (self::activeSecondaryAccounts($campaignId) as $secondary) {
            $accountId = (int) $secondary['id'];
            $phone = preg_replace('/\D+/', '', (string) ($secondary['phone_number'] ?? ''));
            if (!is_string($phone) || $phone === '') {
                self::markProvisioningFailed($campaignId, $accountId, 'O telefone deste número não está disponível.');
                $results[] = ['account_id' => $accountId, 'status' => 'failed'];
                continue;
            }
            $result = WhatsAppConnector::provisionCampaignNumber(
                $administratorConnectionId,
                (string) ($secondary['connection_id'] ?? ''),
                $phone,
                [['type' => $targetType, 'id' => $targetId, 'inviteUrl' => self::safeInviteUrl($inviteUrl)]],
            );
            if (!is_array($result) || (int) ($result['failed'] ?? 1) !== 0 || (int) ($result['confirmed'] ?? 0) !== 1) {
                self::markProvisioningFailed(
                    $campaignId,
                    $accountId,
                    'O novo destino foi criado, mas o WhatsApp não confirmou este administrador.',
                );
                $results[] = ['account_id' => $accountId, 'status' => 'failed'];
            } else {
                $results[] = ['account_id' => $accountId, 'status' => 'confirmed'];
            }
        }
        return ['target_count' => count($results),
            'confirmed' => count(array_filter($results, static fn (array $row): bool => $row['status'] === 'confirmed')),
            'failed' => count(array_filter($results, static fn (array $row): bool => $row['status'] === 'failed')),
            'results' => $results];
    }

    /** Fresh WhatsApp metadata only; never adds or promotes a secondary sender. @return array{target_count:int,confirmed:int,unknown:int,results:list<array{account_id:int,status:string}>} */
    public static function secondaryProvisioningStatusForTarget(
        int $campaignId,
        string $administratorConnectionId,
        string $targetType,
        string $targetId,
        ?Closure $statusReader = null
    ): array {
        if ($targetId === '' || !in_array($targetType, ['community', 'group'], true)) {
            throw new InvalidArgumentException('Destino de provisionamento inválido.');
        }
        $statusReader ??= static fn (
            string $administrator,
            string $participant,
            string $phone,
            string $type,
            string $id
        ): ?array => WhatsAppConnector::campaignParticipantStatus(
            $administrator,
            $participant,
            $phone,
            $type,
            $id
        );
        $results = [];
        foreach (self::activeSecondaryAccounts($campaignId) as $secondary) {
            $accountId = (int) $secondary['id'];
            $phone = preg_replace('/\D+/', '', (string) ($secondary['phone_number'] ?? ''));
            $status = null;
            if (is_string($phone) && $phone !== '') {
                try {
                    $status = $statusReader(
                        $administratorConnectionId,
                        rtrim((string) ($secondary['connection_id'] ?? '')),
                        $phone,
                        $targetType,
                        $targetId
                    );
                } catch (Throwable $error) {
                    error_log('Consulta do administrador secundário indisponível: ' . $error::class);
                }
            }
            $results[] = ['account_id' => $accountId,
                'status' => is_array($status) && ($status['confirmed'] ?? null) === true
                    ? 'confirmed' : 'unknown'];
        }
        return ['target_count' => count($results),
            'confirmed' => count(array_filter($results, static fn (array $row): bool => $row['status'] === 'confirmed')),
            'unknown' => count(array_filter($results, static fn (array $row): bool => $row['status'] === 'unknown')),
            'results' => $results];
    }

    /** @return list<array{type:string,id:string,inviteUrl:?string}> */
    private static function provisioningTargets(PDO $pdo, int $campaignId): array
    {
        $targets = [];
        $communities = $pdo->prepare(
            "SELECT community_jid, invite_url FROM campaign_community_instances WHERE campaign_id = :campaign_id AND status IN ('active', 'full') AND community_jid IS NOT NULL AND community_jid <> '' ORDER BY community_sequence ASC"
        );
        $communities->execute(['campaign_id' => $campaignId]);
        foreach ($communities->fetchAll() as $community) {
            $targets[] = [
                'type' => 'community',
                'id' => (string) $community['community_jid'],
                'inviteUrl' => self::safeInviteUrl($community['invite_url'] ?? null),
            ];
        }
        if ($targets !== []) {
            return $targets;
        }
        $groups = $pdo->prepare(
            "SELECT group_jid, invite_url FROM campaign_group_instances WHERE campaign_id = :campaign_id AND status IN ('active', 'full') AND group_jid IS NOT NULL AND group_jid <> '' ORDER BY group_sequence ASC"
        );
        $groups->execute(['campaign_id' => $campaignId]);
        foreach ($groups->fetchAll() as $group) {
            $targets[] = [
                'type' => 'group',
                'id' => (string) $group['group_jid'],
                'inviteUrl' => self::safeInviteUrl($group['invite_url'] ?? null),
            ];
        }
        return $targets;
    }

    /** @return list<array{type:string,id:string,inviteUrl:?string}> */
    public static function currentProvisioningTargets(int $campaignId, int $userId): array
    {
        $pdo = Database::connection();
        if (!is_array(self::assertOwnedCampaign($pdo, $campaignId, $userId, false))) {
            throw new DomainException('Campanha não autorizada.');
        }
        return self::provisioningTargets($pdo, $campaignId);
    }

    /** Call under the campaign lock before changing its destination set. */
    public static function assertNoPendingNumberAddition(PDO $pdo, int $campaignId): void
    {
        CampaignGroupProvisionWorkflow::assertNoPending($pdo, $campaignId);
        self::assertCampaignWelcomeAvailable($pdo, $campaignId);
        if (!self::guardTableExists($pdo, 'mcp_campaign_number_additions')) {
            return;
        }
        $query = $pdo->prepare('SELECT 1 FROM mcp_campaign_number_additions '
            . 'WHERE active_campaign_id=:campaign_id LIMIT 1');
        $query->execute(['campaign_id' => $campaignId]);
        if ($query->fetchColumn() !== false) {
            throw new DomainException('Há associação de número pendente. Reconcilie antes de alterar os destinos da campanha.');
        }
    }

    /** Freeze shared rules when changing destinations, capacity, or primary sender. */
    public static function assertCampaignWelcomeAvailable(PDO $pdo, int $campaignId, ?string $modelOperationId = null, ?string $configurationOperationId = null): void
    {
        if (!self::guardTableExists($pdo, 'mcp_welcome_updates')) {
            return;
        }
        $q = $pdo->prepare('SELECT wa.connection_id FROM whatsapp_accounts wa INNER JOIN campaigns c ON c.whatsapp_account_id=wa.id WHERE c.id=?'
            .(Database::supportsForUpdate() ? ' FOR UPDATE' : ''));
        $q->execute([$campaignId]);
        $connection = $q->fetchColumn();
        if (is_string($connection)) {
            self::assertWelcomeConfigurationAvailable($pdo, rtrim($connection), null, $modelOperationId, $configurationOperationId);
        }
    }

    /** Welcome snapshots cannot overtake another resource's unfinished provision. */
    public static function assertWelcomeProvisioningSettled(PDO $pdo, string $connectionId): void
    {
        $q = $pdo->prepare("SELECT 1 FROM campaigns c INNER JOIN whatsapp_accounts wa ON wa.id=c.whatsapp_account_id "
            ."WHERE wa.connection_id=? AND (c.status='creating' OR EXISTS (SELECT 1 FROM campaign_community_instances i WHERE i.campaign_id=c.id AND i.status='creating')) LIMIT 1");
        $q->execute([$connectionId]);
        if ($q->fetchColumn() !== false) {
            throw new DomainException('Há provisionamento de comunidade pendente nesta conexão.');
        }
        if (self::guardTableExists($pdo, 'mcp_community_provision_requests')) {
            $q = $pdo->prepare('SELECT 1 FROM mcp_community_provision_requests r INNER JOIN campaigns c ON c.id=r.active_campaign_id '
                .'INNER JOIN whatsapp_accounts wa ON wa.id=c.whatsapp_account_id WHERE wa.connection_id=? LIMIT 1');
            $q->execute([$connectionId]);
            if ($q->fetchColumn() !== false) {
                throw new DomainException('Reconcilie o provisionamento antes de configurar boas-vindas.');
            }
        }
    }

    private static function campaignHasCommunityDestinations(int $campaignId): bool
    {
        $statement = Database::connection()->prepare(
            "SELECT 1 FROM campaign_community_instances WHERE campaign_id = :campaign_id AND status IN ('active', 'full') AND community_jid IS NOT NULL AND community_jid <> '' LIMIT 1"
        );
        $statement->execute(['campaign_id' => $campaignId]);
        return $statement->fetchColumn() !== false;
    }

    private static function safeInviteUrl(mixed $value): ?string
    {
        if (!is_string($value)) {
            return null;
        }
        $value = trim($value);
        return preg_match('#^https://chat\.whatsapp\.com/[A-Za-z0-9_-]{8,64}$#D', $value) === 1 ? $value : null;
    }

    /** Fixed table names only; older installations can lack newer MCP ledgers. */
    private static function guardTableExists(PDO $pdo, string $table): bool
    {
        if (Database::isMySql()) {
            $query = $pdo->prepare('SELECT COUNT(*) FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name=:table');
        } elseif (Database::isPostgreSql()) {
            $query = $pdo->prepare('SELECT COUNT(*) FROM information_schema.tables WHERE table_schema=current_schema() AND table_name=:table');
        } else {
            $query = $pdo->prepare("SELECT COUNT(*) FROM sqlite_master WHERE type='table' AND name=:table");
        }
        $query->execute(['table' => $table]);
        return (int) $query->fetchColumn() > 0;
    }

    /** Caller holds the WhatsApp account lock when writing welcome configuration. */
    public static function assertWelcomeConfigurationAvailable(
        PDO $pdo,
        string $connectionId,
        ?string $approvalId = null,
        ?string $modelOperationId = null,
        ?string $configurationOperationId = null
    ): void {
        CampaignCommunityConfigurationWorkflow::assertConnectionAvailable($pdo, $connectionId, $configurationOperationId);
        if (self::guardTableExists($pdo, 'campaign_model_transitions')) {
            $q = $pdo->prepare('SELECT t.operation_id FROM campaign_model_transitions t JOIN campaigns c ON c.id=t.active_campaign_id JOIN whatsapp_accounts w ON w.id=c.whatsapp_account_id WHERE w.connection_id=?');
            $q->execute([$connectionId]);
            foreach ($q->fetchAll(PDO::FETCH_COLUMN) as $id) {
                if ($id !== $modelOperationId) {
                    throw new DomainException('Há alteração de modelo pendente nesta conexão. Aguarde a reconciliação.');
                }
            }
        }
        if (!self::guardTableExists($pdo, 'mcp_welcome_updates')) {
            return;
        }
        $query = $pdo->prepare('SELECT approval_id FROM mcp_welcome_updates WHERE active_connection_id=:connection_id LIMIT 1');
        $query->execute(['connection_id' => $connectionId]);
        $pending = $query->fetchColumn();
        if ($pending !== false && $pending !== $approvalId) {
            throw new DomainException('Há configuração MCP de boas-vindas pendente. Reconcilie antes de alterar as regras desta conexão.');
        }
    }

    /** @return array<string,mixed>|false */
    private static function assertOwnedCampaign(PDO $pdo, int $campaignId, int $userId, bool $lock): array|false
    {
        $sql = 'SELECT campaigns.id, campaigns.whatsapp_account_id FROM campaigns INNER JOIN clients ON clients.id = campaigns.client_id '
            . 'WHERE campaigns.id = :campaign_id '
            . 'AND EXISTS (SELECT 1 FROM effective_client_access AS eca WHERE eca.client_id = clients.id AND eca.user_id = :user_id) LIMIT 1';
        if ($lock && Database::supportsForUpdate()) {
            $sql .= ' FOR UPDATE';
        }
        $statement = $pdo->prepare($sql);
        $statement->execute(['campaign_id' => $campaignId, 'user_id' => $userId]);
        $campaign = $statement->fetch();
        if (!is_array($campaign)) {
            throw new LogicException('Esta campanha não está disponível.');
        }
        return $campaign;
    }

    /** @return array{id:int,connection_id:string,display_name:string,phone_number:?string,execution_weight:int}|false */
    private static function accountById(PDO $pdo, int $campaignId, int $accountId): array|false
    {
        $statement = $pdo->prepare(
            'SELECT whatsapp_accounts.id, whatsapp_accounts.connection_id, whatsapp_accounts.display_name, whatsapp_accounts.phone_number, '
            . 'COALESCE(campaign_whatsapp_accounts.execution_weight, 0) AS execution_weight '
            . 'FROM whatsapp_accounts LEFT JOIN campaign_whatsapp_accounts ON campaign_whatsapp_accounts.whatsapp_account_id = whatsapp_accounts.id '
            . 'AND campaign_whatsapp_accounts.campaign_id = :campaign_id '
            . 'WHERE whatsapp_accounts.id = :account_id LIMIT 1'
        );
        $statement->execute(['account_id' => $accountId, 'campaign_id' => $campaignId]);
        $account = $statement->fetch();
        if (!is_array($account)) {
            return false;
        }
        return self::normalizeAccount($account);
    }

    /** @return array{id:int,connection_id:string,display_name:string,phone_number:?string,execution_weight:int} */
    private static function normalizeAccount(array $account): array
    {
        return [
            'id' => (int) $account['id'],
            'connection_id' => rtrim((string) $account['connection_id']),
            'display_name' => (string) ($account['display_name'] ?? ''),
            'phone_number' => is_string($account['phone_number'] ?? null) ? $account['phone_number'] : null,
            'execution_weight' => (int) $account['execution_weight'],
        ];
    }

    private static function rebalanceEvenly(PDO $pdo, int $campaignId): void
    {
        $accounts = $pdo->prepare(
            "SELECT whatsapp_account_id FROM campaign_whatsapp_accounts WHERE campaign_id = :campaign_id AND provisioning_status = 'active' ORDER BY is_primary DESC, id ASC"
        );
        $accounts->execute(['campaign_id' => $campaignId]);
        $ids = array_map(static fn (array $row): int => (int) $row['whatsapp_account_id'], $accounts->fetchAll());
        if ($ids === []) {
            return;
        }
        $update = $pdo->prepare(
            'UPDATE campaign_whatsapp_accounts SET execution_weight = :weight WHERE campaign_id = :campaign_id AND whatsapp_account_id = :account_id'
        );
        foreach ($ids as $index => $accountId) {
            $update->execute([
                'weight' => 1,
                'campaign_id' => $campaignId,
                'account_id' => $accountId,
            ]);
        }
    }

    /** Equal mode is encoded by unit weights, not rounded presentation percentages. */
    public static function distributionMode(array $accounts): string
    {
        $active = array_filter($accounts, static fn (array $account): bool =>
            !isset($account['provisioning_status']) || $account['provisioning_status'] === 'active');
        if ($active === []) {
            return 'custom';
        }
        foreach ($active as $account) {
            if ((int) $account['execution_weight'] !== 1) {
                return 'custom';
            }
        }
        return 'equal';
    }

    private static function greatestCommonDivisor(int $left, int $right): int
    {
        $left = abs($left);
        $right = abs($right);
        while ($right !== 0) {
            [$left, $right] = [$right, $left % $right];
        }
        return $left;
    }
}
