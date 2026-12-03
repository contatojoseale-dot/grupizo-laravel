<?php

declare(strict_types=1);

namespace App\Domain\Campaigns;

use App\Domain\Campaigns\Support\McpCampaignGate;
use App\Domain\WhatsApp\Contracts\WelcomeConfigurationGateInterface;
use App\Support\LegacyDb;
use DomainException;
use LogicException;
use PDO;
use Throwable;

/** Shared fencing for panel and MCP configuration of one connector session. */
final class WelcomeConfigurationGate implements WelcomeConfigurationGateInterface
{
    /**
     * Reserva a revisão e monta o corpo que o conector recebe (antes dentro de
     * WhatsAppConnector::configureWelcomeAutomations).
     *
     * @param list<array<string, mixed>> $automations
     * @return array{automations: list<array<string, mixed>>, configurationRevision: int, configurationHash: string}
     */
    public function prepareConnectorPayload(
        string $connectionId,
        array $automations,
        ?string $mcpApprovalId = null,
        ?string $configurationOperationId = null,
    ): array {
        $revision = $this->reserve($connectionId, $automations, $mcpApprovalId, $configurationOperationId);

        return [
            'automations' => array_values($this->normalize($automations)),
            'configurationRevision' => $revision,
            'configurationHash' => $this->fingerprint($automations),
        ];
    }
    /**
     * @param array<mixed> $rules
     * @return array<mixed>
     */
    public function normalize(array $rules): array
    {
        return array_map(function (array $rule): array {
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

    /**
     * @param array<mixed> $value
     * @return array<mixed>
     */
    public function canonical(array $value): array
    {
        if (!array_is_list($value)) {
            ksort($value);
        }
        foreach ($value as $key => $item) {
            if (is_array($item)) {
                $value[$key] = $this->canonical($item);
            }
        }
        return $value;
    }

    /** @param array<mixed> $rules */
    public function fingerprint(array $rules): string
    {
        $normalized = array_map(static function (array $rule): array {
            foreach (['privateImagePath', 'fullImagePath'] as $field) {
                if (is_string($rule[$field] ?? null) && $rule[$field] !== '') {
                    $rule[$field] = basename($rule[$field]);
                }
            }

            return $rule;
        }, $this->normalize($rules));

        return hash('sha256', json_encode(
            $this->canonical($normalized),
            JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
        ));
    }

    /**
     * Allocated before transport: late panel requests cannot overwrite a newer MCP revision.
     * @param array<mixed> $rules
     */
    public function reserve(string $connectionId, array $rules, ?string $approvalId = null, ?string $configurationOperationId = null): int
    {
        $pdo = LegacyDb::connection();
        if ($pdo->inTransaction()) {
            throw new LogicException('Não reserve transporte dentro de uma transação de negócio.');
        }
        LegacyDb::begin();
        try {
            $this->lockConnection($pdo, $connectionId);
            app(CampaignWhatsAppAccountRepository::class)->assertWelcomeConfigurationAvailable($pdo, $connectionId, $approvalId, null, $configurationOperationId);
            if ($configurationOperationId !== null) {
                $global = app(CampaignCommunityConfigurationWorkflow::class)->row($configurationOperationId);
                if (!is_array($global) || $global['connection_id'] !== $connectionId || $global['status'] !== 'welcome_dispatching'
                    || $global['connector_revision'] !== null || !app(CampaignCommunityConfigurationWorkflow::class)->authorized($global)
                    || app(CampaignCommunityConfigurationWorkflow::class)->hash($rules) !== app(CampaignCommunityConfigurationWorkflow::class)->hash(json_decode($global['welcome_rules_json'], true, 32, JSON_THROW_ON_ERROR))) {
                    throw new DomainException('Intenção global de boas-vindas inválida.');
                }
            }
            $hash = $this->fingerprint($rules);
            if (!hash_equals($hash, $this->fingerprint(app(CampaignRepository::class)->welcomeAutomationsForConnection($connectionId)))) {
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
                app(McpCampaignGate::class)->requireClient((int)$row['user_id'], (int)$row['authorization_id'], (int)$row['client_id'], McpCampaignGate::SCOPE_CONFIGURE_WELCOME);
                app(McpCampaignGate::class)->requireClient((int)$row['user_id'], (int)$row['authorization_id'], (int)$row['client_id'], (string)$row['scope']);
            }
            $insert = match (LegacyDb::driver()) {
                'pgsql' => 'INSERT INTO welcome_connection_revisions (connection_id,revision,configuration_hash) VALUES (?,0,?) ON CONFLICT (connection_id) DO NOTHING',
                default => 'INSERT OR IGNORE INTO welcome_connection_revisions (connection_id,revision,configuration_hash) VALUES (?,0,?)',
            };
            $pdo->prepare($insert)->execute([$connectionId,$hash]);
            $pdo->prepare('UPDATE welcome_connection_revisions SET revision=revision+1,configuration_hash=?,mcp_approval_id=? WHERE connection_id=?')
                ->execute([$hash,$approvalId,$connectionId]);
            // Compatibility with legacy SQLite unit fixtures which predate this column.
            if ($configurationOperationId !== null || !LegacyDb::isSqlite()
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
            LegacyDb::commit();
            return $revision;
        } catch (Throwable $error) {
            if ($pdo->inTransaction()) {
                LegacyDb::rollBack();
            } throw $error;
        }
    }

    public function lockConnection(PDO $pdo, string $connectionId): void
    {
        $q = $pdo->prepare('SELECT id FROM whatsapp_accounts WHERE connection_id=?'.(LegacyDb::supportsForUpdate() ? ' FOR UPDATE' : ''));
        $q->execute([$connectionId]);
        if ($q->fetchColumn() === false) {
            throw new DomainException('Conexão de boas-vindas não encontrada.');
        }
    }

    /** Internal HMAC endpoint only: no configuration is changed by this check. */
    public function dispatchAllowed(string $connectionId, string $revision, ?string $hash): bool
    {
        if (preg_match('/^[1-9][0-9]{0,14}$/D', $revision) !== 1 || !is_string($hash)
            || preg_match('/^[a-f0-9]{64}$/D', $hash) !== 1) {
            return false;
        }
        $pdo = LegacyDb::connection();
        $q = $pdo->prepare('SELECT * FROM welcome_connection_revisions WHERE connection_id=?');
        $q->execute([$connectionId]);
        $row = $q->fetch();
        if (!is_array($row) || (string)$row['revision'] !== $revision || !hash_equals($row['configuration_hash'], $hash)) {
            return false;
        }
        if (($row['community_configuration_id'] ?? null) !== null) {
            $global = app(CampaignCommunityConfigurationWorkflow::class)->row($row['community_configuration_id']);
            return is_array($global) && in_array($global['status'], ['welcome_dispatching','welcome_uncertain'], true)
                && $global['active_connection_id'] === $connectionId && (string)$global['connector_revision'] === $revision
                && app(CampaignCommunityConfigurationWorkflow::class)->authorized($global);
        }
        if ($row['mcp_approval_id'] === null) {
            return true;
        }

        $q = $pdo->prepare('SELECT * FROM mcp_welcome_updates WHERE approval_id=?');
        $q->execute([$row['mcp_approval_id']]);
        $request = $q->fetch();
        if (!is_array($request) || !in_array($request['status'], ['dispatching','uncertain'], true)
            || $request['active_connection_id'] !== $connectionId || (string)$request['connector_revision'] !== $revision) {
            return false;
        }
        try {
            app(McpCampaignGate::class)->requireClient((int)$request['user_id'], (int)$request['authorization_id'], (int)$request['client_id'], McpCampaignGate::SCOPE_CONFIGURE_WELCOME);
            app(McpCampaignGate::class)->requireClient((int)$request['user_id'], (int)$request['authorization_id'], (int)$request['client_id'], (string)$request['scope']);
            return true;
        } catch (DomainException) {
            return false;
        }
    }
}
