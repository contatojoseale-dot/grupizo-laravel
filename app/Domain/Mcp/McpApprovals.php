<?php

declare(strict_types=1);

namespace App\Domain\Mcp;

use App\Domain\Security\AuditLogger;
use App\Domain\Workers\WorkerRuntime;
use App\Support\LegacyConfig;
use App\Support\LegacyDb;
use DomainException;
use LogicException;
use Throwable;

/** A aprovação só pode ser decidida em uma sessão web autenticada, nunca por uma ferramenta MCP. */
final class McpApprovals
{
    /**
     * @param array<string,mixed> $parameters
     * @param array<mixed> $summary
     * @return array<mixed>
     * @param array<mixed> $executionData
     */
    public function prepare(
        McpTokenContext $context,
        int $clientId,
        string $scope,
        string $toolName,
        array $parameters,
        array $summary,
        string $idempotencyKey,
        array $executionData = [],
    ): array {
        if (!LegacyConfig::bool('MCP_WRITE_APPROVALS_ENABLED', false)) {
            throw new DomainException('Confirmações MCP ainda não estão disponíveis.');
        }
        /** @var array{approval_id:string,approval_url:string,expires_at_epoch:int,status:string} $result */
        $result = app(McpIdempotency::class)->execute(
            $context,
            $clientId,
            $scope,
            $toolName . '_prepare',
            $idempotencyKey,
            $parameters,
            function () use ($context, $clientId, $scope, $toolName, $parameters, $summary, $executionData): array {
                $id = bin2hex(random_bytes(24));
                $expires = time() + 600;
                $insert = LegacyDb::connection()->prepare(
                    'INSERT INTO mcp_operation_approvals (id, authorization_id, user_id, client_id, scope, tool_name, params_sha256, summary_json, expires_at_epoch) '
                    . 'VALUES (:id, :authorization_id, :user_id, :client_id, :scope, :tool_name, :params_sha256, :summary_json, :expires_at_epoch)'
                );
                $insert->execute([
                    'id' => $id, 'authorization_id' => $context->authorizationId(), 'user_id' => $context->userId(),
                    'client_id' => $clientId, 'scope' => $scope, 'tool_name' => $toolName,
                    'params_sha256' => $this->parametersHash($parameters),
                    'summary_json' => json_encode($summary, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
                    'expires_at_epoch' => $expires,
                ]);
                if (LegacyConfig::bool('MCP_AUTO_EXECUTE_APPROVALS_ENABLED', false)) {
                    McpApprovedExecution::capture($id, $toolName, $parameters, $clientId, $executionData);
                }
                return ['approval_id' => $id, 'approval_url' => LegacyConfig::appUrl() . '/mcp-approval.php?id=' . $id,
                    'expires_at_epoch' => $expires, 'status' => 'pending',
                    'executes_after_approval' => LegacyConfig::bool('MCP_AUTO_EXECUTE_APPROVALS_ENABLED', false),
                    'next_step' => LegacyConfig::bool('MCP_AUTO_EXECUTE_APPROVALS_ENABLED', false)
                        ? 'Apresente o link. Ao aprovar, a Grupizo encaminha a operação automaticamente ao worker. Não chame a ferramenta de execução; consulte grupizo_operation_status com approvalId. Não afirme conclusão antes de confirmar o resultado.'
                        : 'Após aprovação, conclua com a ferramenta de execução e os mesmos parâmetros.'];
            },
            'mcp_operation_prepared',
            ['resource_type' => 'operation_approval']
        );
        if (($result['status'] ?? null) === 'pending'
            && app(McpTemporaryTestConsent::class)->apply($context, $clientId, $toolName, $parameters, $result['approval_id'])) {
            $result['status'] = 'approved';
            $persisted = $this->forUser($result['approval_id'], $context->userId());
            if (is_array($persisted)) {
                $result['expires_at_epoch'] = (int)$persisted['expires_at_epoch'];
            }
            $result['approval_source'] = 'temporary_test_delegation';
            $result['next_step'] = 'Autorização temporária restrita de teste aplicada. Consulte o status; não repita a execução.';
        }
        return $result;
    }

    /** @return array<string,mixed>|false */
    public function forUser(string $approvalId, int $userId): array|false
    {
        if (preg_match('/^[a-f0-9]{48}$/D', $approvalId) !== 1) {
            return false;
        }
        $statement = LegacyDb::connection()->prepare(
            'SELECT p.*, a.client_name AS application_name, a.oauth_client_id, c.name AS client_name '
            . 'FROM mcp_operation_approvals AS p '
            . 'INNER JOIN mcp_authorizations AS a ON a.id = p.authorization_id AND a.revoked_at IS NULL '
            . 'INNER JOIN clients AS c ON c.id = p.client_id '
            . 'INNER JOIN effective_client_access AS eca ON eca.client_id = p.client_id AND eca.user_id = :access_user_id '
            . 'WHERE p.id = :id AND p.user_id = :owner_user_id LIMIT 1'
        );
        $statement->execute(['id' => $approvalId, 'access_user_id' => $userId, 'owner_user_id' => $userId]);
        return $statement->fetch();
    }

    /** @param null|array<mixed> $testDelegation */
    public function decide(string $approvalId, int $userId, bool $approve, ?array $testDelegation = null): void
    {
        if (!LegacyConfig::bool('MCP_WRITE_APPROVALS_ENABLED', false)) {
            throw new DomainException('Confirmações MCP desativadas.');
        }
        $pdo = LegacyDb::connection();
        LegacyDb::begin();
        try {
            $request = $this->forUser($approvalId, $userId);
            if ($approve && is_array($request) && in_array($request['status'], ['approved','consumed'], true)
                && LegacyConfig::bool('MCP_AUTO_EXECUTE_APPROVALS_ENABLED', false)
                && is_array(McpApprovedExecution::row($approvalId))) {
                LegacyDb::commit();
                return; // Browser retry cannot enqueue another operation.
            }
            if (!is_array($request) || (string) $request['status'] !== 'pending'
                || (int) $request['expires_at_epoch'] <= time()) {
                throw new DomainException('Solicitação expirada ou indisponível.');
            }
            $access = new McpAuthorizationRepository($pdo);
            if (!in_array((int) $request['client_id'], $access->authorizedClientIds(
                (int) $request['authorization_id'],
                $userId,
                (string) $request['scope']
            ), true)) {
                throw new DomainException('Permissão ou cliente não autorizado.');
            }
            $update = $pdo->prepare('UPDATE mcp_operation_approvals SET status = :new_status, decided_at = CURRENT_TIMESTAMP '
                . 'WHERE id = :id AND user_id = :user_id AND status = :old_status AND expires_at_epoch > :now');
            $update->execute(['new_status' => $approve ? 'approved' : 'denied', 'id' => $approvalId,
                'user_id' => $userId, 'old_status' => 'pending', 'now' => time()]);
            if ($update->rowCount() !== 1) {
                throw new DomainException('Esta solicitação já foi decidida.');
            }
            app(AuditLogger::class)->recordStrict($approve ? 'mcp_operation_approved' : 'mcp_operation_denied', $userId, [
                'client_id' => (int) $request['client_id'], 'resource_type' => 'operation_approval',
                'mcp_grant_id' => (int) $request['authorization_id'], 'mcp_tool' => (string) $request['tool_name'],
                'mcp_approval_hash' => hash('sha256', $approvalId),
                'approval_source' => $testDelegation === null ? 'authenticated_web' : 'temporary_test_delegation',
                'test_delegation_expires_at' => $testDelegation['expires_at'] ?? null,
            ]);
            if ($approve && LegacyConfig::bool('MCP_AUTO_EXECUTE_APPROVALS_ENABLED', false)) {
                McpApprovedExecution::queue($approvalId);
            }
            LegacyDb::commit();
        } catch (Throwable $exception) {
            if ($pdo->inTransaction()) {
                LegacyDb::rollBack();
            }
            throw $exception;
        }
        if ($approve && LegacyConfig::bool('MCP_AUTO_EXECUTE_APPROVALS_ENABLED', false)) {
            app(WorkerRuntime::class)->signal('mcp-write', $approvalId);
        }
    }

    /**
     * Must run in the same transaction as the external operation and its audit entry.
     * @param array<mixed> $parameters
     */
    public function consume(McpTokenContext $context, string $approvalId, int $clientId, string $scope, string $toolName, array $parameters): void
    {
        if (!LegacyConfig::bool('MCP_WRITE_APPROVALS_ENABLED', false)) {
            throw new DomainException('Confirmações MCP desativadas.');
        }
        $context->requireClient($clientId, $scope);
        $pdo = LegacyDb::connection();
        if (!$pdo->inTransaction()) {
            throw new LogicException('A aprovação precisa ser consumida na transação da operação.');
        }
        if (preg_match('/^[a-f0-9]{48}$/D', $approvalId) !== 1) {
            throw new DomainException('Aprovação inválida.');
        }
        $query = $pdo->prepare('SELECT authorization_id, user_id, client_id, scope, tool_name, params_sha256, status, expires_at_epoch '
            . 'FROM mcp_operation_approvals WHERE id = :id' . (LegacyDb::supportsForUpdate() ? ' FOR UPDATE' : ''));
        $query->execute(['id' => $approvalId]);
        $approval = $query->fetch();
        if (!is_array($approval) || (int) $approval['authorization_id'] !== $context->authorizationId()
            || (int) $approval['user_id'] !== $context->userId() || (int) $approval['client_id'] !== $clientId
            || (string) $approval['scope'] !== $scope || (string) $approval['tool_name'] !== $toolName
            || (string) $approval['status'] !== 'approved' || (int) $approval['expires_at_epoch'] <= time()
            || !hash_equals((string) $approval['params_sha256'], $this->parametersHash($parameters))) {
            throw new DomainException('Aprovação inexistente, expirada, utilizada ou divergente.');
        }
        $update = $pdo->prepare('UPDATE mcp_operation_approvals SET status = :new_status, consumed_at = CURRENT_TIMESTAMP '
            . 'WHERE id = :id AND status = :old_status');
        $update->execute(['new_status' => 'consumed', 'id' => $approvalId, 'old_status' => 'approved']);
        if ($update->rowCount() !== 1) {
            throw new DomainException('Aprovação já utilizada.');
        }
    }

    /** @param array<string,mixed> $parameters */
    private function parametersHash(array $parameters): string
    {
        return hash('sha256', json_encode($parameters, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
    }
}
