<?php

declare(strict_types=1);

final class AdminAuditRepository
{
    /** @param array<string,mixed> $metadata */
    public static function record(?int $adminId, string $action, string $resourceType, string|int|null $resourceId = null, ?int $tenantId = null, array $metadata = []): void
    {
        try {
            self::recordStrict($adminId, $action, $resourceType, $resourceId, $tenantId, $metadata);
        } catch (Throwable $exception) {
            error_log('Falha ao gravar auditoria administrativa: ' . $exception->getMessage());
        }
    }

    /**
     * Variante obrigatória para ações sensíveis. Deve ser chamada dentro da
     * mesma transação da alteração: se a auditoria falhar, tudo sofre rollback.
     *
     * @param array<string,mixed> $metadata
     */
    public static function recordStrict(?int $adminId, string $action, string $resourceType, string|int|null $resourceId = null, ?int $tenantId = null, array $metadata = []): void
    {
        $metadata = AuditCatalog::safeMetadata($metadata);
        $category = AuditCatalog::categoryFor($action, $resourceType);
        $legalHold = Database::isPostgreSql() ? 'FALSE' : '0';
        $statement = Database::connection()->prepare(
            'INSERT INTO admin_audit_log (admin_user_id, action, resource_type, resource_id, tenant_id, event_category, request_id, execution_id, metadata_json, ip_hash, user_agent_hash, expires_at, legal_hold) '
            . 'VALUES (:admin_id, :action, :resource_type, :resource_id, :tenant_id, :event_category, :request_id, :execution_id, :metadata, :ip_hash, :user_agent_hash, :expires_at, ' . $legalHold . ')'
        );
        $statement->execute([
            'admin_id' => $adminId,
            'action' => substr($action, 0, 100),
            'resource_type' => substr($resourceType, 0, 64),
            'resource_id' => $resourceId === null ? null : substr((string) $resourceId, 0, 120),
            'tenant_id' => $tenantId,
            'event_category' => $category,
            'request_id' => AuditCatalog::requestId($metadata),
            'execution_id' => AuditCatalog::executionId($metadata),
            'metadata' => $metadata === [] ? null : json_encode($metadata, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
            'ip_hash' => Security::ipHash(),
            'user_agent_hash' => Security::userAgentHash(),
            'expires_at' => AuditCatalog::expiresAt($category, $action),
        ]);
    }

    /** @return list<array<string,mixed>> */
    public static function recent(int $limit = 50, ?int $tenantId = null): array
    {
        $limit = max(1, min(200, $limit));
        $where = $tenantId === null ? '' : 'WHERE admin_audit_log.tenant_id = :tenant_id ';
        $statement = Database::connection()->prepare(
            'SELECT admin_audit_log.*, admin_users.display_name AS admin_name '
            . 'FROM admin_audit_log LEFT JOIN admin_users ON admin_users.id = admin_audit_log.admin_user_id '
            . $where . 'ORDER BY admin_audit_log.created_at DESC, admin_audit_log.id DESC LIMIT ' . $limit
        );
        $statement->execute($tenantId === null ? [] : ['tenant_id' => $tenantId]);
        return $statement->fetchAll();
    }

    public static function claimIdempotency(int $adminId, string $action, string $key): bool
    {
        if (preg_match('/^[a-f0-9]{64}$/', $key) !== 1) {
            throw new LogicException('Chave de idempotência inválida.');
        }
        try {
            $statement = Database::connection()->prepare(
                'INSERT INTO admin_idempotency_keys (admin_user_id, action, idempotency_key) VALUES (:admin_id, :action, :idempotency_key)'
            );
            $statement->execute(['admin_id' => $adminId, 'action' => substr($action, 0, 100), 'idempotency_key' => $key]);
            return true;
        } catch (PDOException $exception) {
            if (Database::isUniqueViolation($exception)) {
                return false;
            }
            throw $exception;
        }
    }
}
