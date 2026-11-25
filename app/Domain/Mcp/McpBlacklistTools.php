<?php

declare(strict_types=1);

namespace App\Domain\Mcp;

use App\Domain\Accounts\AccountService;
use App\Domain\Blacklist\BlacklistRepository;
use App\Domain\Contacts\ContactRepository;
use App\Domain\Security\AuditLogger;
use App\Domain\WhatsApp\WhatsAppConnector;
use App\Domain\Workers\WorkerRuntime;
use App\Support\LegacyConfig;
use App\Support\LegacyDb;
use Closure;
use DomainException;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;
use PDO;
use RuntimeException;
use Throwable;

/** A lista de bloqueio é global: uma concessão parcial de clientes nunca autoriza mudanças. */
final class McpBlacklistTools
{
    /** Only processOne (worker) talks to the connector. */
    public function __construct(private McpTokenContext $context)
    {
    }

    /** @return array<string,mixed> */
    public function addPrepare(string $phone, string $name, string $reason, string $idempotencyKey): array
    {
        $clientIds = $this->requireWholeAccount(McpScopes::ADD_BLOCKLIST);
        $normalized = self::normalizedPhone($phone);
        $name = self::optionalText($name, 120);
        $reason = self::optionalText($reason, 240);
        if (is_array(app(BlacklistRepository::class)->findPhoneForUser($this->context->userId(), $normalized))) {
            throw new DomainException('Este número já está na lista de bloqueio. Consulte ou edite o registro existente.');
        }
        $connections = app(BlacklistRepository::class)->connectedConnectionIds($this->context->userId());
        sort($connections, SORT_STRING);
        $prepared = app(McpApprovals::class)->prepare(
            $this->context,
            $clientIds[0],
            McpScopes::ADD_BLOCKLIST,
            'grupizo_blocklist_add',
            self::addParameters($normalized, $name, $reason, $clientIds, $connections),
            ['action_key' => 'blocklist_add', 'resource' => app(ContactRepository::class)->displayPhone($normalized)
                . ($name !== '' ? ' · ' . $name : '') . ($reason !== '' ? ' · ' . $reason : '')
                . '; ' . count($clientIds) . ' cliente(s), ' . count($connections)
                . ' conexão(ões) ativa(s). A inclusão pode remover participantes de grupos e comunidades da conta.'],
            $idempotencyKey,
        );
        return [...$prepared, 'phone_normalized' => $normalized, 'name' => $name, 'reason' => $reason,
            'account_client_ids' => $clientIds, 'connection_ids' => $connections];
    }

    /**
     * @param list<int> $accountClientIds
     * @param array<mixed> $connectionIds
     * @return array<mixed>
     */
    public function add(string $phoneNormalized, string $name, string $reason, array $accountClientIds, array $connectionIds, string $approvalId): array
    {
        $clientIds = $this->requireWholeAccount(McpScopes::ADD_BLOCKLIST);
        $normalized = self::normalizedPhone($phoneNormalized);
        $name = self::optionalText($name, 120);
        $reason = self::optionalText($reason, 240);
        $currentConnections = app(BlacklistRepository::class)->connectedConnectionIds($this->context->userId());
        sort($currentConnections, SORT_STRING);
        $parameterHash = hash('sha256', json_encode(self::addParameters($normalized, $name, $reason, $clientIds, $connectionIds), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
        $pdo = LegacyDb::connection();
        $existing = self::additionForApproval($approvalId);
        if (is_array($existing)) {
            if ((int) $existing['authorization_id'] !== $this->context->authorizationId()
                || (int) $existing['user_id'] !== $this->context->userId()
                || !hash_equals((string) $existing['phone_normalized'], $normalized)
                || !hash_equals((string) $existing['params_sha256'], $parameterHash)
                || json_decode((string) $existing['connection_ids_json'], true) !== $connectionIds) {
                throw new DomainException('Operação de bloqueio divergente.');
            }
        } else {
            if ($accountClientIds !== $clientIds || $connectionIds !== $currentConnections) {
                throw new DomainException('O conjunto de clientes ou conexões mudou. Autorize novamente.');
            }
            LegacyDb::begin();
            try {
                app(McpApprovals::class)->consume(
                    $this->context,
                    $approvalId,
                    $clientIds[0],
                    McpScopes::ADD_BLOCKLIST,
                    'grupizo_blocklist_add',
                    self::addParameters($normalized, $name, $reason, $clientIds, $connectionIds)
                );
                // Serializa inclusões concorrentes da mesma conta antes do teste de equivalência telefônica.
                $ownerLock = $pdo->prepare('SELECT id FROM users WHERE id = :user_id'
                    . (LegacyDb::supportsForUpdate() ? ' FOR UPDATE' : ''));
                $ownerLock->execute(['user_id' => $this->context->userId()]);
                if ($ownerLock->fetchColumn() === false) {
                    throw new DomainException('Conta não encontrada.');
                }
                if (is_array(app(BlacklistRepository::class)->findPhoneForUser($this->context->userId(), $normalized))) {
                    throw new DomainException('Este número já foi bloqueado. Consulte o registro antes de tentar novamente.');
                }
                $entry = app(BlacklistRepository::class)->add($this->context->userId(), $normalized, $name, $reason);
                $insert = $pdo->prepare('INSERT INTO mcp_blocklist_adds '
                    . '(approval_id,authorization_id,user_id,entry_id,phone_normalized,params_sha256,connection_ids_json,enforcement_status) '
                    . 'VALUES (:approval_id,:authorization_id,:user_id,:entry_id,:phone_normalized,:params_sha256,:connection_ids_json,:enforcement_status)');
                $insert->execute(['approval_id' => $approvalId, 'authorization_id' => $this->context->authorizationId(),
                    'user_id' => $this->context->userId(), 'entry_id' => $entry['id'],
                    'phone_normalized' => $entry['phone_normalized'], 'params_sha256' => $parameterHash,
                    'connection_ids_json' => json_encode($connectionIds, JSON_THROW_ON_ERROR),
                    'enforcement_status' => $connectionIds === [] ? 'not_required' : 'pending']);
                app(AuditLogger::class)->recordStrict('mcp_blocklist_entry_added', $this->context->userId(), [
                    'resource_type' => 'global_blocklist', 'resource_id' => $entry['id'],
                    'mcp_tool' => 'grupizo_blocklist_add', 'mcp_grant_id' => $this->context->authorizationId(),
                    'mcp_app_hash' => hash('sha256', $this->context->oauthClientId()),
                    'mcp_approval_hash' => hash('sha256', $approvalId),
                    'account_client_count' => count($clientIds), 'connected_accounts' => count($connectionIds),
                ]);
                LegacyDb::commit();
            } catch (Throwable $exception) {
                if ($pdo->inTransaction()) {
                    LegacyDb::rollBack();
                }
                throw $exception;
            }
        }

        app(WorkerRuntime::class)->signal('mcp-write', $approvalId);
        return self::additionResult(self::additionForApproval($approvalId));
    }

    /** @return array<mixed> */
    public static function pending(int $limit = 20): array
    {
        return LegacyDb::connection()->query("SELECT approval_id FROM mcp_blocklist_adds WHERE enforcement_status IN ('pending','dispatching','queued','uncertain','held') ORDER BY updated_at,approval_id LIMIT "
            . max(1, min(100, $limit)))->fetchAll(PDO::FETCH_COLUMN);
    }

    public static function dispatchAllowed(string $connectionId, string $approvalId): bool
    {
        try {
            $row = self::additionForApproval($approvalId);
            if (!is_array($row) || !in_array($row['enforcement_status'], ['dispatching','queued','uncertain','held'], true)
                || !in_array($connectionId, json_decode($row['connection_ids_json'], true, 32, JSON_THROW_ON_ERROR), true)
                || !LegacyConfig::bool('MCP_WRITE_APPROVALS_ENABLED', false)) {
                return false;
            }
            $context = new McpTokenContext((int)$row['user_id'], (int)$row['authorization_id'], new McpAuthorizationRepository(LegacyDb::connection()), [McpScopes::ADD_BLOCKLIST]);
            $tools = new self($context);
            $tools->requireWholeAccount(McpScopes::ADD_BLOCKLIST);
            $account = LegacyDb::connection()->prepare("SELECT 1 FROM whatsapp_accounts w JOIN clients c ON c.id=w.client_id WHERE w.connection_id=? AND c.user_id=? AND w.connection_status='connected' LIMIT 1");
            $account->execute([$connectionId,$row['user_id']]);
            if ($account->fetchColumn() === false) {
                return false;
            }
            $entry = app(BlacklistRepository::class)->findForUser((int)$row['user_id'], (int)$row['entry_id']);
            return is_array($entry) && app(ContactRepository::class)->normalizePhone((string)$entry['phone']) === $row['phone_normalized'];
        } catch (Throwable) {
            return false;
        }
    }

    /** @return array<mixed> */
    public static function processOne(string $approvalId, ?Closure $queue = null, ?Closure $status = null): array
    {
        $existing = self::additionForApproval($approvalId);
        if (!is_array($existing)) {
            throw new DomainException('Operação de bloqueio não encontrada.');
        }
        $pdo = LegacyDb::connection();
        $operationId = 'mcp-blocklist-'.$approvalId;
        $connectionIds = json_decode($existing['connection_ids_json'], true, 32, JSON_THROW_ON_ERROR);
        $normalized = $existing['phone_normalized'];
        $queue ??= static fn (array $connections, string $jid, string $id): ?array => app(WhatsAppConnector::class)->queueBlacklistEnforcement($connections, $jid, $id);
        $status ??= static fn (string $id): ?array => app(WhatsAppConnector::class)->blacklistEnforcementStatus($id);
        // A regra local já está ativa. Repetições nunca chamam o conector novamente: um timeout
        // pode ocultar um job aceito e reenfileirar poderia repetir remoções externas.
        LegacyDb::begin();
        try {
            $claim = $pdo->prepare("UPDATE mcp_blocklist_adds SET enforcement_status = 'dispatching', updated_at = CURRENT_TIMESTAMP "
                . "WHERE approval_id = :approval_id AND enforcement_status = 'pending'");
            $claim->execute(['approval_id' => $approvalId]);
            if ($claim->rowCount() === 1) {
                // Authorization must also be checked for an empty connection snapshot.
                // Otherwise a revoked grant could still submit an empty external job.
                try {
                    $context = new McpTokenContext(
                        (int) $existing['user_id'],
                        (int) $existing['authorization_id'],
                        new McpAuthorizationRepository($pdo),
                        [McpScopes::ADD_BLOCKLIST]
                    );
                    (new self($context))->requireWholeAccount(McpScopes::ADD_BLOCKLIST);
                    if (!LegacyConfig::bool('MCP_WRITE_APPROVALS_ENABLED', false)) {
                        throw new DomainException('Operações desativadas.');
                    }
                } catch (DomainException) {
                    $pdo->prepare("UPDATE mcp_blocklist_adds SET enforcement_status='pending',updated_at=CURRENT_TIMESTAMP WHERE approval_id=? AND enforcement_status='dispatching'")->execute([$approvalId]);
                    LegacyDb::commit();
                    return self::additionResult(self::additionForApproval($approvalId));
                }
                foreach ($connectionIds as $connection) {
                    if (!self::dispatchAllowed($connection, $approvalId)) {
                        // No transport has started. Keep the intent queued; each later
                        // attempt revalidates authorization before any external start.
                        $pdo->prepare("UPDATE mcp_blocklist_adds SET enforcement_status='pending',updated_at=CURRENT_TIMESTAMP WHERE approval_id=? AND enforcement_status='dispatching'")->execute([$approvalId]);
                        LegacyDb::commit();
                        return self::additionResult(self::additionForApproval($approvalId));
                    }
                }
                app(AuditLogger::class)->recordStrict('mcp_blocklist_enforcement_requested', (int)$existing['user_id'], [
                    'resource_type' => 'global_blocklist','resource_id' => (int)$existing['entry_id'],
                    'mcp_tool' => 'grupizo_blocklist_add','mcp_grant_id' => (int)$existing['authorization_id'],
                    'mcp_approval_hash' => hash('sha256', $approvalId),'connected_accounts' => count($connectionIds)]);
            }
            $claimed = $claim->rowCount() === 1;
            LegacyDb::commit();
        } catch (Throwable $error) {
            if ($pdo->inTransaction()) {
                LegacyDb::rollBack();
            } throw $error;
        }
        if ($claimed) {
            $result = null;
            try {
                $result = $queue($connectionIds, $normalized . '@s.whatsapp.net', $operationId);
            } catch (Throwable $exception) {
                Log::warning('MCP blocklist enforcement uncertain: ' . $exception::class);
            }
            $jobId = is_array($result) ? (string) ($result['jobId'] ?? $result['id'] ?? '') : '';
            $enforcementState = $jobId !== '' ? 'queued' : 'uncertain';
            $update = $pdo->prepare('UPDATE mcp_blocklist_adds SET enforcement_status = :status, connector_job_id = :job_id, '
                . 'updated_at = CURRENT_TIMESTAMP WHERE approval_id = :approval_id AND enforcement_status = :dispatching');
            $update->execute(['status' => $enforcementState, 'job_id' => $jobId !== '' ? $jobId : null,
                'approval_id' => $approvalId, 'dispatching' => 'dispatching']);
        }
        $current = self::additionForApproval($approvalId);
        if (is_array($current) && in_array($current['enforcement_status'], ['dispatching','queued','uncertain','held'], true)) {
            try {
                $remote = $status($operationId);
            } catch (Throwable) {
                $remote = null;
            }
            if (is_array($remote) && ($remote['id'] ?? '') === $operationId && in_array($remote['status'] ?? '', ['queued','planning','processing','completed','uncertain','held'], true)) {
                $state = $remote['status'] === 'completed' ? 'completed' : ($remote['status'] === 'uncertain' ? 'uncertain' : ($remote['status'] === 'held' ? 'held' : 'queued'));
                LegacyDb::begin();
                try {
                    $lock = $pdo->prepare('SELECT enforcement_status FROM mcp_blocklist_adds WHERE approval_id=?'.(LegacyDb::supportsForUpdate() ? ' FOR UPDATE' : ''));
                    $lock->execute([$approvalId]);
                    $previous = $lock->fetchColumn();
                    if ($previous !== 'completed') {
                        $pdo->prepare('UPDATE mcp_blocklist_adds SET enforcement_status=?,connector_job_id=?,updated_at=CURRENT_TIMESTAMP WHERE approval_id=?')->execute([$state,$operationId,$approvalId]);
                        if ($state === 'completed') {
                            app(AuditLogger::class)->recordStrict('mcp_blocklist_enforcement_completed', (int)$existing['user_id'], [
                                'resource_type' => 'global_blocklist','resource_id' => (int)$existing['entry_id'],
                                'mcp_tool' => 'grupizo_blocklist_add','mcp_grant_id' => (int)$existing['authorization_id'],
                                'mcp_approval_hash' => hash('sha256', $approvalId),'removed_groups' => (int)($remote['removedGroups'] ?? 0)]);
                        }
                    }
                    LegacyDb::commit();
                } catch (Throwable $error) {
                    if ($pdo->inTransaction()) {
                        LegacyDb::rollBack();
                    } throw $error;
                }
            }
        }
        $operation = self::additionForApproval($approvalId);
        if (!is_array($operation)) {
            throw new RuntimeException('Operação de bloqueio não encontrada.');
        }
        return self::additionResult($operation);
    }

    /**
     * @param array<mixed> $operation
     * @return array<mixed>
     */
    private static function additionResult(array $operation): array
    {
        $enforcementStatus = (string) $operation['enforcement_status'];
        return ['entry_id' => (int) $operation['entry_id'], 'scope' => 'global_account',
            'block_rule' => 'active', 'enforcement_status' => $enforcementStatus === 'dispatching' ? 'pending_confirmation' : $enforcementStatus,
            'connector_job_id' => $operation['connector_job_id'] ?: null];
    }

    /** @return array<mixed> */
    public function addStatus(string $approvalId): array
    {
        $this->requireWholeAccount(McpScopes::ADD_BLOCKLIST);
        $row = self::additionForApproval($approvalId);
        if (!is_array($row) || (int)$row['user_id'] !== $this->context->userId()
            || (int)$row['authorization_id'] !== $this->context->authorizationId()) {
            throw new DomainException('Operação de bloqueio não encontrada.');
        }
        // Read the worker's durable state only; never claim or queue from a status request.
        return self::additionResult($row);
    }

    /** @return array<string,mixed>|false */
    private static function additionForApproval(string $approvalId): array|false
    {
        if (preg_match('/^[a-f0-9]{48}$/D', $approvalId) !== 1) {
            throw new InvalidArgumentException('Aprovação inválida.');
        }
        $query = LegacyDb::connection()->prepare('SELECT * FROM mcp_blocklist_adds WHERE approval_id = :approval_id');
        $query->execute(['approval_id' => $approvalId]);
        return $query->fetch();
    }

    private static function normalizedPhone(string $phone): string
    {
        $normalized = app(ContactRepository::class)->normalizePhone($phone);
        if ($normalized === null) {
            throw new InvalidArgumentException('Informe um telefone válido com DDD e código do país.');
        }
        return $normalized;
    }

    private static function optionalText(string $value, int $maximum): string
    {
        $value = trim(preg_replace('/\s+/u', ' ', $value) ?? '');
        if (mb_strlen($value) > $maximum || preg_match('/[\p{C}]/u', $value) === 1) {
            throw new InvalidArgumentException('Nome ou motivo do bloqueio inválido.');
        }
        return $value;
    }

    /**
     * @param list<int> $clientIds
     * @param array<mixed> $connectionIds
     * @return array<mixed>
     */
    private static function addParameters(string $normalized, string $name, string $reason, array $clientIds, array $connectionIds): array
    {
        return compact('normalized', 'name', 'reason', 'clientIds', 'connectionIds');
    }

    /** @return array<string,mixed> */
    public function removePrepare(int $entryId, string $idempotencyKey): array
    {
        $clientIds = $this->requireWholeAccount(McpScopes::REMOVE_BLOCKLIST);
        $entry = app(BlacklistRepository::class)->findForUser($this->context->userId(), $entryId);
        if (!is_array($entry)) {
            throw new DomainException('Bloqueio não encontrado.');
        }
        $expectedPhone = (string) $entry['phone'];
        $expectedName = (string) ($entry['name'] ?? '');
        $expectedReason = (string) ($entry['reason'] ?? '');
        $prepared = app(McpApprovals::class)->prepare(
            $this->context,
            $clientIds[0],
            McpScopes::REMOVE_BLOCKLIST,
            'grupizo_blocklist_remove',
            self::parameters($entryId, $expectedPhone, $expectedName, $expectedReason, $clientIds),
            ['action_key' => 'blocklist_remove', 'resource' => ($expectedName !== '' ? $expectedName . ' · ' : '') . $expectedPhone
                . ' (#' . $entryId . '); ' . count($clientIds) . ' cliente(s) da conta. A remoção não reinsere participantes em comunidades.'],
            $idempotencyKey,
        );
        return [...$prepared, 'entry_id' => $entryId, 'expected_phone' => $expectedPhone,
            'expected_name' => $expectedName, 'expected_reason' => $expectedReason, 'account_client_ids' => $clientIds];
    }

    /**
     * @param list<int> $accountClientIds
     * @return array<mixed>
     */
    public function remove(int $entryId, string $expectedPhone, string $expectedName, string $expectedReason, array $accountClientIds, string $approvalId): array
    {
        $clientIds = $this->requireWholeAccount(McpScopes::REMOVE_BLOCKLIST);
        if ($accountClientIds !== $clientIds) {
            throw new DomainException('O conjunto de clientes mudou. Autorize novamente.');
        }
        $pdo = LegacyDb::connection();
        LegacyDb::begin();
        try {
            app(McpApprovals::class)->consume(
                $this->context,
                $approvalId,
                $clientIds[0],
                McpScopes::REMOVE_BLOCKLIST,
                'grupizo_blocklist_remove',
                self::parameters($entryId, $expectedPhone, $expectedName, $expectedReason, $clientIds)
            );
            if (!app(BlacklistRepository::class)->removeIfCurrent($this->context->userId(), $entryId, $expectedPhone, $expectedName, $expectedReason)) {
                throw new DomainException('Bloqueio alterado ou indisponível. Consulte-o novamente.');
            }
            app(AuditLogger::class)->recordStrict('mcp_blocklist_entry_removed', $this->context->userId(), [
                'resource_type' => 'global_blocklist', 'resource_id' => $entryId,
                'mcp_tool' => 'grupizo_blocklist_remove', 'mcp_grant_id' => $this->context->authorizationId(),
                'mcp_app_hash' => hash('sha256', $this->context->oauthClientId()),
                'mcp_approval_hash' => hash('sha256', $approvalId),
                'account_client_count' => count($clientIds),
            ]);
            LegacyDb::commit();
        } catch (Throwable $exception) {
            if ($pdo->inTransaction()) {
                LegacyDb::rollBack();
            }
            throw $exception;
        }
        return ['entry_id' => $entryId, 'removed' => true, 'scope' => 'global_account'];
    }

    /** @return array{entry_id:int,phone:string,name:string,reason:string,scope:string} */
    public function updateDetails(int $entryId, string $expectedPhone, string $expectedName, string $expectedReason, string $name, string $reason): array
    {
        $clientIds = $this->requireWholeAccount(McpScopes::EDIT_BLOCKLIST);
        $pdo = LegacyDb::connection();
        LegacyDb::begin();
        try {
            if (!app(BlacklistRepository::class)->updateDetailsIfCurrent(
                $this->context->userId(),
                $entryId,
                $expectedPhone,
                $expectedName,
                $expectedReason,
                $name,
                $reason
            )) {
                throw new DomainException('Bloqueio alterado ou indisponível. Consulte-o novamente.');
            }
            app(AuditLogger::class)->recordStrict('mcp_blocklist_entry_details_updated', $this->context->userId(), [
                'resource_type' => 'global_blocklist', 'resource_id' => $entryId,
                'mcp_tool' => 'grupizo_blocklist_update_details', 'mcp_grant_id' => $this->context->authorizationId(),
                'mcp_app_hash' => hash('sha256', $this->context->oauthClientId()),
                'account_client_count' => count($clientIds),
            ]);
            $updated = app(BlacklistRepository::class)->findForUser($this->context->userId(), $entryId);
            if (!is_array($updated)) {
                throw new RuntimeException('Bloqueio atualizado não encontrado.');
            }
            LegacyDb::commit();
        } catch (Throwable $exception) {
            if ($pdo->inTransaction()) {
                LegacyDb::rollBack();
            }
            throw $exception;
        }
        return ['entry_id' => $entryId, 'phone' => (string) $updated['phone'],
            'name' => (string) ($updated['name'] ?? ''), 'reason' => (string) ($updated['reason'] ?? ''),
            'scope' => 'global_account'];
    }

    /** @return list<int> */
    private function requireWholeAccount(string $scope): array
    {
        $userId = $this->context->userId();
        $membership = app(AccountService::class)->membershipForUser($userId);
        if (is_array($membership) && ((string) $membership['status'] !== 'active' || (int) $membership['owner_user_id'] !== $userId)) {
            throw new DomainException('Somente o proprietário da conta pode alterar a lista global pelo MCP.');
        }
        $query = LegacyDb::connection()->prepare('SELECT id FROM clients WHERE user_id = :user_id ORDER BY id');
        $query->execute(['user_id' => $userId]);
        $all = array_map('intval', $query->fetchAll(PDO::FETCH_COLUMN));
        $granted = $this->context->clientIds($scope);
        sort($granted, SORT_NUMERIC);
        if ($all === [] || $all !== $granted) {
            throw new DomainException('Autorize explicitamente todos os clientes da conta para alterar a lista global.');
        }
        return $all;
    }

    /**
     * @param list<int> $clientIds
     * @return array<mixed>
     */
    private static function parameters(int $entryId, string $expectedPhone, string $expectedName, string $expectedReason, array $clientIds): array
    {
        return compact('entryId', 'expectedPhone', 'expectedName', 'expectedReason', 'clientIds');
    }
}
