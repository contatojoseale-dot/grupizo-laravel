<?php

declare(strict_types=1);

/** Shared fencing for panel and MCP configuration of one connector session. */
final class WelcomeConfigurationGate
{
    public static function normalize(array $rules): array
    {
        return array_map(static function (array $rule): array {
            $private = $rule['sendPrivate'] === true;
            $full = $rule['sendOnFull'] === true;
            return ['campaignId' => (int)$rule['campaignId'],
                'privateMessage' => $private ? trim($rule['privateMessage']) : '',
                'fullMessage' => $full ? trim($rule['fullMessage']) : '',
                'privateImagePath' => $private ? $rule['privateImagePath'] : null,
                'fullImagePath' => $full ? $rule['fullImagePath'] : null,
                'sendPrivate' => $private,'sendOnFull' => $full,
                'disableFullReplies' => $full && $rule['disableFullReplies'] === true,
                'capacity' => (int)$rule['capacity'],'communityIds' => array_values($rule['communityIds'])];
        }, $rules);
    }

    public static function canonical(array $value): array
    {
        if (!array_is_list($value)) {
            ksort($value);
        }
        foreach ($value as $key => $item) {
            if (is_array($item)) {
                $value[$key] = self::canonical($item);
            }
        }
        return $value;
    }

    public static function fingerprint(array $rules): string
    {
        return hash('sha256', json_encode(
            self::canonical(self::normalize($rules)),
            JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
        ));
    }

    /** Allocated before transport: late panel requests cannot overwrite a newer MCP revision. */
    public static function reserve(string $connectionId, array $rules, ?string $approvalId = null, ?string $configurationOperationId = null): int
    {
        $pdo = Database::connection();
        if ($pdo->inTransaction()) {
            throw new LogicException('Não reserve transporte dentro de uma transação de negócio.');
        }
        $pdo->beginTransaction();
        try {
            self::lockConnection($pdo, $connectionId);
            CampaignWhatsAppAccountRepository::assertWelcomeConfigurationAvailable($pdo, $connectionId, $approvalId, null, $configurationOperationId);
            if ($configurationOperationId !== null) {
                $global = CampaignCommunityConfigurationWorkflow::row($configurationOperationId);
                if (!is_array($global) || $global['connection_id'] !== $connectionId || $global['status'] !== 'welcome_dispatching'
                    || $global['connector_revision'] !== null || !CampaignCommunityConfigurationWorkflow::authorized($global)
                    || CampaignCommunityConfigurationWorkflow::hash($rules) !== CampaignCommunityConfigurationWorkflow::hash(json_decode($global['welcome_rules_json'], true, 32, JSON_THROW_ON_ERROR))) {
                    throw new DomainException('Intenção global de boas-vindas inválida.');
                }
            }
            $hash = self::fingerprint($rules);
            if (!hash_equals($hash, self::fingerprint(CampaignRepository::welcomeAutomationsForConnection($connectionId)))) {
                throw new DomainException('Configuração de boas-vindas desatualizada. Consulte novamente.');
            }
            if ($approvalId !== null) {
                $q = $pdo->prepare('SELECT * FROM mcp_welcome_updates WHERE approval_id=?');
                $q->execute([$approvalId]);
                $row = $q->fetch();
                // Another worker may already have inspected an empty connector result and
                // marked the claim uncertain. Only the original queued->dispatching winner
                // calls this method; its first transport remains allowed with a null revision.
                // Restarted workers never dispatch an uncertain claim, and the connection
                // lock plus revision check still fences repeated transport reservations.
                if (!is_array($row) || $row['connection_id'] !== $connectionId || !in_array($row['status'], ['dispatching','uncertain'], true)
                    || $row['connector_revision'] !== null) {
                    throw new DomainException('Intenção de transporte inválida.');
                }
                $context = new McpTokenContext((int)$row['user_id'], (int)$row['authorization_id'], new McpAuthorizationRepository($pdo));
                $context->requireClient((int)$row['client_id'], McpScopes::CONFIGURE_WELCOME);
                $context->requireClient((int)$row['client_id'], (string)$row['scope']);
            }
            $insert = match (Database::driver()) {
                'mysql' => 'INSERT IGNORE INTO welcome_connection_revisions (connection_id,revision,configuration_hash) VALUES (?,0,?)',
                'pgsql' => 'INSERT INTO welcome_connection_revisions (connection_id,revision,configuration_hash) VALUES (?,0,?) ON CONFLICT (connection_id) DO NOTHING',
                default => 'INSERT OR IGNORE INTO welcome_connection_revisions (connection_id,revision,configuration_hash) VALUES (?,0,?)',
            };
            $pdo->prepare($insert)->execute([$connectionId,$hash]);
            $pdo->prepare('UPDATE welcome_connection_revisions SET revision=revision+1,configuration_hash=?,mcp_approval_id=? WHERE connection_id=?')
                ->execute([$hash,$approvalId,$connectionId]);
            // Compatibility with legacy SQLite unit fixtures which predate this column.
            if ($configurationOperationId !== null || !Database::isSqlite()
                || in_array('community_configuration_id', array_column($pdo->query('PRAGMA table_info(welcome_connection_revisions)')->fetchAll(), 'name'), true)) {
                $pdo->prepare('UPDATE welcome_connection_revisions SET community_configuration_id=? WHERE connection_id=?')->execute([$configurationOperationId,$connectionId]);
            }
            $q = $pdo->prepare('SELECT revision FROM welcome_connection_revisions WHERE connection_id=?');
            $q->execute([$connectionId]);
            $revision = (int)$q->fetchColumn();
            if ($approvalId !== null) {
                $pdo->prepare('UPDATE mcp_welcome_updates SET connector_revision=? WHERE approval_id=?')->execute([$revision,$approvalId]);
            }
            if ($configurationOperationId !== null) {
                $pdo->prepare('UPDATE campaign_community_configurations SET connector_revision=? WHERE operation_id=?')->execute([$revision,$configurationOperationId]);
            }
            $pdo->commit();
            return $revision;
        } catch (Throwable $error) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            } throw $error;
        }
    }

    public static function lockConnection(PDO $pdo, string $connectionId): void
    {
        $q = $pdo->prepare('SELECT id FROM whatsapp_accounts WHERE connection_id=?'.(Database::supportsForUpdate() ? ' FOR UPDATE' : ''));
        $q->execute([$connectionId]);
        if ($q->fetchColumn() === false) {
            throw new DomainException('Conexão de boas-vindas não encontrada.');
        }
    }

    /** Internal HMAC endpoint only: no configuration is changed by this check. */
    public static function dispatchAllowed(string $connectionId, string $revision, ?string $hash): bool
    {
        if (preg_match('/^[1-9][0-9]{0,14}$/D', $revision) !== 1 || !is_string($hash)
            || preg_match('/^[a-f0-9]{64}$/D', $hash) !== 1) {
            return false;
        }
        $pdo = Database::connection();
        $q = $pdo->prepare('SELECT * FROM welcome_connection_revisions WHERE connection_id=?');
        $q->execute([$connectionId]);
        $row = $q->fetch();
        if (!is_array($row) || (string)$row['revision'] !== $revision || !hash_equals($row['configuration_hash'], $hash)) {
            return false;
        }
        if (($row['community_configuration_id'] ?? null) !== null) {
            $global = CampaignCommunityConfigurationWorkflow::row($row['community_configuration_id']);
            return is_array($global) && in_array($global['status'], ['welcome_dispatching','welcome_uncertain'], true)
                && $global['active_connection_id'] === $connectionId && (string)$global['connector_revision'] === $revision
                && CampaignCommunityConfigurationWorkflow::authorized($global);
        }
        if ($row['mcp_approval_id'] === null) {
            return true;
        }
        require_once APP_ROOT.'/app/Mcp/bootstrap.php';
        $q = $pdo->prepare('SELECT * FROM mcp_welcome_updates WHERE approval_id=?');
        $q->execute([$row['mcp_approval_id']]);
        $request = $q->fetch();
        if (!is_array($request) || !in_array($request['status'], ['dispatching','uncertain'], true)
            || $request['active_connection_id'] !== $connectionId || (string)$request['connector_revision'] !== $revision) {
            return false;
        }
        try {
            $context = new McpTokenContext((int)$request['user_id'], (int)$request['authorization_id'], new McpAuthorizationRepository($pdo));
            $context->requireClient((int)$request['client_id'], McpScopes::CONFIGURE_WELCOME);
            $context->requireClient((int)$request['client_id'], (string)$request['scope']);
            return true;
        } catch (DomainException) {
            return false;
        }
    }
}
