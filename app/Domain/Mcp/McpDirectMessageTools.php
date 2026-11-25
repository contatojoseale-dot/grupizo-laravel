<?php

declare(strict_types=1);

namespace App\Domain\Mcp;

use App\Domain\Blacklist\BlacklistRepository;
use App\Domain\Campaigns\CampaignRepository;
use App\Domain\Contacts\ContactRepository;
use App\Domain\Groups\GroupRepository;
use App\Domain\Security\AuditLogger;
use App\Domain\WhatsApp\WhatsAppAccountRepository;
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

/** Mensagens individuais para grupo comum ou contato, usando o ledger direto do conector. */
final class McpDirectMessageTools
{
    private Closure $sendGroup;
    private Closure $sendContact;
    private Closure $operationStatus;
    private Closure $connectionStatus;

    public function __construct(
        private McpTokenContext $context,
        ?Closure $sendGroup = null,
        ?Closure $sendContact = null,
        ?Closure $operationStatus = null,
        ?Closure $connectionStatus = null
    ) {
        $this->sendGroup = $sendGroup ?? static fn (
            string $connection,
            string $jid,
            string $message,
            string $operation
        ): ?array => app(WhatsAppConnector::class)->sendGroupMessage(
            $connection,
            $jid,
            $message,
            null,
            'text',
            null,
            $operation
        );
        $this->sendContact = $sendContact ?? static fn (
            string $connection,
            string $phone,
            string $message,
            string $operation
        ): ?array => app(WhatsAppConnector::class)->sendDirectMessage(
            $connection,
            $phone,
            $message,
            '',
            'text',
            null,
            $operation
        );
        $this->operationStatus = $operationStatus ?? static fn (string $connection, string $operation): ?array =>
            app(WhatsAppConnector::class)->directSendOperationStatus($connection, $operation);
        $this->connectionStatus = $connectionStatus ?? static fn (string $connection): ?array =>
            app(WhatsAppConnector::class)->connectionStatus($connection);
    }

    /** @return array<string,mixed> */
    public function groupPrepare(int $clientId, int $groupId, string $message, string $idempotencyKey): array
    {
        $message = self::message($message);
        $target = $this->groupTarget($clientId, $groupId);
        return $this->prepare(
            $clientId,
            McpScopes::SEND_GROUP_MESSAGE,
            'group',
            $target,
            $message,
            $idempotencyKey,
            'Grupo ' . $target['target_name']
        );
    }

    /** @return array<string,mixed> */
    public function contactPrepare(
        int $clientId,
        int $contactId,
        int $whatsappAccountId,
        string $message,
        string $idempotencyKey
    ): array {
        $message = self::message($message);
        $target = $this->contactTarget($clientId, $contactId, $whatsappAccountId);
        if (app(BlacklistRepository::class)->findPhoneForUser($this->context->userId(), (string)$target['destination']) !== false) {
            throw new DomainException('Contato protegido pela lista de bloqueio global.');
        }
        return $this->prepare(
            $clientId,
            McpScopes::SEND_CONTACT_MESSAGE,
            'contact',
            $target,
            $message,
            $idempotencyKey,
            'Contato ' . $target['target_name']
        );
    }

    /** @return array<string,mixed> */
    public function contactPrepareForMcp(
        int $clientId,
        int $contactId,
        int $whatsappAccountId,
        string $message,
        string $idempotencyKey
    ): array {
        try {
            return $this->contactPrepare($clientId, $contactId, $whatsappAccountId, $message, $idempotencyKey);
        } catch (DomainException|InvalidArgumentException $exception) {
            throw new \Mcp\Exception\ToolCallException($exception->getMessage(), previous: $exception);
        }
    }

    /**
     * @param array<string,mixed> $target
     * @return array<mixed>
     */
    private function prepare(
        int $clientId,
        string $scope,
        string $type,
        array $target,
        string $message,
        string $key,
        string $resource
    ): array {
        $params = self::params($type, $target, $message);
        return app(McpApprovals::class)->prepare(
            $this->context,
            $clientId,
            $scope,
            'grupizo_' . $type . '_message_send',
            $params,
            ['action_key' => 'direct_message_send', 'resource' => $resource . ' · ' . $target['account_name'],
                'message' => $message, 'target_type' => $type],
            $key
        );
    }

    /** @return array<string,mixed> */
    public function groupSend(int $clientId, int $groupId, string $message, string $approvalId): array
    {
        return $this->submit($clientId, 'group', $groupId, 0, self::message($message), $approvalId);
    }

    /** @return array<string,mixed> */
    public function contactSend(
        int $clientId,
        int $contactId,
        int $whatsappAccountId,
        string $message,
        string $approvalId
    ): array {
        return $this->submit(
            $clientId,
            'contact',
            $contactId,
            $whatsappAccountId,
            self::message($message),
            $approvalId
        );
    }

    /** @return array<string,mixed> */
    private function submit(
        int $clientId,
        string $type,
        int $targetId,
        int $accountId,
        string $message,
        string $approvalId
    ): array {
        $scope = $type === 'group' ? McpScopes::SEND_GROUP_MESSAGE : McpScopes::SEND_CONTACT_MESSAGE;
        $row = self::byApproval($approvalId);
        if (is_array($row)) {
            $this->assertOwned($row, $clientId, $type, $targetId, $accountId, $message, $scope);
        } else {
            $target = $type === 'group' ? $this->groupTarget($clientId, $targetId)
                : $this->contactTarget($clientId, $targetId, $accountId);
            $params = self::params($type, $target, $message);
            $pdo = LegacyDb::connection();
            LegacyDb::begin();
            try {
                app(McpApprovals::class)->consume(
                    $this->context,
                    $approvalId,
                    $clientId,
                    $scope,
                    'grupizo_' . $type . '_message_send',
                    $params
                );
                $fresh = $type === 'group' ? $this->groupTarget($clientId, $targetId)
                    : $this->contactTarget($clientId, $targetId, $accountId);
                if (!hash_equals(self::hash($params), self::hash(self::params($type, $fresh, $message)))) {
                    throw new DomainException('O destinatário ou emissor mudou após a aprovação.');
                }
                $insert = $pdo->prepare('INSERT INTO mcp_direct_messages '
                    . '(approval_id,authorization_id,user_id,client_id,target_type,target_id,campaign_id,'
                    . 'whatsapp_account_id,connection_id,destination,message_text,params_sha256,operation_id) '
                    . 'VALUES (:approval,:authorization,:user,:client,:type,:target,:campaign,:account,:connection,'
                    . ':destination,:message,:hash,:operation)');
                $insert->execute(['approval' => $approvalId,'authorization' => $this->context->authorizationId(),
                    'user' => $this->context->userId(),'client' => $clientId,'type' => $type,'target' => $targetId,
                    'campaign' => $fresh['campaign_id'],'account' => $fresh['whatsapp_account_id'],
                    'connection' => $fresh['connection_id'],'destination' => $fresh['destination'],'message' => $message,
                    'hash' => self::hash($params),'operation' => 'mcp-direct-' . $approvalId]);
                app(AuditLogger::class)->recordStrict('mcp_direct_message_requested', $this->context->userId(), [
                    'client_id' => $clientId,'resource_type' => $type,'resource_id' => $targetId,
                    'mcp_tool' => 'grupizo_' . $type . '_message_send','mcp_grant_id' => $this->context->authorizationId(),
                    'mcp_approval_hash' => hash('sha256', $approvalId)]);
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

    /** @return array<string,mixed> */
    public function status(int $clientId, string $approvalId): array
    {
        $row = self::byApproval($approvalId);
        if (!is_array($row)) {
            throw new DomainException('Operação de mensagem não encontrada.');
        }
        $scope = $row['target_type'] === 'group' ? McpScopes::SEND_GROUP_MESSAGE : McpScopes::SEND_CONTACT_MESSAGE;
        $this->context->requireClient($clientId, $scope);
        if ((int)$row['client_id'] !== $clientId || (int)$row['authorization_id'] !== $this->context->authorizationId()
            || (int)$row['user_id'] !== $this->context->userId()) {
            throw new DomainException('Operação de mensagem não encontrada.');
        }
        return $this->advance($approvalId, false);
    }

    /** @return array<string,mixed> */
    public static function processOne(
        string $approvalId,
        ?Closure $sendGroup = null,
        ?Closure $sendContact = null,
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
        $grant = $pdo->prepare('SELECT oauth_client_id FROM mcp_authorizations WHERE id=:id');
        $grant->execute(['id' => $row['authorization_id']]);
        $oauth = $grant->fetchColumn();
        $context = new McpTokenContext(
            (int)$row['user_id'],
            (int)$row['authorization_id'],
            new McpAuthorizationRepository($pdo),
            null,
            is_string($oauth) ? $oauth : ''
        );
        $tools = new self($context, $sendGroup, $sendContact, $operationStatus, $connectionStatus);
        if ($row['status'] === 'queued') {
            if (!self::enabled((string)$row['target_type'])) {
                return self::result($row);
            }
            $scope = $row['target_type'] === 'group' ? McpScopes::SEND_GROUP_MESSAGE : McpScopes::SEND_CONTACT_MESSAGE;
            try {
                $context->requireClient((int)$row['client_id'], $scope);
            } catch (DomainException) {
                $pdo->prepare("UPDATE mcp_direct_messages SET status='rejected',updated_at=CURRENT_TIMESTAMP WHERE approval_id=:id AND status='queued'")
                    ->execute(['id' => $approvalId]);
                return self::result(self::byApproval($approvalId));
            }
        }
        return $tools->advance($approvalId, $row['status'] === 'queued', true);
    }

    /** @return list<string> */
    public static function pending(int $limit = 20): array
    {
        $query = LegacyDb::connection()->prepare("SELECT approval_id FROM mcp_direct_messages WHERE status IN ('queued','dispatching','uncertain') ORDER BY created_at LIMIT :limit");
        $query->bindValue('limit', max(1, min(100, $limit)), PDO::PARAM_INT);
        $query->execute();
        return array_map('strval', $query->fetchAll(PDO::FETCH_COLUMN));
    }

    /** @return array<string,mixed> */
    private function advance(string $approvalId, bool $mayDispatch, bool $worker = false): array
    {
        $row = self::byApproval($approvalId);
        if (!is_array($row)) {
            throw new DomainException('Operação de mensagem não encontrada.');
        }
        $scope = $row['target_type'] === 'group' ? McpScopes::SEND_GROUP_MESSAGE : McpScopes::SEND_CONTACT_MESSAGE;
        if (!$worker || $row['status'] === 'queued') {
            $this->context->requireClient((int)$row['client_id'], $scope);
        }
        if (in_array($row['status'], ['sent','rejected'], true)) {
            return self::result($row);
        }
        $pdo = LegacyDb::connection();
        if ($row['status'] === 'queued' && $mayDispatch) {
            if ($row['target_type'] === 'contact'
                && app(BlacklistRepository::class)->findPhoneForUser((int)$row['user_id'], (string)$row['destination']) !== false) {
                $pdo->prepare("UPDATE mcp_direct_messages SET status='rejected',error_code='blocked',updated_at=CURRENT_TIMESTAMP WHERE approval_id=:id AND status='queued'")->execute(['id' => $approvalId]);
                app(AuditLogger::class)->recordStrict('mcp_direct_message_blocked', (int)$row['user_id'], ['client_id' => (int)$row['client_id'],
                    'resource_type' => 'contact','resource_id' => (int)$row['target_id'],'mcp_tool' => 'grupizo_contact_message_send',
                    'mcp_grant_id' => (int)$row['authorization_id']]);
                return self::result(self::byApproval($approvalId));
            }
            $live = ($this->connectionStatus)((string)$row['connection_id']);
            if (!is_array($live) || ($live['status'] ?? null) !== 'connected') {
                return self::result($row, 'waiting_for_connection');
            }
            $claim = $pdo->prepare("UPDATE mcp_direct_messages SET status='dispatching',updated_at=CURRENT_TIMESTAMP WHERE approval_id=:id AND status='queued'");
            $claim->execute(['id' => $approvalId]);
            if ($claim->rowCount() === 1) {
                $remote = null;
                try {
                    $remote = $row['target_type'] === 'group'
                        ? ($this->sendGroup)((string)$row['connection_id'], (string)$row['destination'], (string)$row['message_text'], (string)$row['operation_id'])
                        : ($this->sendContact)((string)$row['connection_id'], (string)$row['destination'], (string)$row['message_text'], (string)$row['operation_id']);
                } catch (Throwable $error) {
                    Log::warning('MCP direct message result uncertain: '.$error::class);
                }
                if (self::messageId($remote) !== '') {
                    return $this->confirm($row, self::messageId($remote));
                }
            }
            $row = self::byApproval($approvalId);
        }
        if (is_array($row) && in_array($row['status'], ['dispatching','uncertain'], true)) {
            $remote = null;
            try {
                $remote = ($this->operationStatus)((string)$row['connection_id'], (string)$row['operation_id']);
            } catch (Throwable $error) {
                Log::warning('MCP direct message lookup uncertain: '.$error::class);
            }
            if (self::messageId($remote) !== '') {
                return $this->confirm($row, self::messageId($remote));
            }
            $pdo->prepare("UPDATE mcp_direct_messages SET status='uncertain',updated_at=CURRENT_TIMESTAMP WHERE approval_id=:id AND status='dispatching'")->execute(['id' => $approvalId]);
            return self::result(self::byApproval($approvalId), 'pending_confirmation');
        }
        return self::result($row);
    }

    /**
     * @param array<string,mixed> $row
     * @return array<mixed>
     */
    private function confirm(array $row, string $messageId): array
    {
        $pdo = LegacyDb::connection();
        LegacyDb::begin();
        try {
            $lock = $pdo->prepare('SELECT status,provider_message_id FROM mcp_direct_messages WHERE approval_id=:id'.(LegacyDb::supportsForUpdate() ? ' FOR UPDATE' : ''));
            $lock->execute(['id' => $row['approval_id']]);
            $current = $lock->fetch();
            if (!is_array($current)) {
                throw new DomainException('Operação de mensagem não encontrada.');
            }
            if ($current['status'] === 'sent') {
                if (!hash_equals((string)$current['provider_message_id'], $messageId)) {
                    throw new DomainException('Confirmação divergente.');
                }
            } elseif (in_array($current['status'], ['dispatching','uncertain'], true)) {
                $pdo->prepare("UPDATE mcp_direct_messages SET status='sent',provider_message_id=:message,updated_at=CURRENT_TIMESTAMP WHERE approval_id=:id")
                    ->execute(['message' => $messageId,'id' => $row['approval_id']]);
                app(AuditLogger::class)->recordStrict('mcp_direct_message_confirmed', (int)$row['user_id'], ['client_id' => (int)$row['client_id'],
                    'resource_type' => (string)$row['target_type'],'resource_id' => (int)$row['target_id'],
                    'mcp_tool' => 'grupizo_'.$row['target_type'].'_message_send','mcp_grant_id' => (int)$row['authorization_id'],
                    'provider_message_hash' => hash('sha256', $messageId)]);
            } else {
                throw new DomainException('Mensagem não aguarda confirmação.');
            }
            LegacyDb::commit();
        } catch (Throwable $error) {
            if ($pdo->inTransaction()) {
                LegacyDb::rollBack();
            } throw $error;
        }
        return self::result(self::byApproval((string)$row['approval_id']));
    }

    /** @return array<string,mixed> */
    private function groupTarget(int $clientId, int $groupId): array
    {
        $this->context->requireClient($clientId, McpScopes::SEND_GROUP_MESSAGE);
        $group = app(GroupRepository::class)->findOwned($groupId, $clientId, $this->context->userId());
        if (!is_array($group) || $group['entity_type'] !== 'group' || $group['availability_status'] !== 'active'
            || $group['connection_status'] !== 'connected') {
            throw new DomainException('Grupo comum não disponível.');
        }
        if (isset($group['campaign_id']) && (int)$group['campaign_id'] > 0
            && !is_array(app(CampaignRepository::class)->forUser((int)$group['campaign_id'], $this->context->userId()))) {
            throw new DomainException('Campanha vinculada indisponível para operações.');
        }
        return ['target_id' => $groupId,'campaign_id' => isset($group['campaign_id']) ? (int)$group['campaign_id'] : null,
            'whatsapp_account_id' => (int)$group['whatsapp_account_id'],'connection_id' => (string)$group['connection_id'],
            'destination' => (string)$group['group_jid'],'target_name' => (string)$group['group_name'],
            'account_name' => (string)($group['account_name'] ?: $group['account_phone'])];
    }

    /** @return array<string,mixed> */
    private function contactTarget(int $clientId, int $contactId, int $accountId): array
    {
        $this->context->requireClient($clientId, McpScopes::SEND_CONTACT_MESSAGE);
        $query = LegacyDb::connection()->prepare('SELECT contacts.id,contacts.name,contacts.phone_normalized FROM contacts '
            .'WHERE contacts.id=:contact AND contacts.client_id=:client AND EXISTS(SELECT 1 FROM effective_client_access eca WHERE eca.client_id=contacts.client_id AND eca.user_id=:user)');
        $query->execute(['contact' => $contactId,'client' => $clientId,'user' => $this->context->userId()]);
        $contact = $query->fetch();
        $account = app(WhatsAppAccountRepository::class)->findOwned($accountId, $this->context->userId());
        if (!is_array($contact) || !is_array($account) || (int)$account['client_id'] !== $clientId
            || $account['connection_status'] !== 'connected') {
            throw new DomainException('Contato ou número emissor não disponível.');
        }
        $phone = app(ContactRepository::class)->normalizePhone((string)$contact['phone_normalized']);
        if ($phone === null) {
            throw new DomainException('Contato sem telefone válido.');
        }
        return ['target_id' => $contactId,'campaign_id' => null,'whatsapp_account_id' => $accountId,
            'connection_id' => (string)$account['connection_id'],'destination' => $phone,
            'target_name' => (string)($contact['name'] ?: app(ContactRepository::class)->displayPhone($phone)),
            'account_name' => (string)($account['display_name'] ?: $account['phone_number'])];
    }

    /**
     * @param array<string,mixed> $target
     * @return array<mixed>
     */
    private static function params(string $type, array $target, string $message): array
    {
        return ['targetType' => $type,'targetId' => $target['target_id'],'campaignId' => $target['campaign_id'],
            'whatsappAccountId' => $target['whatsapp_account_id'],'connectionId' => $target['connection_id'],
            'destination' => $target['destination'],'message' => $message];
    }
    /** @param array<mixed> $params */
    private static function hash(array $params): string
    {
        return hash('sha256', json_encode($params, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
    }
    private static function message(string $message): string
    {
        $message = trim($message);
        if ($message === '' || mb_strlen($message) > 4000 || preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', $message) === 1) {
            throw new InvalidArgumentException('Mensagem inválida.');
        }return $message;
    }
    private static function enabled(string $type): bool
    {
        return LegacyConfig::bool($type === 'group' ? 'MCP_WRITE_GROUP_MESSAGE_ENABLED' : 'MCP_WRITE_CONTACT_MESSAGE_ENABLED', false) && LegacyConfig::bool('MCP_WRITE_APPROVALS_ENABLED', false);
    }
    /** @return array<string,mixed>|false */ private static function byApproval(string $id): array|false
    {
        if (preg_match('/^[a-f0-9]{48}$/D', $id) !== 1) {
            throw new InvalidArgumentException('Aprovação inválida.');
        }$q = LegacyDb::connection()->prepare('SELECT * FROM mcp_direct_messages WHERE approval_id=:id');
        $q->execute(['id' => $id]);
        return $q->fetch();
    }
    /** @param array<string,mixed> $row */ private function assertOwned(array $row, int $client, string $type, int $target, int $account, string $message, string $scope): void
    {
        $this->context->requireClient($client, $scope);
        $params = ['targetType' => $type,'targetId' => $target,'campaignId' => $row['campaign_id'] !== null ? (int)$row['campaign_id'] : null,'whatsappAccountId' => $type === 'group' ? (int)$row['whatsapp_account_id'] : $account,'connectionId' => (string)$row['connection_id'],'destination' => (string)$row['destination'],'message' => $message];
        if ((int)$row['authorization_id'] !== $this->context->authorizationId() || (int)$row['user_id'] !== $this->context->userId() || (int)$row['client_id'] !== $client || $row['target_type'] !== $type || (int)$row['target_id'] !== $target || !hash_equals((string)$row['params_sha256'], self::hash($params))) {
            throw new DomainException('Operação de mensagem divergente.');
        }
    }
    /**
     * @param array<string,mixed>|false $row
     * @return array<string,mixed>
     */
    private static function result(array|false $row, ?string $status = null): array
    {
        if (!is_array($row)) {
            throw new DomainException('Operação de mensagem não encontrada.');
        }return ['client_id' => (int)$row['client_id'],'target_type' => (string)$row['target_type'],'target_id' => (int)$row['target_id'],'whatsapp_account_id' => (int)$row['whatsapp_account_id'],'operation_id' => (string)$row['operation_id'],'status' => $status ?? (string)$row['status'],'provider_message_id' => $row['provider_message_id'] ?: null,'error_code' => $row['error_code'] ?: null];
    }
    /** @param array<string,mixed>|null $remote */ private static function messageId(?array $remote): string
    {
        $id = is_array($remote) && ($remote['status'] ?? null) === 'sent' ? ($remote['messageId'] ?? null) : null;
        return is_string($id) && $id !== '' ? $id : '';
    }
}
