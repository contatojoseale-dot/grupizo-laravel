<?php

declare(strict_types=1);

namespace App\Domain\Mcp;

use App\Domain\Campaigns\CampaignRepository;
use App\Domain\Campaigns\CampaignWhatsAppAccountRepository;
use App\Domain\Security\AuditLogger;
use App\Domain\WhatsApp\WhatsAppConnector;
use App\Domain\Workers\WorkerRuntime;
use App\Support\LegacyConfig;
use App\Support\LegacyDb;
use Closure;
use DomainException;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;
use LogicException;
use PDO;
use Throwable;

/** Mensagem de texto para uma comunidade vinculada à campanha; um POST externo por aprovação. */
final class McpCommunityTextSendTools
{
    private Closure $sendText;
    private Closure $operationStatus;
    private Closure $connectionStatus;

    public function __construct(
        private McpTokenContext $context,
        ?Closure $sendText = null,
        ?Closure $operationStatus = null,
        ?Closure $connectionStatus = null
    ) {
        $this->sendText = $sendText ?? static fn (
            string $connectionId,
            string $jid,
            string $message,
            string $operationId
        ): ?array => app(WhatsAppConnector::class)->sendCommunityAnnouncement(
            $connectionId,
            $jid,
            $message,
            null,
            'text',
            null,
            $operationId
        );
        $this->operationStatus = $operationStatus ?? static fn (string $connectionId, string $operationId): ?array =>
            app(WhatsAppConnector::class)->directSendOperationStatus($connectionId, $operationId);
        $this->connectionStatus = $connectionStatus ?? static fn (string $connectionId): ?array =>
            app(WhatsAppConnector::class)->connectionStatus($connectionId);
    }

    /** @return array<string,mixed> */
    public function prepare(
        int $clientId,
        int $campaignId,
        int $communityInstanceId,
        int $whatsappAccountId,
        string $connectionId,
        string $message,
        string $idempotencyKey
    ): array {
        $connectionId = trim($connectionId);
        $message = self::validateMessage($message);
        $target = $this->target($clientId, $campaignId, $communityInstanceId, $whatsappAccountId, $connectionId);
        $params = self::parameters($target, $message);
        $prepared = app(McpApprovals::class)->prepare(
            $this->context,
            $clientId,
            McpScopes::SEND_COMMUNITY_TEXT,
            'grupizo_community_text_send',
            $params,
            ['action_key' => 'community_text_send',
                'resource' => 'Campanha #' . $campaignId . ' · ' . $target['community_name'] . ' · ' . $target['account_name'],
                'message' => $message],
            $idempotencyKey
        );
        return [...$prepared, 'campaign_id' => $campaignId, 'community_instance_id' => $communityInstanceId,
            'whatsapp_account_id' => $whatsappAccountId, 'connection_id' => $connectionId];
    }

    /** @return array<string,mixed> */
    public function send(
        int $clientId,
        int $campaignId,
        int $communityInstanceId,
        int $whatsappAccountId,
        string $connectionId,
        string $message,
        string $approvalId
    ): array {
        $connectionId = trim($connectionId);
        $message = self::validateMessage($message);
        $row = self::byApproval($approvalId);
        if (is_array($row)) {
            $params = ['campaignId' => $campaignId, 'communityInstanceId' => $communityInstanceId,
                'whatsappAccountId' => $whatsappAccountId, 'connectionId' => $connectionId,
                'communityJid' => (string) $row['community_jid'], 'message' => $message];
            $this->assertOwned($row, $clientId, self::hash($params));
        } else {
            $target = $this->target($clientId, $campaignId, $communityInstanceId, $whatsappAccountId, $connectionId);
            $params = self::parameters($target, $message);
            $pdo = LegacyDb::connection();
            LegacyDb::begin();
            try {
                app(McpApprovals::class)->consume(
                    $this->context,
                    $approvalId,
                    $clientId,
                    McpScopes::SEND_COMMUNITY_TEXT,
                    'grupizo_community_text_send',
                    $params
                );
                $again = $this->target($clientId, $campaignId, $communityInstanceId, $whatsappAccountId, $connectionId);
                if ($again['community_jid'] !== $target['community_jid']) {
                    throw new DomainException('O destino mudou antes da criação da operação.');
                }
                $insert = $pdo->prepare('INSERT INTO mcp_community_text_sends '
                    . '(approval_id,authorization_id,user_id,client_id,campaign_id,community_instance_id,whatsapp_account_id,'
                    . 'connection_id,community_jid,message_text,params_sha256,operation_id) '
                    . 'VALUES (:approval_id,:authorization_id,:user_id,:client_id,:campaign_id,:community_instance_id,'
                    . ':whatsapp_account_id,:connection_id,:community_jid,:message_text,:params_sha256,:operation_id)');
                $insert->execute(['approval_id' => $approvalId, 'authorization_id' => $this->context->authorizationId(),
                    'user_id' => $this->context->userId(), 'client_id' => $clientId, 'campaign_id' => $campaignId,
                    'community_instance_id' => $communityInstanceId, 'whatsapp_account_id' => $whatsappAccountId,
                    'connection_id' => $connectionId, 'community_jid' => $target['community_jid'],
                    'message_text' => $message, 'params_sha256' => self::hash($params),
                    'operation_id' => 'mcp-community-text-' . $approvalId]);
                app(AuditLogger::class)->recordStrict('mcp_community_text_send_requested', $this->context->userId(), [
                    'client_id' => $clientId, 'resource_type' => 'community', 'resource_id' => $communityInstanceId,
                    'mcp_tool' => 'grupizo_community_text_send', 'mcp_grant_id' => $this->context->authorizationId(),
                    'mcp_app_hash' => hash('sha256', $this->context->oauthClientId()),
                    'mcp_approval_hash' => hash('sha256', $approvalId),
                ]);
                LegacyDb::commit();
            } catch (Throwable $error) {
                if ($pdo->inTransaction()) {
                    LegacyDb::rollBack();
                }
                throw $error;
            }
        }
        app(WorkerRuntime::class)->signal('mcp-write', $approvalId);
        return self::result(self::byApproval($approvalId));
    }

    /**
     * The CLI worker is the only dispatcher; status requests only reconcile by GET.
     * @return array<mixed>
     */
    public static function processOne(
        string $approvalId,
        ?Closure $sendText = null,
        ?Closure $operationStatus = null,
        ?Closure $connectionStatus = null
    ): array {
        if (PHP_SAPI !== 'cli') {
            throw new LogicException('Operações externas exigem o worker MCP.');
        }
        $row = self::byApproval($approvalId);
        if (!is_array($row)) {
            throw new DomainException('Operação de mensagem não encontrada.');
        }
        $pdo = LegacyDb::connection();
        $grant = $pdo->prepare('SELECT oauth_client_id FROM mcp_authorizations WHERE id = :id');
        $grant->execute(['id' => $row['authorization_id']]);
        $clientId = $grant->fetchColumn();
        $context = new McpTokenContext(
            (int) $row['user_id'],
            (int) $row['authorization_id'],
            new McpAuthorizationRepository($pdo),
            null,
            is_string($clientId) ? $clientId : ''
        );
        $tools = new self($context, $sendText, $operationStatus, $connectionStatus);
        if ($row['status'] === 'queued') {
            if (!self::dispatchEnabled()) {
                return self::result($row);
            }
            try {
                $context->requireClient((int) $row['client_id'], McpScopes::SEND_COMMUNITY_TEXT);
            } catch (DomainException) {
                LegacyDb::begin();
                try {
                    $pdo->prepare("UPDATE mcp_community_text_sends SET status = 'rejected', updated_at = CURRENT_TIMESTAMP "
                        . "WHERE approval_id = :id AND status = 'queued'")->execute(['id' => $approvalId]);
                    app(AuditLogger::class)->recordStrict('mcp_community_text_send_rejected', (int) $row['user_id'], [
                        'client_id' => (int) $row['client_id'], 'resource_type' => 'community',
                        'resource_id' => (int) $row['community_instance_id'],
                        'mcp_tool' => 'grupizo_community_text_send',
                        'mcp_grant_id' => (int) $row['authorization_id'],
                        'mcp_approval_hash' => hash('sha256', $approvalId),
                    ]);
                    LegacyDb::commit();
                } catch (Throwable $persistError) {
                    if ($pdo->inTransaction()) {
                        LegacyDb::rollBack();
                    }
                    throw $persistError;
                }
                return self::result(self::byApproval($approvalId));
            }
        }
        return $tools->advance($approvalId, $row['status'] === 'queued', true);
    }

    /** @return list<string> */
    public static function pending(int $limit = 20, bool $reconcile = true): array
    {
        $limit = max(1, min(100, $limit));
        $dispatchEnabled = self::dispatchEnabled();
        if (!$dispatchEnabled && !$reconcile) {
            return [];
        }
        $query = LegacyDb::connection()->prepare("SELECT approval_id FROM mcp_community_text_sends "
            . ($dispatchEnabled
                ? ($reconcile ? "WHERE status IN ('queued','dispatching','uncertain') " : "WHERE status = 'queued' ")
                : "WHERE status IN ('dispatching','uncertain') ")
            . "ORDER BY CASE WHEN status = 'queued' THEN 0 ELSE 1 END, created_at ASC LIMIT :limit");
        $query->bindValue('limit', $limit, PDO::PARAM_INT);
        $query->execute();
        return array_map('strval', $query->fetchAll(PDO::FETCH_COLUMN));
    }

    private static function dispatchEnabled(): bool
    {
        return LegacyConfig::bool('MCP_WRITE_COMMUNITY_TEXT_SEND_ENABLED', false)
            && LegacyConfig::bool('MCP_WRITE_APPROVALS_ENABLED', false);
    }

    /**
     * Consulta o ledger somente por GET; nunca executa um novo POST externo.
     * @return array<mixed>
     */
    public function sendStatus(int $clientId, string $approvalId): array
    {
        $this->context->requireClient($clientId, McpScopes::SEND_COMMUNITY_TEXT);
        $row = self::byApproval($approvalId);
        if (!is_array($row) || (int) $row['client_id'] !== $clientId
            || (int) $row['authorization_id'] !== $this->context->authorizationId()
            || (int) $row['user_id'] !== $this->context->userId()) {
            throw new DomainException('Operação de mensagem não encontrada.');
        }
        return $this->advance($approvalId, false);
    }

    /** @return array<string,mixed> */
    private function advance(string $approvalId, bool $mayDispatch, bool $worker = false): array
    {
        $row = self::byApproval($approvalId);
        if (!is_array($row)) {
            throw new DomainException('Operação de mensagem não encontrada.');
        }
        // A revoked grant blocks queued dispatch; a worker may still reconcile an already attempted send by GET.
        if (!$worker || $row['status'] === 'queued') {
            $this->context->requireClient((int) $row['client_id'], McpScopes::SEND_COMMUNITY_TEXT);
        }
        if ($row['status'] === 'sent' || $row['status'] === 'rejected') {
            return self::result($row);
        }
        $pdo = LegacyDb::connection();
        if ($row['status'] === 'queued' && $mayDispatch) {
            try {
                $current = $this->target(
                    (int) $row['client_id'],
                    (int) $row['campaign_id'],
                    (int) $row['community_instance_id'],
                    (int) $row['whatsapp_account_id'],
                    (string) $row['connection_id']
                );
                if ($current['community_jid'] !== (string) $row['community_jid']) {
                    throw new DomainException('O destino mudou.');
                }
            } catch (DomainException $error) {
                $pdo->prepare("UPDATE mcp_community_text_sends SET status = 'rejected', updated_at = CURRENT_TIMESTAMP "
                    . "WHERE approval_id = :id AND status = 'queued'")->execute(['id' => $approvalId]);
                $row = self::byApproval($approvalId);
                return self::result($row);
            }
            $live = ($this->connectionStatus)((string) $row['connection_id']);
            if (!is_array($live) || ($live['status'] ?? null) !== 'connected') {
                return self::result($row, 'waiting_for_connection');
            }
            $claim = $pdo->prepare("UPDATE mcp_community_text_sends SET status = 'dispatching', "
                . "updated_at = CURRENT_TIMESTAMP WHERE approval_id = :id AND status = 'queued'");
            $claim->execute(['id' => $approvalId]);
            if ($claim->rowCount() === 1) {
                $remote = null;
                try {
                    $remote = ($this->sendText)(
                        (string) $row['connection_id'],
                        (string) $row['community_jid'],
                        (string) $row['message_text'],
                        (string) $row['operation_id']
                    );
                } catch (Throwable $error) {
                    Log::warning('MCP community text result uncertain: ' . $error::class);
                }
                if (self::sentMessageId($remote) !== '') {
                    return $this->confirmSent($row, self::sentMessageId($remote));
                }
            }
            $row = self::byApproval($approvalId);
        }
        if (is_array($row) && in_array((string) $row['status'], ['dispatching', 'uncertain'], true)) {
            $remote = null;
            try {
                $remote = ($this->operationStatus)((string) $row['connection_id'], (string) $row['operation_id']);
            } catch (Throwable $error) {
                Log::warning('MCP community text lookup uncertain: ' . $error::class);
            }
            if (self::sentMessageId($remote) !== '') {
                return $this->confirmSent($row, self::sentMessageId($remote));
            }
            $pdo->prepare("UPDATE mcp_community_text_sends SET status = 'uncertain', "
                . "updated_at = CURRENT_TIMESTAMP WHERE approval_id = :id AND status = 'dispatching'")
                ->execute(['id' => $approvalId]);
            return self::result($row, 'pending_confirmation');
        }
        return self::result($row);
    }

    /**
     * @param array<string,mixed> $row
     * @return array<mixed>
     */
    private function confirmSent(array $row, string $messageId): array
    {
        $pdo = LegacyDb::connection();
        LegacyDb::begin();
        try {
            $lock = $pdo->prepare('SELECT status,provider_message_id FROM mcp_community_text_sends WHERE approval_id = :id'
                . (LegacyDb::supportsForUpdate() ? ' FOR UPDATE' : ''));
            $lock->execute(['id' => $row['approval_id']]);
            $current = $lock->fetch();
            if (!is_array($current)) {
                throw new DomainException('Operação de mensagem não encontrada.');
            }
            if ($current['status'] === 'sent') {
                if (!hash_equals((string) $current['provider_message_id'], $messageId)) {
                    throw new DomainException('Confirmação divergente do WhatsApp.');
                }
                LegacyDb::commit();
                return self::result(self::byApproval((string) $row['approval_id']));
            }
            if (!in_array((string) $current['status'], ['dispatching', 'uncertain'], true)) {
                throw new DomainException('Mensagem não aguarda confirmação.');
            }
            $pdo->prepare("UPDATE mcp_community_text_sends SET status = 'sent', provider_message_id = :message_id, "
                . "updated_at = CURRENT_TIMESTAMP WHERE approval_id = :id AND status IN ('dispatching','uncertain')")
                ->execute(['message_id' => $messageId, 'id' => $row['approval_id']]);
            app(AuditLogger::class)->recordStrict('mcp_community_text_send_confirmed', $this->context->userId(), [
                'client_id' => (int) $row['client_id'], 'resource_type' => 'community',
                'resource_id' => (int) $row['community_instance_id'], 'mcp_tool' => 'grupizo_community_text_send',
                'mcp_grant_id' => $this->context->authorizationId(),
                'mcp_app_hash' => hash('sha256', $this->context->oauthClientId()),
                'mcp_approval_hash' => hash('sha256', (string) $row['approval_id']),
                'provider_message_hash' => hash('sha256', $messageId),
            ]);
            LegacyDb::commit();
        } catch (Throwable $error) {
            if ($pdo->inTransaction()) {
                LegacyDb::rollBack();
            }
            throw $error;
        }
        return self::result(self::byApproval((string) $row['approval_id']));
    }

    /** @return array<string,mixed> */
    private function target(int $clientId, int $campaignId, int $instanceId, int $accountId, string $connectionId): array
    {
        $this->context->requireClient($clientId, McpScopes::SEND_COMMUNITY_TEXT);
        $campaign = app(CampaignRepository::class)->forUser($campaignId, $this->context->userId());
        if (!is_array($campaign) || (int) $campaign['client_id'] !== $clientId
            || (string) $campaign['status'] !== 'active') {
            throw new DomainException('Campanha não autorizada.');
        }
        $instances = app(CampaignRepository::class)->activeCommunityInstancesForBroadcast(
            $campaignId,
            $this->context->userId(),
            [$instanceId]
        );
        if (count($instances) !== 1 || (int) $instances[0]['id'] !== $instanceId) {
            throw new DomainException('Comunidade não vinculada à campanha.');
        }
        $account = null;
        foreach (app(CampaignWhatsAppAccountRepository::class)->allForCampaign($campaignId, $this->context->userId()) as $candidate) {
            if ((int) $candidate['whatsapp_account_id'] === $accountId
                && trim((string) $candidate['connection_id']) === $connectionId
                && (string) $candidate['provisioning_status'] === 'active'
                && (string) $candidate['connection_status'] === 'connected'
                && (int) $candidate['execution_weight'] > 0) {
                $account = $candidate;
            }
        }
        if (!is_array($account)) {
            throw new DomainException('Número não está ativo nesta campanha.');
        }
        $catalog = LegacyDb::connection()->prepare('SELECT id FROM whatsapp_group_catalog '
            . 'WHERE whatsapp_account_id = :account_id AND group_jid = :jid AND entity_type = :entity_type '
            . 'AND availability_status = :available LIMIT 1');
        $catalog->execute(['account_id' => $accountId, 'jid' => $instances[0]['community_jid'],
            'entity_type' => 'community', 'available' => 'active']);
        if ($catalog->fetchColumn() === false) {
            throw new DomainException('Número não possui esta comunidade ativa no catálogo.');
        }
        return ['campaign_id' => $campaignId, 'community_instance_id' => $instanceId,
            'whatsapp_account_id' => $accountId, 'connection_id' => $connectionId,
            'community_jid' => (string) $instances[0]['community_jid'],
            'community_name' => (string) $instances[0]['community_name'],
            'account_name' => (string) $account['display_name']];
    }

    private static function validateMessage(string $message): string
    {
        $message = trim($message);
        if ($message === '' || mb_strlen($message) > 4000
            || preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', $message) === 1) {
            throw new InvalidArgumentException('Mensagem de texto inválida ou acima de 4.000 caracteres.');
        }
        return $message;
    }

    /**
     * @param array<string,mixed> $target
     * @return array<mixed>
     */
    private static function parameters(array $target, string $message): array
    {
        return ['campaignId' => $target['campaign_id'], 'communityInstanceId' => $target['community_instance_id'],
            'whatsappAccountId' => $target['whatsapp_account_id'], 'connectionId' => $target['connection_id'],
            'communityJid' => $target['community_jid'], 'message' => $message];
    }

    /** @param array<string,mixed> $params */
    private static function hash(array $params): string
    {
        return hash('sha256', json_encode($params, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
    }

    /** @param array<string,mixed> $row */
    private function assertOwned(array $row, int $clientId, string $hash): void
    {
        $this->context->requireClient($clientId, McpScopes::SEND_COMMUNITY_TEXT);
        if ((int) $row['authorization_id'] !== $this->context->authorizationId()
            || (int) $row['user_id'] !== $this->context->userId() || (int) $row['client_id'] !== $clientId
            || !hash_equals((string) $row['params_sha256'], $hash)) {
            throw new DomainException('Operação de mensagem divergente.');
        }
    }

    /** @return array<string,mixed>|false */
    private static function byApproval(string $approvalId): array|false
    {
        if (preg_match('/^[a-f0-9]{48}$/D', $approvalId) !== 1) {
            throw new InvalidArgumentException('Aprovação inválida.');
        }
        $query = LegacyDb::connection()->prepare('SELECT * FROM mcp_community_text_sends WHERE approval_id = :id');
        $query->execute(['id' => $approvalId]);
        return $query->fetch();
    }

    /**
     * @param array<string,mixed>|false $row
     * @return array<mixed>
     */
    private static function result(array|false $row, ?string $status = null): array
    {
        if (!is_array($row)) {
            throw new DomainException('Operação de mensagem não encontrada.');
        }
        return ['client_id' => (int) $row['client_id'], 'campaign_id' => (int) $row['campaign_id'],
            'community_instance_id' => (int) $row['community_instance_id'],
            'whatsapp_account_id' => (int) $row['whatsapp_account_id'],
            'operation_id' => (string) $row['operation_id'], 'status' => $status ?? (string) $row['status'],
            'provider_message_id' => $row['provider_message_id'] ?: null];
    }

    /** @param array<string,mixed>|null $remote */
    private static function sentMessageId(?array $remote): string
    {
        $id = is_array($remote) && ($remote['status'] ?? null) === 'sent' ? ($remote['messageId'] ?? null) : null;
        return is_string($id) && $id !== '' ? $id : '';
    }
}
