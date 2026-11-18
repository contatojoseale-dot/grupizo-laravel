<?php

declare(strict_types=1);

/** Existing Community permissions, never participant promotion/removal or campaign template editing. */
final class McpCommunityPermissionTools
{
    private Closure $read;
    private Closure $apply;
    private Closure $remoteStatus;
    private ?array $writableSettings = null;
    public function __construct(private McpTokenContext $context, ?Closure $read = null, ?Closure $apply = null, ?Closure $remoteStatus = null)
    {
        $this->read = $read ?? static fn (array $row): ?array => WhatsAppConnector::communityPermissionState($row['connection_id'], $row['entity_jid']);
        $this->apply = $apply ?? static fn (array $row): ?array => WhatsAppConnector::applyCommunityPermissions(
            $row['connection_id'],
            $row['entity_jid'],
            $row['approval_id'],
            json_decode($row['expected_json'], true, 16, JSON_THROW_ON_ERROR),
            json_decode($row['desired_json'], true, 16, JSON_THROW_ON_ERROR)
        );
        $this->remoteStatus = $remoteStatus ?? static fn (array $row): ?array => WhatsAppConnector::communityPermissionOperation($row['connection_id'], $row['approval_id']);
    }

    /** @param array<string,mixed> $desired @return array<string,mixed> */
    public function prepare(int $clientId, int $catalogId, array $desired, string $idempotencyKey): array
    {
        $this->context->requireClient($clientId, McpScopes::EDIT_COMMUNITY_PERMISSIONS);
        $group = $this->owned($clientId, $catalogId);
        $desired = self::state($desired);
        if (!$desired['announce']) {
            throw new InvalidArgumentException('Publicações da comunidade permanecem restritas aos administradores.');
        }
        $expected = $this->observe($group);
        if ($expected === null) {
            throw new DomainException('Não foi possível verificar as permissões atuais.');
        }
        if ($this->writableSettings !== null) {
            foreach ($desired as $field => $value) {
                if ($value !== $expected[$field] && !in_array($field, $this->writableSettings, true)) {
                    throw new DomainException('Esta opção não está disponível para a comunidade-pai: '.$field);
                }
            }
        }
        if ($expected === $desired) {
            throw new InvalidArgumentException('Nenhuma permissão foi alterada.');
        }
        $params = self::parameters($catalogId, $group, $expected, $desired);
        $approval = McpApprovals::prepare(
            $this->context,
            $clientId,
            McpScopes::EDIT_COMMUNITY_PERMISSIONS,
            'grupizo_community_permissions_update',
            $params,
            ['action_key' => 'community_permissions_update',
                'resource' => $group['group_name'] . ' · #' . $catalogId,
                'permission_before' => $expected, 'permission_after' => $desired],
            $idempotencyKey
        );
        return [...$approval, 'expected_state' => $expected];
    }

    /** @param array<string,mixed> $expected @param array<string,mixed> $desired @return array<string,mixed> */
    public function update(int $clientId, int $catalogId, array $expected, array $desired, string $approvalId): array
    {
        $this->context->requireClient($clientId, McpScopes::EDIT_COMMUNITY_PERMISSIONS);
        $expected = self::state($expected);
        $desired = self::state($desired);
        if (!$desired['announce']) {
            throw new InvalidArgumentException('Política de anúncios inválida.');
        }
        $group = $this->owned($clientId, $catalogId);
        $params = self::parameters($catalogId, $group, $expected, $desired);
        $hash = self::payloadHash($expected, $desired);
        $prior = self::row($approvalId);
        if (is_array($prior)) {
            $this->assertIntent($prior, $clientId);
            if ((int) $prior['catalog_id'] !== $catalogId || !hash_equals($prior['params_sha256'], $hash)
                || $prior['connection_id'] !== $group['connection_id'] || $prior['entity_jid'] !== $group['entity_jid']) {
                throw new DomainException('Parâmetros da aprovação divergentes.');
            }
            return self::result($prior);
        }
        if ($this->observe($group) !== $expected) {
            throw new DomainException('Permissões alteradas; prepare nova aprovação.');
        }
        $pdo = Database::connection();
        $pdo->beginTransaction();
        try {
            WelcomeConfigurationGate::lockConnection($pdo, $group['connection_id']);
            $lock = $pdo->prepare('SELECT id FROM whatsapp_group_catalog WHERE id = ?' . (Database::supportsForUpdate() ? ' FOR UPDATE' : ''));
            $lock->execute([$catalogId]);
            if (!$lock->fetchColumn()) {
                throw new DomainException('Recurso alterado.');
            }
            $lockedGroup = $this->owned($clientId, $catalogId);
            if ($lockedGroup['entity_jid'] !== $group['entity_jid']
                || $lockedGroup['connection_id'] !== $group['connection_id']) {
                throw new DomainException('Recurso ou conexão alterados; prepare nova aprovação.');
            }
            McpApprovals::consume(
                $this->context,
                $approvalId,
                $clientId,
                McpScopes::EDIT_COMMUNITY_PERMISSIONS,
                'grupizo_community_permissions_update',
                $params
            );
            $pdo->prepare('INSERT INTO mcp_community_permission_edits (approval_id,authorization_id,user_id,client_id,catalog_id,active_entity_jid,connection_id,entity_jid,expected_json,desired_json,params_sha256) VALUES (?,?,?,?,?,?,?,?,?,?,?)')
                ->execute([$approvalId,$this->context->authorizationId(),$this->context->userId(),$clientId,$catalogId,
                    $group['entity_jid'],$group['connection_id'],$group['entity_jid'],json_encode($expected, JSON_THROW_ON_ERROR),json_encode($desired, JSON_THROW_ON_ERROR),$hash]);
            self::audit(self::row($approvalId), 'mcp_community_permissions_requested');
            $pdo->commit();
        } catch (Throwable $error) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            } throw $error;
        }
        WorkerRuntime::signal('mcp-write', $approvalId);
        return self::result(self::row($approvalId));
    }

    /** @return array<string,mixed> */
    public function status(int $clientId, string $approvalId): array
    {
        $this->context->requireClient($clientId, McpScopes::EDIT_COMMUNITY_PERMISSIONS);
        $row = self::row($approvalId);
        if (!is_array($row)) {
            throw new DomainException('Operação não encontrada.');
        }
        $this->assertIntent($row, $clientId);
        return $this->reconcile($row);
    }

    public static function dispatchAllowed(string $connection, string $id): bool
    {
        $row = self::row($id);
        if (!is_array($row) || $row['status'] !== 'dispatching' || $row['connection_id'] !== $connection) {
            return false;
        }
        try {
            $context = self::context($row);
            $context->requireClient((int) $row['client_id'], McpScopes::EDIT_COMMUNITY_PERMISSIONS);
            $group = (new self($context))->owned((int) $row['client_id'], (int) $row['catalog_id']);
            return $group['connection_id'] === $row['connection_id']
                && $group['entity_jid'] === $row['entity_jid'];
        } catch (DomainException) {
            return false;
        }
    }

    /** @return list<string> */
    public static function pending(int $limit = 10): array
    {
        return Database::connection()->query("SELECT approval_id FROM mcp_community_permission_edits WHERE status IN ('queued','dispatching','uncertain') ORDER BY created_at LIMIT " . max(1, min(100, $limit)))->fetchAll(PDO::FETCH_COLUMN);
    }

    /** @return array<string,mixed> */
    public static function processOne(string $id, ?Closure $read = null, ?Closure $apply = null, ?Closure $remoteStatus = null): array
    {
        if (PHP_SAPI !== 'cli') {
            throw new LogicException('Execução exige worker.');
        }
        $row = self::row($id);
        if (!is_array($row)) {
            throw new DomainException('Operação não encontrada.');
        }
        $tools = new self(self::context($row), $read, $apply, $remoteStatus);
        if ($row['status'] !== 'queued') {
            return $tools->reconcile($row);
        }
        try {
            $tools->context->requireClient((int) $row['client_id'], McpScopes::EDIT_COMMUNITY_PERMISSIONS);
        } catch (DomainException) {
            return self::result($row);
        }
        $group = $tools->owned((int) $row['client_id'], (int) $row['catalog_id']);
        if ($group['connection_id'] !== $row['connection_id'] || $group['entity_jid'] !== $row['entity_jid']) {
            self::reject($id);
            return self::result(self::row($id));
        }
        $current = $tools->observe($row);
        if ($current === null) {
            return self::result($row);
        }
        if ($current !== self::state(json_decode($row['expected_json'], true, 16, JSON_THROW_ON_ERROR))) {
            self::reject($id);
            return self::result(self::row($id));
        }
        $claim = Database::connection()->prepare("UPDATE mcp_community_permission_edits SET status='dispatching',updated_at=CURRENT_TIMESTAMP WHERE approval_id=? AND status='queued'");
        $claim->execute([$id]);
        if ($claim->rowCount() !== 1) {
            return self::result(self::row($id));
        }
        $row = self::row($id);
        if (!self::dispatchAllowed($row['connection_id'], $id)) {
            Database::connection()->prepare("UPDATE mcp_community_permission_edits SET status='queued' WHERE approval_id=? AND status='dispatching'")->execute([$id]);
            return self::result(self::row($id));
        }
        try {
            ($tools->apply)($row);
        } catch (Throwable $error) {
            error_log('MCP permissions uncertain: ' . $error::class);
        }
        Database::connection()->prepare("UPDATE mcp_community_permission_edits SET status='uncertain',updated_at=CURRENT_TIMESTAMP WHERE approval_id=? AND status='dispatching'")->execute([$id]);
        return $tools->reconcile(self::row($id));
    }

    private function reconcile(array $row): array
    {
        if (!in_array($row['status'], ['dispatching','uncertain'], true)) {
            return self::result($row);
        }
        try {
            $remote = ($this->remoteStatus)($row);
        } catch (Throwable) {
            $remote = null;
        }
        // A durable external intent is required even when the effective values happen to match.
        if (!is_array($remote) || !in_array($remote['status'] ?? '', ['completed','uncertain'], true)
            || ($remote['entityId'] ?? '') !== $row['entity_jid'] || ($remote['entityType'] ?? '') !== 'community'
            || ($remote['operationKey'] ?? '') !== $row['approval_id'] || ($remote['payloadSha256'] ?? '') !== $row['params_sha256']
            || ($remote['operation']['stale'] ?? false) === true) {
            return self::result($row);
        }
        $desired = self::state(json_decode($row['desired_json'], true, 16, JSON_THROW_ON_ERROR));
        if ($this->observe($row) !== $desired) {
            return self::result($row);
        }
        $pdo = Database::connection();
        $pdo->beginTransaction();
        try {
            $update = $pdo->prepare("UPDATE mcp_community_permission_edits SET status='completed',active_entity_jid=NULL,updated_at=CURRENT_TIMESTAMP WHERE approval_id=? AND status IN ('dispatching','uncertain')");
            $update->execute([$row['approval_id']]);
            if ($update->rowCount() === 1) {
                self::audit($row, 'mcp_community_permissions_updated');
            }
            $pdo->commit();
        } catch (Throwable $error) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            } throw $error;
        }
        return self::result(self::row($row['approval_id']));
    }

    private function observe(array $row): ?array
    {
        try {
            $response = ($this->read)($row);
            if (!is_array($response) || ($response['operation']['stale'] ?? false) === true
                || ($response['entityId'] ?? '') !== $row['entity_jid']) {
                return null;
            }
            $this->writableSettings = is_array($response['writableSettings'] ?? null) ? $response['writableSettings'] : null;
            return self::state($response['state'] ?? []);
        } catch (Throwable) {
            return null;
        }
    }
    private function owned(int $client, int $catalog): array
    {
        $group = GroupRepository::findOwned($catalog, $client, $this->context->userId());
        if (!is_array($group) || $group['entity_type'] !== 'community' || $group['availability_status'] !== 'active'
            || $group['connection_status'] !== 'connected') {
            throw new DomainException('Comunidade não autorizada ou indisponível.');
        }
        if (CampaignCommunityConfigurationWorkflow::hasBlockingJid((string)$group['group_jid'])) {
            throw new DomainException('Há configuração global pendente.');
        }
        $plan = Database::connection()->prepare('SELECT plan_code FROM users WHERE id=?');
        $plan->execute([$this->context->userId()]);
        if (!InstallationPolicy::allows('mcp')) {
            throw new DomainException('Configuração de comunidades exige Plus.');
        }
        return [...$group,'entity_jid' => (string)$group['group_jid']];
    }
    private static function state(array $value): array
    {
        if (count($value) !== 5 || !is_bool($value['announce'] ?? null) || !is_bool($value['locked'] ?? null)
            || !in_array($value['memberAddMode'] ?? null, ['admin_add','all_member_add'], true)
            || !in_array($value['joinApproval'] ?? null, ['on','off'], true) || !in_array($value['groupCreationMode'] ?? null, ['admins','anyone'], true)) {
            throw new InvalidArgumentException('Permissões inválidas.');
        }
        return ['announce' => $value['announce'],'locked' => $value['locked'],'memberAddMode' => $value['memberAddMode'],
            'joinApproval' => $value['joinApproval'],'groupCreationMode' => $value['groupCreationMode']];
    }
    private static function payloadHash(array $expected, array $desired): string
    {
        return hash('sha256', json_encode(compact('expected', 'desired'), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }
    private static function parameters(int $catalog, array $group, array $expected, array $desired): array
    {
        return ['catalog_id' => $catalog,'connection_id' => $group['connection_id'],'entity_jid' => $group['entity_jid'],'expected' => $expected,'desired' => $desired];
    }
    private static function context(array $row): McpTokenContext
    {
        return new McpTokenContext((int)$row['user_id'], (int)$row['authorization_id'], new McpAuthorizationRepository(Database::connection()));
    }
    private static function row(string $id): array|false
    {
        if (preg_match('/^[a-f0-9]{48}$/D', $id) !== 1) {
            throw new InvalidArgumentException('Identidade inválida.');
        }
        $q = Database::connection()->prepare('SELECT * FROM mcp_community_permission_edits WHERE approval_id=?');
        $q->execute([$id]);
        return $q->fetch();
    }
    private function assertIntent(array $row, int $client): void
    {
        if ((int)$row['client_id'] !== $client || (int)$row['user_id'] !== $this->context->userId() || (int)$row['authorization_id'] !== $this->context->authorizationId()) {
            throw new DomainException('Operação não autorizada.');
        }
    }
    private static function reject(string $id): void
    {
        Database::connection()->prepare("UPDATE mcp_community_permission_edits SET status='rejected',active_entity_jid=NULL WHERE approval_id=? AND status='queued'")->execute([$id]);
    }
    public static function hasBlockingJid(string $jid): bool
    {
        $q = Database::connection()->prepare('SELECT 1 FROM mcp_community_permission_edits WHERE active_entity_jid=?');
        $q->execute([$jid]);
        return $q->fetchColumn() !== false;
    }
    private static function audit(array $row, string $event): void
    {
        Audit::recordStrict($event, (int)$row['user_id'], ['client_id' => (int)$row['client_id'],'resource_type' => 'community','resource_id' => (int)$row['catalog_id'],'mcp_grant_id' => (int)$row['authorization_id'],'mcp_tool' => 'grupizo_community_permissions_update','mcp_approval_hash' => hash('sha256', $row['approval_id'])]);
    }
    private static function result(array $row): array
    {
        return ['approval_id' => $row['approval_id'],'catalog_id' => (int)$row['catalog_id'],'status' => $row['status'],'confirmation' => $row['status'] === 'completed' ? 'effective_permissions_observed' : null];
    }
}
