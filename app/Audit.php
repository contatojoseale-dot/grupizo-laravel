<?php

declare(strict_types=1);

final class Audit
{
    /** @param array<string,mixed> $context */
    public static function record(string $event, ?int $userId = null, array $context = []): void
    {
        try {
            self::recordStrict($event, $userId, $context);
        } catch (Throwable) {
            // Auditoria não pode revelar detalhes internos nem impedir a proteção principal.
            error_log('Falha ao gravar evento de segurança.');
        }
    }

    /**
     * Registra sem absorver falhas; use dentro da transação de operações sensíveis.
     * @param array<string,mixed> $context
     */
    public static function recordStrict(string $event, ?int $userId = null, array $context = []): void
    {
        $context = AuditCatalog::safeMetadata($context);
        $organizationId = self::organizationId($userId, $context);
        $category = AuditCatalog::categoryFor($event, (string) ($context['resource_type'] ?? ''));
        $legalHold = Database::isPostgreSql() ? 'FALSE' : '0';
        $statement = Database::connection()->prepare(
            'INSERT INTO security_audit_log (event_name, user_id, organization_id, event_category, request_id, execution_id, ip_hash, user_agent_hash, context_json, expires_at, legal_hold) '
            . 'VALUES (:event_name, :user_id, :organization_id, :event_category, :request_id, :execution_id, :ip_hash, :user_agent_hash, :context_json, :expires_at, ' . $legalHold . ')'
        );
        $statement->execute([
            'event_name' => $event,
            'user_id' => $userId,
            'organization_id' => $organizationId,
            'event_category' => $category,
            'request_id' => AuditCatalog::requestId($context),
            'execution_id' => AuditCatalog::executionId($context),
            'ip_hash' => Security::ipHash(),
            'user_agent_hash' => Security::userAgentHash(),
            'context_json' => $context === [] ? null : json_encode($context, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
            'expires_at' => AuditCatalog::expiresAt($category, $event),
        ]);
    }

    /** @param array<string,mixed> $context */
    private static function organizationId(?int $userId, array $context): ?int
    {
        foreach (['organization_id', 'tenant_id'] as $key) {
            $value = filter_var($context[$key] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            if ($value !== false) {
                return (int) $value;
            }
        }

        $pdo = Database::connection();
        $lookups = [
            'client_id' => 'SELECT organizations.id FROM clients INNER JOIN organizations ON organizations.owner_user_id = clients.user_id WHERE clients.id = :id LIMIT 1',
            'campaign_id' => 'SELECT organizations.id FROM campaigns INNER JOIN clients ON clients.id = campaigns.client_id INNER JOIN organizations ON organizations.owner_user_id = clients.user_id WHERE campaigns.id = :id LIMIT 1',
            'automation_id' => 'SELECT organizations.id FROM automations INNER JOIN clients ON clients.id = automations.client_id INNER JOIN organizations ON organizations.owner_user_id = clients.user_id WHERE automations.id = :id LIMIT 1',
            'whatsapp_account_id' => 'SELECT organizations.id FROM whatsapp_accounts INNER JOIN clients ON clients.id = whatsapp_accounts.client_id INNER JOIN organizations ON organizations.owner_user_id = clients.user_id WHERE whatsapp_accounts.id = :id LIMIT 1',
        ];
        foreach ($lookups as $key => $sql) {
            $id = filter_var($context[$key] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            if ($id === false) {
                continue;
            }
            $statement = $pdo->prepare($sql);
            $statement->execute(['id' => (int) $id]);
            $organizationId = $statement->fetchColumn();
            if ($organizationId !== false) {
                return (int) $organizationId;
            }
        }

        if ($userId !== null && $userId > 0) {
            $statement = $pdo->prepare(
                'SELECT id FROM organizations WHERE owner_user_id = :owner_id '
                . 'UNION ALL SELECT organization_id FROM organization_members WHERE user_id = :member_id ORDER BY 1 LIMIT 1'
            );
            $statement->execute(['owner_id' => $userId, 'member_id' => $userId]);
            $organizationId = $statement->fetchColumn();
            if ($organizationId !== false) {
                return (int) $organizationId;
            }
        }
        return null;
    }
}
