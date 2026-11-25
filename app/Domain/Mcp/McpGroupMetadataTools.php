<?php

declare(strict_types=1);

namespace App\Domain\Mcp;

use App\Domain\Campaigns\CampaignGroupProvisionWorkflow;
use App\Domain\Campaigns\CampaignModelWorkflow;
use App\Domain\Groups\GroupRepository;
use App\Domain\Security\AuditLogger;
use App\Domain\WhatsApp\WhatsAppConnector;
use App\Domain\Workers\WorkerRuntime;
use App\Support\LegacyDb;
use Closure;
use DomainException;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;
use PDO;
use RuntimeException;
use Throwable;

/** Edição conservadora: nunca repete um POST de resultado incerto ao WhatsApp. */
final class McpGroupMetadataTools
{
    private Closure $connectionStatus;
    private Closure $entities;
    private Closure $updateGroup;
    private Closure $updateCommunity;

    public function __construct(
        private McpTokenContext $context,
        ?Closure $connectionStatus = null,
        ?Closure $entities = null,
        ?Closure $updateGroup = null,
        ?Closure $updateCommunity = null
    ) {
        $this->connectionStatus = $connectionStatus ?? static fn (string $id): ?array => app(WhatsAppConnector::class)->connectionStatus($id);
        $this->entities = $entities ?? static fn (string $id): ?array => app(WhatsAppConnector::class)->availableGroupEntities($id);
        $this->updateGroup = $updateGroup ?? static fn (string $connectionId, string $jid, string $name, string $description): ?array =>
            app(WhatsAppConnector::class)->applyGroupTemplate($connectionId, $jid, $name, $description, null, false);
        $this->updateCommunity = $updateCommunity ?? static fn (string $connectionId, string $jid, string $name, string $description): ?array =>
            app(WhatsAppConnector::class)->updateCommunity($connectionId, $jid, $name, $description, null);
    }

    /**
     * @param string $expectedName Nome atual retornado por groups; nunca adivinhar.
     * @param string $expectedDescription Descrição atual retornada por groups; vazio somente se a consulta retornar vazio.
     * @return array<string,mixed>
     */
    public function updateForMcp(
        int $clientId,
        int $catalogId,
        string $expectedName,
        string $expectedDescription,
        string $name,
        string $description,
        string $idempotencyKey
    ): array {
        try {
            return $this->update($clientId, $catalogId, $expectedName, $expectedDescription, $name, $description, $idempotencyKey);
        } catch (DomainException|InvalidArgumentException $error) {
            // Only known business/input errors are public. SQL/transport failures remain private.
            throw new \Mcp\Exception\ToolCallException($error->getMessage());
        }
    }

    /** @return array<string,mixed> */
    public function update(
        int $clientId,
        int $catalogId,
        string $expectedName,
        string $expectedDescription,
        string $name,
        string $description,
        string $idempotencyKey
    ): array {
        $this->context->requireClient($clientId, McpScopes::EDIT_GROUP_METADATA);
        if ($catalogId < 1 || preg_match('/^[A-Za-z0-9_-]{16,128}$/D', $idempotencyKey) !== 1) {
            throw new InvalidArgumentException('Grupo ou chave de idempotência inválida.');
        }
        self::validateText($name, $description);
        self::validateText($expectedName, $expectedDescription);
        if ($name === $expectedName && $description === $expectedDescription) {
            throw new InvalidArgumentException('Informe pelo menos uma alteração de nome ou descrição.');
        }
        $params = compact('catalogId', 'expectedName', 'expectedDescription', 'name', 'description');
        $hash = hash('sha256', json_encode($params, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
        $existing = self::byKey($this->context->authorizationId(), $clientId, $idempotencyKey);
        if (is_array($existing)) {
            $this->assertExisting($existing, $catalogId, $hash);
            return self::result($existing, match ($existing['status']) {
                'completed' => 'updated', 'rejected' => 'not_updated', default => 'pending_confirmation',
            });
        }
        $group = $this->owned($clientId, $catalogId);
        if (McpGroupPhotoTools::hasBlockingIntent($catalogId)) {
            throw new DomainException('Uma alteração de foto deste recurso ainda aguarda confirmação.');
        }
        if ($group['group_name'] !== $expectedName || (string) ($group['group_description'] ?? '') !== $expectedDescription) {
            throw new DomainException('Os dados mudaram ou os valores esperados estão incorretos. Consulte groups e use name e description atuais como expectedName e expectedDescription; não adivinhe esses valores.');
        }
        $remote = ($this->connectionStatus)((string) $group['connection_id']);
        if (($remote['status'] ?? null) !== 'connected') {
            throw new DomainException('Número desconectado.');
        }
        $live = $this->live($group);
        if (!is_array($live) || $live['name'] !== $expectedName || $live['description'] !== $expectedDescription) {
            throw new DomainException('Os dados no WhatsApp mudaram. Sincronize e consulte novamente.');
        }

        $pdo = LegacyDb::connection();
        LegacyDb::begin();
        try {
            $lock = $pdo->prepare('SELECT id FROM whatsapp_group_catalog WHERE id = :id'
                . (LegacyDb::supportsForUpdate() ? ' FOR UPDATE' : ''));
            $lock->execute(['id' => $catalogId]);
            if ($lock->fetchColumn() === false) {
                throw new DomainException('Grupo não encontrado.');
            }
            $group = $this->owned($clientId, $catalogId);
            if ($group['group_name'] !== $expectedName || (string) ($group['group_description'] ?? '') !== $expectedDescription) {
                throw new DomainException('Grupo ou comunidade alterado. Consulte-o novamente.');
            }
            $this->context->requireClient($clientId, McpScopes::EDIT_GROUP_METADATA);
            $pending = $pdo->prepare("SELECT 1 FROM mcp_group_metadata_edits WHERE catalog_id = :id "
                . "AND status IN ('pending','dispatching','uncertain') LIMIT 1");
            $pending->execute(['id' => $catalogId]);
            if ($pending->fetchColumn() !== false) {
                throw new DomainException('Outra edição deste grupo está pendente.');
            }
            $insert = $pdo->prepare('INSERT INTO mcp_group_metadata_edits '
                . '(authorization_id,user_id,client_id,catalog_id,connection_id,entity_jid,entity_type,idempotency_key,'
                . 'params_sha256,expected_name,expected_description,new_name,new_description) '
                . 'VALUES (:authorization_id,:user_id,:client_id,:catalog_id,:connection_id,:entity_jid,:entity_type,'
                . ':idempotency_key,:params_sha256,:expected_name,:expected_description,:new_name,:new_description)');
            $insert->execute(['authorization_id' => $this->context->authorizationId(), 'user_id' => $this->context->userId(),
                'client_id' => $clientId, 'catalog_id' => $catalogId, 'connection_id' => $group['connection_id'],
                'entity_jid' => $group['group_jid'], 'entity_type' => $group['entity_type'],
                'idempotency_key' => $idempotencyKey, 'params_sha256' => $hash,
                'expected_name' => $expectedName, 'expected_description' => $expectedDescription,
                'new_name' => $name, 'new_description' => $description]);
            $intentId = LegacyDb::lastInsertId($pdo);
            app(AuditLogger::class)->recordStrict('mcp_group_metadata_edit_requested', $this->context->userId(), [
                'client_id' => $clientId, 'resource_type' => (string) $group['entity_type'], 'resource_id' => $catalogId,
                'mcp_tool' => 'grupizo_group_metadata_update', 'mcp_grant_id' => $this->context->authorizationId(),
                'mcp_request_hash' => hash('sha256', $idempotencyKey)]);
            LegacyDb::commit();
        } catch (Throwable $error) {
            if ($pdo->inTransaction()) {
                LegacyDb::rollBack();
            }
            throw $error;
        }
        app(WorkerRuntime::class)->signal('mcp-write', (string) $intentId);
        return self::result(self::byId($intentId), 'pending_confirmation');
    }

    /** @return array<string,mixed> */
    public function updateStatus(int $clientId, int $intentId): array
    {
        $this->context->requireClient($clientId, McpScopes::EDIT_GROUP_METADATA);
        $row = self::byId($intentId);
        if (!is_array($row) || (int) $row['client_id'] !== $clientId
            || (int) $row['authorization_id'] !== $this->context->authorizationId()
            || (int) $row['user_id'] !== $this->context->userId()) {
            throw new DomainException('Edição não encontrada.');
        }
        return $this->advance($row, false);
    }

    /** @return list<int> */
    public static function pending(int $limit = 20): array
    {
        $query = LegacyDb::connection()->query("SELECT id FROM mcp_group_metadata_edits "
            . "WHERE status IN ('pending','dispatching','uncertain') ORDER BY id LIMIT " . max(1, min(100, $limit)));
        return array_map('intval', $query->fetchAll(PDO::FETCH_COLUMN));
    }

    /**
     * Internal recovery does not authenticate a revoked OAuth token or permit another POST.
     * @return array<mixed>
     */
    public static function processOne(
        int $intentId,
        ?Closure $connectionStatus = null,
        ?Closure $entities = null,
        ?Closure $updateGroup = null,
        ?Closure $updateCommunity = null
    ): array {
        $row = self::byId($intentId);
        if (!is_array($row)) {
            throw new DomainException('Edição não encontrada.');
        }
        $context = new McpTokenContext(
            (int) $row['user_id'],
            (int) $row['authorization_id'],
            new McpAuthorizationRepository(LegacyDb::connection()),
            [McpScopes::EDIT_GROUP_METADATA]
        );
        $tools = new self($context, $connectionStatus, $entities, $updateGroup, $updateCommunity);
        return $tools->advance($row, true);
    }

    /** Protege as ações do painel enquanto o resultado externo ainda não foi confirmado. */
    public static function hasBlockingIntent(int $catalogId): bool
    {
        $query = LegacyDb::connection()->prepare("SELECT 1 FROM mcp_group_metadata_edits WHERE catalog_id = :id "
            . "AND status IN ('pending','dispatching','uncertain') LIMIT 1");
        $query->execute(['id' => $catalogId]);
        return $query->fetchColumn() !== false;
    }

    /**
     * @param array<string,mixed> $row
     * @return array<mixed>
     */
    private function advance(array $row, bool $mayDispatch): array
    {
        if ($row['status'] === 'completed') {
            return self::result($row, 'updated');
        }
        if ($row['status'] === 'rejected') {
            return self::result($row, 'not_updated');
        }
        if ($row['status'] === 'pending' && !$mayDispatch) {
            return self::result($row, 'pending_confirmation');
        }
        $claimed = false;
        if ($row['status'] === 'pending' && $mayDispatch) {
            $claim = LegacyDb::connection()->prepare("UPDATE mcp_group_metadata_edits SET status = 'dispatching', "
                . "updated_at = CURRENT_TIMESTAMP WHERE id = :id AND status = 'pending'");
            $claim->execute(['id' => $row['id']]);
            if ($claim->rowCount() === 1) {
                $claimed = true;
                try {
                    $this->context->requireClient((int) $row['client_id'], McpScopes::EDIT_GROUP_METADATA);
                    $current = $this->owned((int) $row['client_id'], (int) $row['catalog_id']);
                    if ((string) $current['connection_id'] !== (string) $row['connection_id']
                        || (string) $current['group_jid'] !== (string) $row['entity_jid']
                        || (string) $current['entity_type'] !== (string) $row['entity_type']
                        || (string) $current['group_name'] !== (string) $row['expected_name']
                        || (string) ($current['group_description'] ?? '') !== (string) $row['expected_description']) {
                        throw new DomainException('Grupo ou comunidade alterado antes do envio.');
                    }
                } catch (DomainException $error) {
                    LegacyDb::connection()->prepare("UPDATE mcp_group_metadata_edits SET status = 'rejected', "
                        . "updated_at = CURRENT_TIMESTAMP WHERE id = :id AND status = 'dispatching'")->execute(['id' => $row['id']]);
                    return self::result($row, 'not_updated');
                }
                try {
                    $operation = $row['entity_type'] === 'community' ? $this->updateCommunity : $this->updateGroup;
                    $operation(
                        (string) $row['connection_id'],
                        (string) $row['entity_jid'],
                        (string) $row['new_name'],
                        (string) $row['new_description']
                    );
                } catch (Throwable $error) {
                    Log::warning('MCP group metadata update uncertain: ' . $error::class);
                }
            }
        }
        $result = $this->reconcile($row);
        if ($claimed && $result['status'] === 'pending_confirmation') {
            LegacyDb::connection()->prepare("UPDATE mcp_group_metadata_edits SET status = 'uncertain', "
                . "updated_at = CURRENT_TIMESTAMP WHERE id = :id AND status = 'dispatching'")->execute(['id' => $row['id']]);
        }
        return $result;
    }

    /**
     * @param array<string,mixed> $row
     * @return array<mixed>
     */
    private function reconcile(array $row): array
    {
        $live = $this->live($row);
        if (!is_array($live) || $live['name'] !== (string) $row['new_name']
            || $live['description'] !== (string) $row['new_description']) {
            return self::result($row, 'pending_confirmation');
        }
        $pdo = LegacyDb::connection();
        LegacyDb::begin();
        try {
            $lock = $pdo->prepare('SELECT status FROM mcp_group_metadata_edits WHERE id = :id'
                . (LegacyDb::supportsForUpdate() ? ' FOR UPDATE' : ''));
            $lock->execute(['id' => $row['id']]);
            if ($lock->fetchColumn() === 'completed') {
                LegacyDb::commit();
                return self::result($row, 'updated');
            }
            $catalog = $pdo->prepare('SELECT group_name,group_description,group_jid,entity_type FROM whatsapp_group_catalog WHERE id = :id'
                . (LegacyDb::supportsForUpdate() ? ' FOR UPDATE' : ''));
            $catalog->execute(['id' => $row['catalog_id']]);
            $current = $catalog->fetch();
            if (!is_array($current) || $current['group_name'] !== $row['expected_name']
                || (string) ($current['group_description'] ?? '') !== (string) $row['expected_description']
                || $current['group_jid'] !== $row['entity_jid'] || $current['entity_type'] !== $row['entity_type']) {
                throw new RuntimeException('WhatsApp atualizado, mas o catálogo divergiu. Reconciliação manual necessária.');
            }
            app(GroupRepository::class)->updateSnapshot(
                (int) $row['catalog_id'],
                (int) $row['client_id'],
                (int) $row['user_id'],
                (string) $row['new_name'],
                (string) $row['new_description']
            );
            app(AuditLogger::class)->recordStrict('mcp_group_metadata_updated', (int) $row['user_id'], [
                'client_id' => (int) $row['client_id'], 'resource_type' => (string) $row['entity_type'],
                'resource_id' => (int) $row['catalog_id'], 'mcp_tool' => 'grupizo_group_metadata_update',
                'mcp_grant_id' => (int) $row['authorization_id'],
                'mcp_request_hash' => hash('sha256', (string) $row['idempotency_key'])]);
            $pdo->prepare("UPDATE mcp_group_metadata_edits SET status = 'completed', updated_at = CURRENT_TIMESTAMP WHERE id = :id")
                ->execute(['id' => $row['id']]);
            LegacyDb::commit();
        } catch (Throwable $error) {
            if ($pdo->inTransaction()) {
                LegacyDb::rollBack();
            }
            throw $error;
        }
        return self::result($row, 'updated');
    }

    /**
     * @param array<string,mixed> $row
     * @return null|array<mixed>
     */
    private function live(array $row): ?array
    {
        try {
            $available = ($this->entities)((string) $row['connection_id']);
        } catch (Throwable $error) {
            Log::warning('MCP group metadata status unavailable: ' . $error::class);
            return null;
        }
        if (!is_array($available) || ($available['operation']['stale'] ?? false) === true
            || !is_array($available['groups'] ?? null) || !is_array($available['communities'] ?? null)
            || !array_is_list($available['groups']) || !array_is_list($available['communities'])) {
            return null;
        }
        $jid = (string) ($row['entity_jid'] ?? $row['group_jid'] ?? '');
        $isCommunity = (string) $row['entity_type'] === 'community';
        foreach ($available[$isCommunity ? 'communities' : 'groups'] as $entity) {
            if (!is_array($entity) || (string) ($entity[$isCommunity ? 'communityId' : 'groupId'] ?? '') !== $jid) {
                continue;
            }
            if (!is_string($entity['name'] ?? null) || !is_string($entity['description'] ?? null)) {
                return null;
            }
            return ['name' => $entity['name'], 'description' => $entity['description']];
        }
        return null;
    }

    /** @return array<string,mixed> */
    private function owned(int $clientId, int $catalogId): array
    {
        $group = app(GroupRepository::class)->findOwned($catalogId, $clientId, $this->context->userId());
        if (!is_array($group) || !in_array((string) $group['entity_type'], ['group','community'], true)
            || (string) ($group['availability_status'] ?? 'active') !== 'active'
            || (string) ($group['connection_status'] ?? '') !== 'connected'
            || CampaignGroupProvisionWorkflow::hasBlockingJid((string)$group['group_jid'])
            || CampaignModelWorkflow::hasBlockingJid((string)$group['group_jid'])) {
            throw new DomainException('Grupo ou comunidade não autorizado ou indisponível.');
        }
        return $group;
    }

    private static function validateText(string $name, string $description): void
    {
        if ($name !== trim($name) || mb_strlen($name) < 2 || mb_strlen($name) > 120
            || preg_match('/[\p{C}]/u', $name) === 1 || mb_strlen($description) > 1000
            || preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', $description) === 1) {
            throw new InvalidArgumentException('Nome ou descrição inválidos.');
        }
    }

    /** @return array<string,mixed>|false */
    private static function byKey(int $authorizationId, int $clientId, string $key): array|false
    {
        $query = LegacyDb::connection()->prepare('SELECT * FROM mcp_group_metadata_edits WHERE authorization_id = :grant '
            . 'AND client_id = :client AND idempotency_key = :key');
        $query->execute(['grant' => $authorizationId, 'client' => $clientId, 'key' => $key]);
        return $query->fetch();
    }

    /** @return array<string,mixed>|false */
    private static function byId(int $id): array|false
    {
        $query = LegacyDb::connection()->prepare('SELECT * FROM mcp_group_metadata_edits WHERE id = :id');
        $query->execute(['id' => $id]);
        return $query->fetch();
    }

    /** @param array<string,mixed> $row */
    private function assertExisting(array $row, int $catalogId, string $hash): void
    {
        if ((int) $row['user_id'] !== $this->context->userId() || (int) $row['catalog_id'] !== $catalogId
            || !hash_equals((string) $row['params_sha256'], $hash)) {
            throw new DomainException('Chave de idempotência utilizada com outra operação.');
        }
    }

    /**
     * @param array<string,mixed> $row
     * @return array<mixed>
     */
    private static function result(array $row, string $status): array
    {
        return ['client_id' => (int) $row['client_id'], 'catalog_id' => (int) $row['catalog_id'],
            'entity_type' => (string) $row['entity_type'], 'intent_id' => (int) $row['id'], 'status' => $status];
    }
}
