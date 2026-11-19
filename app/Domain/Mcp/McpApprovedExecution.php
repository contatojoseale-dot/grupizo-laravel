<?php

declare(strict_types=1);

namespace App\Domain\Mcp;

use App\Domain\Campaigns\CampaignOperationalState;
use App\Domain\Security\AuditLogger;
use App\Support\LegacyConfig;
use App\Support\LegacyDb;
use DomainException;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;
use LogicException;
use PDO;
use ReflectionMethod;
use ReflectionNamedType;
use Throwable;

/** Durable hand-off after human consent. Reuses the existing tool implementations and ledgers. */
final class McpApprovedExecution
{
    public function __construct(private McpTokenContext $context)
    {
    }

    /** @return array<mixed> */
    public static function handlers(): array
    {
        return [
            'grupizo_campaign_schedule_create' => [McpScheduleCreation::class, 'create'],
            'grupizo_campaign_schedule_content_create' => [McpScheduleCreation::class, 'createContent'],
            'grupizo_campaign_schedule_edit' => [McpScheduleEditTools::class, 'edit'],
            'grupizo_campaign_schedule_routes_edit' => [McpScheduleRouteTools::class, 'edit'],
            'grupizo_campaign_schedule_reschedule' => [McpScheduleTools::class, 'reschedule'],
            'grupizo_campaign_schedule_cancel' => [McpScheduleTools::class, 'cancel'],
            'grupizo_campaign_send_execute' => [McpCampaignBroadcastTools::class, 'execute'],
            'grupizo_poll_send' => [McpPollSendTools::class, 'send'],
            'grupizo_campaign_broadcast_revoke' => [McpBroadcastActionTools::class, 'revoke'],
            'grupizo_campaign_broadcast_retry' => [McpBroadcastActionTools::class, 'retry'],
            'grupizo_community_text_send' => [McpCommunityTextSendTools::class, 'send'],
            'grupizo_group_message_send' => [McpDirectMessageTools::class, 'groupSend'],
            'grupizo_contact_message_send' => [McpDirectMessageTools::class, 'contactSend'],
            'grupizo_community_create' => [McpCommunityProvisionTools::class, 'create'],
            'grupizo_community_import' => [McpCommunityProvisionTools::class, 'import'],
            'grupizo_group_create' => [McpGroupProvisionTools::class, 'create'],
            'grupizo_group_import' => [McpGroupProvisionTools::class, 'import'],
            'grupizo_campaign_community_unlink' => [McpCommunityTools::class, 'unlink'],
            'grupizo_group_photo_update' => [McpGroupPhotoTools::class, 'update'],
            'grupizo_group_photo_recover' => [McpGroupPhotoTools::class, 'recover'],
            'grupizo_community_permissions_update' => [McpCommunityPermissionTools::class, 'update'],
            'grupizo_campaign_community_configuration_update' => [McpCommunityConfigurationTools::class, 'update'],
            'grupizo_campaign_community_configuration_recover' => [McpCommunityConfigurationTools::class, 'recover'],
            'grupizo_campaign_model_update' => [McpCampaignModelTools::class, 'update'],
            'grupizo_campaign_welcome_update' => [McpWelcomeTools::class, 'update'],
            'grupizo_campaign_numbers_assign' => [McpCampaignNumberAdditionTools::class, 'assign'],
            'grupizo_campaign_numbers_remove' => [McpCampaignNumberRemovalTools::class, 'remove'],
            'grupizo_campaign_contacts_sync' => [McpContactSyncTools::class, 'execute'],
            'grupizo_campaign_delete' => [McpCampaignDeletionTools::class, 'execute'],
            'grupizo_contacts_import' => [McpContactImportTools::class, 'import'],
            'grupizo_contacts_tag_bulk' => [McpContactTagTools::class, 'execute'],
            'grupizo_contact_delete' => [McpWriteTools::class, 'contactDelete'],
            'grupizo_automation_activate' => [McpWriteTools::class, 'automationActivate'],
            'grupizo_blocklist_add' => [McpBlacklistTools::class, 'add'],
            'grupizo_blocklist_remove' => [McpBlacklistTools::class, 'remove'],
        ];
    }

    /**
     * Explicit adapters for the approved snapshots; never infer parameters from resource labels.
     * @param array<mixed> $extra
     * @param array<mixed> $params
     * @return array<mixed>
     */
    public static function arguments(string $tool, array $params, int $clientId, string $approvalId, array $extra = []): array
    {
        $handler = self::handlers()[$tool] ?? throw new LogicException('Automatic approval handler missing.');
        $values = $params;
        foreach ($params as $key => $value) {
            $camel = lcfirst(str_replace(' ', '', ucwords(str_replace('_', ' ', $key))));
            $values[$camel] = $value;
        }
        if (isset($params['expected'])) {
            $values['expectedState'] = $params['expected'];
        }
        if ($tool === 'grupizo_poll_send') {
            $values['allowMultiple'] = $params['selectableCount'] > 1;
        }
        if ($tool === 'grupizo_blocklist_add') {
            $values['phoneNormalized'] = $params['normalized'];
        }
        if (str_starts_with($tool, 'grupizo_blocklist_')) {
            $values['accountClientIds'] = $params['clientIds'];
        }
        if (in_array($tool, ['grupizo_group_message_send','grupizo_contact_message_send'], true)) {
            $values[$tool === 'grupizo_group_message_send' ? 'groupId' : 'contactId'] = $params['targetId'];
        }
        if ($tool === 'grupizo_campaign_contacts_sync') {
            $values['snapshot'] = $params['communities'];
        }
        if ($tool === 'grupizo_campaign_schedule_routes_edit') {
            $values['destinations'] = array_map(static fn (array $t): array => [
                'communityInstanceId' => $t['community_instance_id'], 'whatsappAccountId' => $t['whatsapp_account_id']], $params['new']);
        }
        if ($tool === 'grupizo_campaign_community_configuration_update') {
            $values['campaignId'] = $params['snapshot']['campaign_id'];
            $values['preparedConfiguration'] = $params;
        }
        // Raw image bytes/settings are not present in the approval hash. Preserve them
        // privately; the original executor validates their hashes against that approval.
        if ($tool === 'grupizo_group_photo_update') {
            $values['imageBase64'] = $extra['imageBase64'] ?? null;
        }
        if ($tool === 'grupizo_campaign_welcome_update') {
            $values['settings'] = $extra['settings'] ?? null;
        }
        $values['clientId'] = $clientId;
        $values['approvalId'] = $approvalId;
        $args = [];
        foreach ((new ReflectionMethod(...$handler))->getParameters() as $parameter) {
            $key = $parameter->getName();
            if (!array_key_exists($key, $values)) {
                if (!$parameter->isDefaultValueAvailable()) {
                    throw new LogicException('Missing approved argument: '.$tool.'.'.$key);
                }
                $values[$key] = $parameter->getDefaultValue();
            }
            $value = $values[$key];
            $type = $parameter->getType();
            if ($type instanceof ReflectionNamedType && !(($value === null && $type->allowsNull())
                || ($type->getName() === 'int' && is_int($value)) || ($type->getName() === 'string' && is_string($value))
                || ($type->getName() === 'bool' && is_bool($value)) || ($type->getName() === 'array' && is_array($value)))) {
                throw new LogicException('Invalid approved argument: '.$tool.'.'.$key);
            }
            $args[$key] = $value;
        }
        return $args;
    }

    /**
     * @param array<mixed> $extra
     * @param array<mixed> $params
     */
    public static function capture(string $id, string $tool, array $params, int $clientId, array $extra): void
    {
        $args = self::arguments($tool, $params, $clientId, $id, $extra);
        $json = json_encode($args, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
        $campaignId = $args['campaignId'] ?? $params['campaignId'] ?? null;
        $jid = $params['entity_jid'] ?? $params['expected']['entity_jid'] ?? null;
        LegacyDb::connection()->prepare('INSERT INTO mcp_approved_executions (approval_id,campaign_id,entity_jid,arguments_json,arguments_sha256) VALUES (?,?,?,?,?)')
            ->execute([$id, $campaignId, $jid, $json, hash('sha256', $json)]);
    }

    public static function queue(string $id): void
    {
        $pdo = LegacyDb::connection();
        $query = $pdo->prepare('SELECT campaign_id,entity_jid FROM mcp_approved_executions WHERE approval_id=?');
        $query->execute([$id]);
        $row = $query->fetch();
        if (!is_array($row)) {
            return;
        } // Legacy approvals never gain automatic execution.
        $campaigns = $row['campaign_id'] === null ? [] : [(int)$row['campaign_id']];
        if (is_string($row['entity_jid'])) {
            $q = $pdo->prepare('SELECT campaign_id FROM campaign_community_instances WHERE community_jid=? UNION SELECT campaign_id FROM campaign_group_instances WHERE group_jid=?');
            $q->execute([$row['entity_jid'],$row['entity_jid']]);
            $campaigns = array_merge($campaigns, array_map('intval', $q->fetchAll(PDO::FETCH_COLUMN)));
        }
        $campaigns = array_unique($campaigns);
        sort($campaigns, SORT_NUMERIC);
        foreach ($campaigns as $campaignId) {
            app(CampaignOperationalState::class)->requireOperational($pdo, $campaignId);
        }
        $pdo->prepare("UPDATE mcp_approved_executions SET status='queued',updated_at=CURRENT_TIMESTAMP WHERE approval_id=? AND status='awaiting_approval'")->execute([$id]);
    }

    /** @return array<mixed> */
    public static function pending(): array
    {
        if (!LegacyConfig::bool('MCP_AUTO_EXECUTE_APPROVALS_ENABLED', false)) {
            return [];
        }
        return LegacyDb::connection()->query("SELECT approval_id FROM mcp_approved_executions WHERE status IN ('queued','processing') ORDER BY updated_at LIMIT 20")->fetchAll(PDO::FETCH_COLUMN);
    }

    /** A session advisory lock survives inner commits and is released on process death. */
    public static function processOne(string $id): void
    {
        if (!LegacyConfig::bool('MCP_AUTO_EXECUTE_APPROVALS_ENABLED', false)) {
            return;
        }
        $pdo = LegacyDb::connection();
        $lockId = (int) hexdec(substr(hash('sha256', 'mcp-approval:'.$id), 0, 15));
        if (!LegacyDb::isPostgreSql()) {
            throw new LogicException('Automatic approval worker requires PostgreSQL session locks.');
        }
        $lock = $pdo->prepare('SELECT pg_try_advisory_lock(?)');
        $lock->execute([$lockId]);
        if (!$lock->fetchColumn()) {
            return;
        }
        try {
            $row = self::row($id);
            if (!is_array($row) || !in_array($row['execution_status'], ['queued','processing'], true)) {
                return;
            }
            if ($row['status'] === 'consumed') {
                self::finish($id, 'submitted', null, 'receipt_recovery');
                return;
            }
            if ($row['execution_status'] === 'processing') {
                // The old process died without a durable receipt. Never blindly rerun.
                self::finish($id, 'uncertain', null, 'interrupted_before_receipt');
                return;
            }
            if ($row['status'] !== 'approved') {
                self::finish($id, 'failed', null, 'approval_unavailable');
                return;
            }
            $pdo->prepare("UPDATE mcp_approved_executions SET status='processing',updated_at=CURRENT_TIMESTAMP WHERE approval_id=? AND status='queued'")->execute([$id]);
            try {
                if ((int)$row['expires_at_epoch'] <= time()) {
                    throw new DomainException('Aprovação expirada. Prepare e aprove novamente.');
                }
                $repo = new McpAuthorizationRepository($pdo);
                $context = new McpTokenContext((int)$row['user_id'], (int)$row['authorization_id'], $repo, null, (string)$row['oauth_client_id']);
                $context->requireClient((int)$row['client_id'], (string)$row['scope']);
                $json = (string)$row['arguments_json'];
                if (!hash_equals((string)$row['arguments_sha256'], hash('sha256', $json))) {
                    throw new DomainException('Parâmetros de execução divergentes.');
                }
                $args = json_decode($json, true, 64, JSON_THROW_ON_ERROR);
                if (($args['approvalId'] ?? null) !== $id || (isset($args['clientId']) && $args['clientId'] !== (int)$row['client_id'])) {
                    throw new DomainException('Identidade da operação divergente.');
                }
                [$class, $method] = self::handlers()[$row['tool_name']] ?? throw new LogicException('Unknown approval handler.');
                $result = (new $class($context))->$method(...$args);
                self::finish($id, 'submitted', $result, null);
            } catch (Throwable $error) {
                if ($pdo->inTransaction()) {
                    LegacyDb::rollBack();
                }
                $current = self::row($id);
                $consumed = is_array($current) && $current['status'] === 'consumed';
                self::finish(
                    $id,
                    $consumed ? 'submitted' : ($error instanceof DomainException || $error instanceof InvalidArgumentException || $error instanceof \Mcp\Exception\ToolCallException ? 'failed' : 'uncertain'),
                    null,
                    $consumed ? 'receipt_recovery' : 'execution_rejected_or_unconfirmed',
                    !$consumed && ($error instanceof DomainException || $error instanceof InvalidArgumentException || $error instanceof \Mcp\Exception\ToolCallException)
                        ? $error->getMessage() : null
                );
                Log::warning('MCP approved execution: '.hash('sha256', $id).' '.$error::class);
            }
        } finally {
            $pdo->prepare('SELECT pg_advisory_unlock(?)')->execute([$lockId]);
        }
    }

    /** @param null|array<mixed> $result */
    private static function finish(string $id, string $status, ?array $result, ?string $error, ?string $message = null): void
    {
        $pdo = LegacyDb::connection();
        LegacyDb::begin();
        try {
            $pdo->prepare('UPDATE mcp_approved_executions SET status=?,result_json=?,error_code=?,error_message=?,updated_at=CURRENT_TIMESTAMP WHERE approval_id=?')
                ->execute([$status, $result === null ? null : json_encode($result, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE), $error, $message, $id]);
            $row = self::row($id);
            app(AuditLogger::class)->recordStrict('mcp_approved_execution_'.$status, (int)$row['user_id'], ['client_id' => (int)$row['client_id'],
                'mcp_tool' => $row['tool_name'],'mcp_approval_hash' => hash('sha256', $id),'mcp_grant_id' => (int)$row['authorization_id']]);
            LegacyDb::commit();
        } catch (Throwable $error) {
            if ($pdo->inTransaction()) {
                LegacyDb::rollBack();
            } throw $error;
        }
    }

    /** @return array<mixed>|false */
    public static function row(string $id): array|false
    {
        $q = LegacyDb::connection()->prepare('SELECT p.*,e.status AS execution_status,e.arguments_json,e.arguments_sha256,e.result_json,e.error_code,e.error_message,a.oauth_client_id '
            .'FROM mcp_approved_executions e JOIN mcp_operation_approvals p ON p.id=e.approval_id JOIN mcp_authorizations a ON a.id=p.authorization_id WHERE p.id=?');
        $q->execute([$id]);
        return $q->fetch();
    }

    /**
     * Pure observation: never queues, claims, dispatches or retries an operation.
     * @return array<mixed>
     */
    public function status(string $approvalId): array
    {
        $row = self::row($approvalId);
        // Read-only: the same person through the same app may follow an operation after reconnecting the
        // connector (a new authorization). Another user or another app never sees it.
        if (!is_array($row) || (int)$row['user_id'] !== $this->context->userId()
            || ((int)$row['authorization_id'] !== $this->context->authorizationId()
                && !hash_equals((string)$row['oauth_client_id'], $this->context->oauthClientId()))) {
            throw new \Mcp\Exception\ToolCallException('Operação não encontrada.');
        }
        $this->context->requireClient((int)$row['client_id'], (string)$row['scope']);
        // Observe the authoritative domain receipt after an explicit recovery.
        // Retain dispatch history; this projection never retries or mutates anything.
        if ($row['tool_name'] === 'grupizo_campaign_schedule_cancel' && $row['status'] === 'consumed') {
            $receipt = app(McpScheduleCancellation::class)->byApproval($approvalId);
            if (is_array($receipt) && (int)$receipt['authorization_id'] === (int)$row['authorization_id']
                && (int)$receipt['user_id'] === (int)$row['user_id']
                && (int)$receipt['client_id'] === (int)$row['client_id']) {
                $domainStatus = match ($receipt['status']) {
                    'completed' => $receipt['connector_status'] === 'cancelled' ? 'cancelled' : 'pending_confirmation',
                    'rejected' => 'not_cancelled', default => 'pending_confirmation',
                };
                return ['approval_id' => $approvalId,'tool' => $row['tool_name'],'approval_status' => $row['status'],
                    'execution_status' => 'submitted','dispatch_status' => $row['execution_status'],
                    'previous_error_code' => $row['error_code'],'error_code' => null,'error_message' => null,
                    'result' => ['client_id' => (int)$receipt['client_id'],'campaign_id' => (int)$receipt['campaign_id'],
                        'schedule_id' => (int)$receipt['schedule_id'],'schedule_type' => $receipt['schedule_type'],
                        'status' => $domainStatus,'connector_status' => $receipt['connector_status']],
                    'next_step' => $domainStatus === 'cancelled' ? 'Cancelamento confirmado pelo conector. Nenhuma nova chamada é necessária.'
                        : 'Consulte novamente este status. Não repita a operação de cancelamento.'];
            }
        }
        return ['approval_id' => $approvalId,'tool' => $row['tool_name'],'approval_status' => $row['status'],
            'execution_status' => $row['execution_status'],'error_code' => $row['error_code'],
            'error_message' => $row['error_message'],
            'result' => $row['result_json'] === null ? null : json_decode($row['result_json'], true),
            'next_step' => $row['execution_status'] === 'submitted' ? 'Operação encaminhada. Consulte o status específico com os IDs do resultado; submitted não significa envio ou entrega concluídos.'
                : 'Não execute novamente. Aguarde o worker; em failed/uncertain consulte a Grupizo antes de preparar outra operação.'];
    }
}
