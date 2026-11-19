<?php

declare(strict_types=1);

namespace App\Domain\Mcp;

use App\Domain\Security\AuditLogger;
use App\Support\LegacyDb;
use DomainException;
use InvalidArgumentException;
use LogicException;
use Throwable;

/** Reserva, mutação e auditoria na mesma transação; repetição devolve o resultado persistido. */
final class McpIdempotency
{
    /**
     * @param array<string,mixed> $parameters
     * @param callable():array<string,mixed> $operation
     * @param array<string,mixed> $auditContext
     * @return array<string,mixed>
     */
    public function execute(
        McpTokenContext $context,
        int $clientId,
        string $scope,
        string $toolName,
        string $idempotencyKey,
        array $parameters,
        callable $operation,
        string $auditEvent,
        array $auditContext = [],
    ): array {
        if (preg_match('/^[A-Za-z0-9_-]{16,128}$/D', $idempotencyKey) !== 1) {
            throw new InvalidArgumentException('A chave de idempotência deve ter 16 a 128 caracteres alfanuméricos, hífen ou sublinhado.');
        }
        $context->requireClient($clientId, $scope);
        $hash = hash('sha256', json_encode($parameters, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
        $pdo = LegacyDb::connection();
        if ($pdo->inTransaction()) {
            throw new LogicException('A operação MCP não pode iniciar dentro de outra transação.');
        }
        LegacyDb::begin();
        try {
            $context->requireClient($clientId, $scope);
            $params = [
                'authorization_id' => $context->authorizationId(), 'client_id' => $clientId,
                'tool_name' => $toolName, 'idempotency_key' => $idempotencyKey, 'params_sha256' => $hash,
            ];
            $insert = $pdo->prepare(
                'INSERT'
                . ' INTO mcp_write_idempotency (authorization_id, client_id, tool_name, idempotency_key, params_sha256) '
                . 'VALUES (:authorization_id, :client_id, :tool_name, :idempotency_key, :params_sha256)'
                . ' ON CONFLICT (authorization_id, client_id, tool_name, idempotency_key) DO NOTHING'
            );
            $insert->execute($params);
            if ($insert->rowCount() === 0) {
                $lookup = $pdo->prepare(
                    'SELECT params_sha256, result_json FROM mcp_write_idempotency WHERE authorization_id = :authorization_id '
                    . 'AND client_id = :client_id AND tool_name = :tool_name AND idempotency_key = :idempotency_key'
                );
                $lookup->execute(array_diff_key($params, ['params_sha256' => true]));
                $previous = $lookup->fetch();
                if (!is_array($previous) || !hash_equals((string) $previous['params_sha256'], $hash)) {
                    throw new DomainException('Esta chave de idempotência já foi usada com outros parâmetros.');
                }
                if (!is_string($previous['result_json'] ?? null)) {
                    throw new DomainException('A operação anterior ainda não possui resultado confirmado. Consulte o recurso antes de repetir.');
                }
                $result = json_decode($previous['result_json'], true, 16, JSON_THROW_ON_ERROR);
                if (!is_array($result)) {
                    throw new DomainException('Resultado anterior inválido.');
                }
                LegacyDb::commit();
                return $result;
            }
            $result = $operation();
            app(AuditLogger::class)->recordStrict($auditEvent, $context->userId(), [
                'client_id' => $clientId, 'mcp_tool' => $toolName,
                'mcp_grant_id' => $context->authorizationId(),
                'mcp_app_hash' => hash('sha256', $context->oauthClientId()),
                'mcp_request_hash' => hash('sha256', $idempotencyKey),
                'resource_id' => $result['asset_id'] ?? $result['draft_id'] ?? $result['report_id'] ?? $result['campaign_id'] ?? $result['contact_id'] ?? $result['tag_id'] ?? null,
                ...$auditContext,
            ]);
            $save = $pdo->prepare(
                'UPDATE mcp_write_idempotency SET result_json = :result_json '
                . 'WHERE authorization_id = :authorization_id AND client_id = :client_id '
                . 'AND tool_name = :tool_name AND idempotency_key = :idempotency_key'
            );
            $save->execute([
                'result_json' => json_encode($result, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
                'authorization_id' => $context->authorizationId(), 'client_id' => $clientId,
                'tool_name' => $toolName, 'idempotency_key' => $idempotencyKey,
            ]);
            LegacyDb::commit();
            return $result;
        } catch (Throwable $exception) {
            if ($pdo->inTransaction()) {
                LegacyDb::rollBack();
            }
            throw $exception;
        }
    }
}
