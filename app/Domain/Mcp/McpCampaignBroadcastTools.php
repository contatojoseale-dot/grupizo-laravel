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
use PDO;
use RuntimeException;
use Throwable;

/** A campaign broadcast is one durable operation with durable per-community targets. */
final class McpCampaignBroadcastTools
{
    private Closure $queue;
    private Closure $operationStatus;
    private Closure $connectionStatus;

    public function __construct(
        private McpTokenContext $context,
        ?Closure $queue = null,
        ?Closure $operationStatus = null,
        ?Closure $connectionStatus = null
    ) {
        $this->queue = $queue ?? static fn (
            string $connectionId,
            array $communityIds,
            string $message,
            bool $disableReplies,
            array $routes,
            string $operationId,
            ?array $content = null,
            ?string $assetPath = null
        ): ?array =>
            ($content['type'] ?? null) === 'poll'
                ? app(WhatsAppConnector::class)->queueCommunityPoll($connectionId, $communityIds, $content['question'], $content['options'], $content['selectable_count'], $routes, $operationId)
                : app(WhatsAppConnector::class)->queueCommunityBroadcast(
                    $connectionId,
                    $communityIds,
                    $message,
                    ($content['type'] ?? null) === 'image' ? $assetPath : null,
                    $disableReplies,
                    ($content['type'] ?? null) === 'audio' ? $assetPath : null,
                    $routes,
                    $operationId,
                    $content['asset_sha256'] ?? null
                );
        $this->operationStatus = $operationStatus ?? static fn (string $connectionId, string $operationId): ?array =>
            app(WhatsAppConnector::class)->broadcastOperationStatus($connectionId, $operationId);
        $this->connectionStatus = $connectionStatus ?? static fn (string $connectionId): ?array =>
            app(WhatsAppConnector::class)->connectionStatus($connectionId);
    }

    /**
     * @param list<int> $communityInstanceIds
     * @return array<mixed>
     * @param null|array<mixed> $content
     */
    public function prepare(
        int $clientId,
        int $campaignId,
        string $message,
        array $communityInstanceIds,
        bool $disableReplies,
        string $idempotencyKey,
        ?array $content = null
    ): array {
        $content = $this->content($clientId, $content, $message, $disableReplies);
        $preview = $this->preview($clientId, $campaignId, $message, $communityInstanceIds, $content);
        $params = self::parameters($campaignId, $preview, $disableReplies);
        if ($content !== null) {
            $params['content'] = $content;
        }
        $senders = array_map(static fn (array $account): string => (string) $account['display_name']
            . ' (' . $account['connection_id'] . ')', $preview['senders']);
        $prepared = app(McpApprovals::class)->prepare(
            $this->context,
            $clientId,
            McpScopes::SEND_BROADCASTS,
            'grupizo_campaign_send_execute',
            $params,
            ['action_key' => 'campaign_broadcast_send', 'resource' => 'Campanha #' . $campaignId . ' · '
                . $preview['target_count'] . ' comunidade(s) · emissores: ' . implode(', ', $senders),
                'message' => $preview['message'] . ($content === null ? '' : ' · '.$content['type'].' · SHA-256 '.app(McpContentSnapshot::class)->hash($content)),
                'destinations' => array_column($preview['communities'], 'name')],
            $idempotencyKey
        );
        return [...$prepared, 'campaign_id' => $campaignId, 'target_count' => $preview['target_count'],
            'communities' => $preview['communities'], 'senders' => $preview['senders']];
    }

    /**
     * @param list<int> $communityInstanceIds
     * @return array<mixed>
     * @param null|array<mixed> $content
     */
    public function execute(
        int $clientId,
        int $campaignId,
        string $message,
        array $communityInstanceIds,
        bool $disableReplies,
        string $approvalId,
        ?array $content = null
    ): array {
        // Replays validate the canonical parameters but do not require media to
        // remain available after an already initiated external operation.
        $content = $content === null ? null : self::canonical($content, $message, $disableReplies);
        $existing = self::byApproval($approvalId);
        if (is_array($existing)) {
            $this->context->requireClient($clientId, McpScopes::SEND_BROADCASTS);
            $this->assertOwned($existing, $clientId, $campaignId);
            $input = self::input($campaignId, $message, $communityInstanceIds, $disableReplies, $content);
            if (!hash_equals((string) $existing['request_sha256'], self::hash($input))) {
                throw new DomainException('Parâmetros do disparo diferentes dos aprovados.');
            }
        } else {
            $content = $this->content($clientId, $content, $message, $disableReplies);
            $preview = $this->preview($clientId, $campaignId, $message, $communityInstanceIds, $content);
            $params = self::parameters($campaignId, $preview, $disableReplies);
            if ($content !== null) {
                $params['content'] = $content;
            }
            $pdo = LegacyDb::connection();
            LegacyDb::begin();
            try {
                app(McpApprovals::class)->consume(
                    $this->context,
                    $approvalId,
                    $clientId,
                    McpScopes::SEND_BROADCASTS,
                    'grupizo_campaign_send_execute',
                    $params
                );
                // Re-read under the campaign lock inside createBroadcast. The approved
                // sender set is checked again before assigning target routes.
                $live = $this->preview($clientId, $campaignId, $message, $communityInstanceIds, $content);
                if ($live['senders'] !== $preview['senders'] || $live['communities'] !== $preview['communities']) {
                    throw new DomainException('Destinos ou emissores mudaram. Prepare o disparo novamente.');
                }
                $instances = app(CampaignRepository::class)->activeCommunityInstancesForBroadcast(
                    $campaignId,
                    $this->context->userId(),
                    $params['communityInstanceIds']
                );
                $campaign = app(CampaignRepository::class)->forUser($campaignId, $this->context->userId());
                if (!is_array($campaign) || (int) $campaign['client_id'] !== $clientId) {
                    throw new DomainException('Campanha não autorizada.');
                }
                app(CampaignWhatsAppAccountRepository::class)->ensurePrimaryAccount(
                    $pdo,
                    $campaignId,
                    (int) $campaign['whatsapp_account_id']
                );
                $path = $content === null ? null : $this->asset($clientId, $content);
                $broadcastId = app(CampaignRepository::class)->createBroadcast(
                    $campaignId,
                    $this->context->userId(),
                    $preview['message'],
                    ($content['type'] ?? null) === 'image' ? $path : null,
                    'now',
                    'draft',
                    null,
                    $instances,
                    $disableReplies,
                    ($content['type'] ?? null) === 'poll' ? $content['options'] : null,
                    ($content['type'] ?? null) === 'poll' ? $content['selectable_count'] : null,
                    ($content['type'] ?? null) === 'audio' ? $path : null
                );
                $insert = $pdo->prepare('INSERT INTO mcp_broadcast_sends '
                    . '(approval_id,authorization_id,user_id,client_id,campaign_id,broadcast_id,params_sha256,request_sha256,approved_senders_json,operation_id) '
                    . 'VALUES (:approval_id,:authorization_id,:user_id,:client_id,:campaign_id,:broadcast_id,:params_sha256,:request_sha256,:approved_senders_json,:operation_id)');
                $insert->execute(['approval_id' => $approvalId, 'authorization_id' => $this->context->authorizationId(),
                    'user_id' => $this->context->userId(), 'client_id' => $clientId, 'campaign_id' => $campaignId,
                    'broadcast_id' => $broadcastId, 'params_sha256' => self::hash($params),
                    'request_sha256' => self::hash(self::input($campaignId, $message, $communityInstanceIds, $disableReplies, $content)),
                    'approved_senders_json' => json_encode($preview['senders'], JSON_THROW_ON_ERROR),
                    'operation_id' => 'campaign-broadcast-' . $broadcastId]);
                if ($content !== null) {
                    $pdo->prepare('UPDATE mcp_broadcast_sends SET approved_content_json=? WHERE approval_id=?')
                        ->execute([json_encode($content, JSON_THROW_ON_ERROR),$approvalId]);
                }
                app(AuditLogger::class)->recordStrict('mcp_campaign_broadcast_requested', $this->context->userId(), [
                    'client_id' => $clientId, 'resource_type' => 'broadcast', 'resource_id' => $broadcastId,
                    'mcp_tool' => 'grupizo_campaign_send_execute', 'mcp_grant_id' => $this->context->authorizationId(),
                    'mcp_approval_hash' => hash('sha256', $approvalId), 'target_count' => count($instances)]);
                LegacyDb::commit();
            } catch (Throwable $error) {
                if ($pdo->inTransaction()) {
                    LegacyDb::rollBack();
                }
                // A competing request may have consumed this exact approval.
                // Join its persisted intent only when owner and parameters match.
                $saved = self::byApproval($approvalId);
                if (!is_array($saved)) {
                    throw $error;
                }
                $this->context->requireClient($clientId, McpScopes::SEND_BROADCASTS);
                $this->assertOwned($saved, $clientId, $campaignId);
                if (!hash_equals((string)$saved['request_sha256'], self::hash(self::input($campaignId, $message, $communityInstanceIds, $disableReplies, $content)))) {
                    throw $error;
                }
            }
        }
        app(WorkerRuntime::class)->signal('mcp-write', $approvalId);
        return $this->advance($approvalId, false);
    }

    /**
     * Existing ledger is the outbox; requests and status never dispatch.
     * @return array<mixed>
     */
    public static function pending(int $limit = 20): array
    {
        $q = LegacyDb::connection()->prepare("SELECT approval_id FROM mcp_broadcast_sends WHERE status IN ('pending_routing','ready','dispatching','uncertain') ORDER BY created_at LIMIT :limit");
        $q->bindValue(':limit', max(1, min(100, $limit)), PDO::PARAM_INT);
        $q->execute();
        return $q->fetchAll(PDO::FETCH_COLUMN);
    }

    /** @return array<mixed> */
    public static function processOne(
        string $approvalId,
        ?Closure $queue = null,
        ?Closure $operationStatus = null,
        ?Closure $connectionStatus = null
    ): array {
        $row = self::byApproval($approvalId);
        if (!is_array($row)) {
            throw new DomainException('Disparo não encontrado.');
        }
        $context = new McpTokenContext(
            (int)$row['user_id'],
            (int)$row['authorization_id'],
            new McpAuthorizationRepository(LegacyDb::connection()),
            [McpScopes::SEND_BROADCASTS]
        );
        return (new self($context, $queue, $operationStatus, $connectionStatus))->advance($approvalId, true);
    }

    /**
     * GET-only status/reconciliation; does not assign a sender or create a connector job.
     * @return array<mixed>
     */
    public function status(int $clientId, string $approvalId): array
    {
        $this->context->requireClient($clientId, McpScopes::SEND_BROADCASTS);
        $row = self::byApproval($approvalId);
        if (!is_array($row)) {
            throw new DomainException('Disparo não encontrado.');
        }
        $this->assertOwned($row, $clientId, (int) $row['campaign_id']);
        return $this->advance($approvalId, false);
    }

    /** @return array<string,mixed> */
    private function advance(string $approvalId, bool $mayDispatch): array
    {
        $row = self::byApproval($approvalId);
        if (!is_array($row)) {
            throw new DomainException('Disparo não encontrado.');
        }
        // A consented operation is not a license to start a new external action
        // after the kill switch is turned off. Status remains GET-only below.
        $mayDispatch = $mayDispatch && LegacyConfig::bool('MCP_WRITE_BROADCAST_SEND_ENABLED', false)
            && LegacyConfig::bool('MCP_WRITE_APPROVALS_ENABLED', false);
        if ($mayDispatch && in_array($row['status'], ['pending_routing','ready'], true)) {
            $this->context->requireClient((int)$row['client_id'], McpScopes::SEND_BROADCASTS);
        }
        if ($row['status'] === 'pending_routing' && $mayDispatch) {
            try {
                $assignment = app(CampaignWhatsAppAccountRepository::class)->assignBroadcastTargets(
                    (int) $row['broadcast_id'],
                    (int) $row['campaign_id'],
                    $this->context->userId()
                );
                $routes = $assignment['routes'];
                if (!self::sameApprovedSenders($row, $routes)) {
                    throw new DomainException('Números emissores mudaram; disparo bloqueado.');
                }
                LegacyDb::connection()->prepare("UPDATE mcp_broadcast_sends SET status = 'ready', connection_id = :connection_id, "
                    . "routes_json = :routes_json, updated_at = CURRENT_TIMESTAMP WHERE approval_id = :id AND status = 'pending_routing'")
                    ->execute(['connection_id' => (string) $assignment['coordinator']['connection_id'],
                        'routes_json' => json_encode($routes, JSON_THROW_ON_ERROR), 'id' => $approvalId]);
            } catch (Throwable $error) {
                Log::warning('MCP broadcast routing pending: ' . $error::class);
                return self::result($row, 'pending_routing');
            }
            $row = self::byApproval($approvalId);
        }
        if (!is_array($row)) {
            throw new RuntimeException('Disparo indisponível.');
        }
        if ($row['status'] === 'ready' && $mayDispatch) {
            $routes = json_decode((string) $row['routes_json'], true, 32, JSON_THROW_ON_ERROR);
            if (!is_array($routes) || $routes === []) {
                throw new RuntimeException('Rotas do disparo inválidas.');
            }
            $this->assertRoutesCurrent($row, $routes);
            foreach (array_unique(array_merge(
                [(string) $row['connection_id']],
                array_map(static fn (array $route): string => (string) $route['connectionId'], $routes)
            )) as $connectionId) {
                $live = ($this->connectionStatus)($connectionId);
                if (!is_array($live) || ($live['status'] ?? null) !== 'connected') {
                    return self::result($row, 'waiting_for_connection');
                }
            }
            $claim = LegacyDb::connection()->prepare("UPDATE mcp_broadcast_sends SET status = 'dispatching', updated_at = CURRENT_TIMESTAMP "
                . "WHERE approval_id = :id AND status = 'ready'");
            $claim->execute(['id' => $approvalId]);
            if ($claim->rowCount() === 1) {
                $submitted = false;
                try {
                    $broadcast = self::broadcast($row);
                    $this->context->requireClient((int)$row['client_id'], McpScopes::SEND_BROADCASTS);
                    $targets = LegacyDb::connection()->prepare('SELECT community_instance_id FROM campaign_broadcast_targets WHERE broadcast_id=?');
                    $targets->execute([$row['broadcast_id']]);
                    if (!hash_equals((string)$row['request_sha256'], self::hash(self::input(
                        (int)$row['campaign_id'],
                        (string)$broadcast['message_text'],
                        array_map('intval', $targets->fetchAll(PDO::FETCH_COLUMN)),
                        (bool)$broadcast['disable_replies'],
                        empty($row['approved_content_json']) ? null : json_decode($row['approved_content_json'], true, 32, JSON_THROW_ON_ERROR)
                    )))) {
                        throw new DomainException('Conteúdo do disparo mudou após aprovação.');
                    }
                    $content = empty($row['approved_content_json']) ? null : json_decode($row['approved_content_json'], true, 32, JSON_THROW_ON_ERROR);
                    $path = $content === null ? null : $this->asset((int)$row['client_id'], $content);
                    if ($content !== null && McpScheduleEditTools::descriptor($broadcast, $content['asset_sha256'] ?? null) !== self::descriptor($content, $path)) {
                        throw new DomainException('Conteúdo persistido divergiu do snapshot aprovado.');
                    }
                    $submitted = true;
                    $remote = ($this->queue)(
                        (string) $row['connection_id'],
                        array_map(static fn (array $route): string => (string) $route['communityId'], $routes),
                        (string) $broadcast['message_text'],
                        (bool) $broadcast['disable_replies'],
                        $routes,
                        (string) $row['operation_id'],
                        $content,
                        $path
                    );
                    $jobId = self::jobId($remote);
                    if ($jobId !== '') {
                        return $this->confirmJob($row, $jobId);
                    }
                } catch (Throwable $error) {
                    if (!$submitted) {
                        LegacyDb::connection()->prepare("UPDATE mcp_broadcast_sends SET status='failed',updated_at=CURRENT_TIMESTAMP WHERE approval_id=? AND status='dispatching'")->execute([$approvalId]);
                        app(AuditLogger::class)->recordStrict('mcp_campaign_broadcast_rejected_before_transport', $this->context->userId(), ['resource_id' => (int)$row['broadcast_id'],'mcp_approval_hash' => hash('sha256', $approvalId)]);
                    }
                    Log::warning('MCP broadcast submission uncertain: ' . $error::class);
                }
                $row = self::byApproval($approvalId);
            }
        }
        if (!is_array($row)) {
            throw new RuntimeException('Disparo indisponível.');
        }
        if (in_array((string) $row['status'], ['dispatching', 'uncertain'], true)) {
            $remote = null;
            try {
                $remote = ($this->operationStatus)((string) $row['connection_id'], (string) $row['operation_id']);
            } catch (Throwable $error) {
                Log::warning('MCP broadcast status uncertain: ' . $error::class);
            }
            $jobId = self::jobId($remote);
            if ($jobId !== '') {
                return $this->confirmJob($row, $jobId);
            }
            LegacyDb::connection()->prepare("UPDATE mcp_broadcast_sends SET status = 'uncertain', updated_at = CURRENT_TIMESTAMP "
                . "WHERE approval_id = :id AND status = 'dispatching'")->execute(['id' => $approvalId]);
            app(CampaignRepository::class)->markBroadcastUnknown(
                (int) $row['broadcast_id'],
                (int) $row['campaign_id'],
                $this->context->userId()
            );
            return self::result($row, 'pending_confirmation');
        }
        return self::result($row, (string) $row['status']);
    }

    /**
     * @param array<string,mixed> $row
     * @return array<mixed>
     */
    private function confirmJob(array $row, string $jobId): array
    {
        $pdo = LegacyDb::connection();
        LegacyDb::begin();
        try {
            $lock = $pdo->prepare('SELECT status,connector_job_id FROM mcp_broadcast_sends WHERE approval_id = :id'
                . (LegacyDb::supportsForUpdate() ? ' FOR UPDATE' : ''));
            $lock->execute(['id' => $row['approval_id']]);
            $current = $lock->fetch();
            if (!is_array($current)) {
                throw new DomainException('Disparo não encontrado.');
            }
            if ($current['status'] === 'queued') {
                if (!hash_equals((string) $current['connector_job_id'], $jobId)) {
                    throw new DomainException('Job divergente.');
                }
                LegacyDb::commit();
                return self::result($row, 'queued', $jobId);
            }
            if (!in_array((string) $current['status'], ['dispatching', 'uncertain'], true)) {
                throw new DomainException('Disparo não aguarda confirmação.');
            }
            if (!app(CampaignRepository::class)->markBroadcastScheduled(
                (int) $row['broadcast_id'],
                (int) $row['campaign_id'],
                $this->context->userId(),
                $jobId
            )) {
                throw new RuntimeException('Job aceito; registro local exige reconciliação.');
            }
            $update = $pdo->prepare("UPDATE mcp_broadcast_sends SET status = 'queued', connector_job_id = :job_id, "
                . "updated_at = CURRENT_TIMESTAMP WHERE approval_id = :id AND status IN ('dispatching','uncertain')");
            $update->execute(['job_id' => $jobId, 'id' => $row['approval_id']]);
            if ($update->rowCount() !== 1) {
                throw new RuntimeException('Disparo mudou durante reconciliação.');
            }
            app(AuditLogger::class)->recordStrict('mcp_campaign_broadcast_queued', $this->context->userId(), [
                'client_id' => (int) $row['client_id'], 'resource_type' => 'broadcast',
                'resource_id' => (int) $row['broadcast_id'], 'mcp_tool' => 'grupizo_campaign_send_execute',
                'mcp_grant_id' => $this->context->authorizationId(),
                'mcp_approval_hash' => hash('sha256', (string) $row['approval_id'])]);
            LegacyDb::commit();
        } catch (Throwable $error) {
            if ($pdo->inTransaction()) {
                LegacyDb::rollBack();
            }
            throw $error;
        }
        return self::result($row, 'queued', $jobId);
    }

    /**
     * @param list<int> $ids
     * @return array<mixed>
     * @param null|array<mixed> $content
     */
    private function preview(int $clientId, int $campaignId, string $message, array $ids, ?array $content = null): array
    {
        $this->context->requireClient($clientId, McpScopes::SEND_BROADCASTS);
        $campaign = app(CampaignRepository::class)->forUser($campaignId, $this->context->userId());
        if (!is_array($campaign) || (int) $campaign['client_id'] !== $clientId
            || (string) $campaign['status'] !== 'active') {
            throw new DomainException('Campanha não autorizada.');
        }
        $message = trim($message);
        if (($message === '' && !in_array($content['type'] ?? null, ['image','audio'], true)) || mb_strlen($message) > 4000
            || preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', $message) === 1) {
            throw new InvalidArgumentException('Mensagem deve ter de 1 a 4.000 caracteres.');
        }
        if ($ids === [] || count($ids) > 100 || count(array_unique($ids)) !== count($ids)
            || array_filter($ids, static fn (mixed $id): bool => !is_int($id) || $id < 1) !== []) {
            throw new InvalidArgumentException('Selecione de 1 a 100 comunidades distintas.');
        }
        sort($ids, SORT_NUMERIC);
        $instances = app(CampaignRepository::class)->activeCommunityInstancesForBroadcast($campaignId, $this->context->userId(), $ids);
        if (count($instances) !== count($ids)) {
            throw new DomainException('Comunidades da campanha mudaram.');
        }
        $senders = self::eligibleSenders($campaignId, $this->context->userId());
        if ($senders === []) {
            throw new DomainException('Nenhum emissor ativo conectado à campanha.');
        }
        return ['message' => $message, 'communityInstanceIds' => $ids, 'target_count' => count($instances),
            'communities' => array_map(static fn (array $instance): array => [
                'id' => (int) $instance['id'], 'name' => (string) $instance['community_name'],
                'jid' => (string) $instance['community_jid']], $instances), 'senders' => $senders];
    }

    /** @return list<array{id:int,connection_id:string,display_name:string,execution_weight:int}> */
    private static function eligibleSenders(int $campaignId, int $userId): array
    {
        $accounts = app(CampaignWhatsAppAccountRepository::class)->allForCampaign($campaignId, $userId);
        $senders = [];
        foreach ($accounts as $account) {
            if (($account['connection_status'] ?? null) !== 'connected'
                || ($account['provisioning_status'] ?? null) !== 'active'
                || (int) ($account['execution_weight'] ?? 0) <= 0) {
                continue;
            }
            $senders[] = ['id' => (int) $account['whatsapp_account_id'],
                'connection_id' => rtrim((string) $account['connection_id']),
                'display_name' => (string) $account['display_name'],
                'execution_weight' => (int) $account['execution_weight']];
        }
        usort($senders, static fn (array $a, array $b): int => $a['id'] <=> $b['id']);
        return $senders;
    }

    /**
     * @param array<string,mixed> $preview
     * @return array<mixed>
     */
    private static function parameters(int $campaignId, array $preview, bool $disableReplies): array
    {
        return ['campaignId' => $campaignId, 'message' => $preview['message'],
            'communityInstanceIds' => $preview['communityInstanceIds'], 'communities' => $preview['communities'],
            'senders' => $preview['senders'], 'disableReplies' => $disableReplies];
    }

    /**
     * @param list<int> $ids
     * @return array<mixed>
     * @param null|array<mixed> $content
     */
    private static function input(int $campaignId, string $message, array $ids, bool $disableReplies, ?array $content = null): array
    {
        sort($ids, SORT_NUMERIC);
        return ['campaignId' => $campaignId, 'message' => trim($message),
            'communityInstanceIds' => $ids, 'disableReplies' => $disableReplies,
            ...($content === null ? [] : ['content' => $content])];
    }

    /**
     * @param array<string,mixed> $row
     * @param array<mixed> $routes
     */
    private static function sameApprovedSenders(array $row, array $routes): bool
    {
        $approved = json_decode((string) $row['approved_senders_json'], true);
        if (!is_array($approved)) {
            return false;
        }
        $live = self::eligibleSenders((int) $row['campaign_id'], (int) $row['user_id']);
        if ($live !== $approved) {
            return false;
        }
        $connections = array_column($live, 'connection_id', 'id');
        foreach ($routes as $route) {
            if (($connections[(int) ($route['whatsappAccountId'] ?? 0)] ?? null)
                !== (string) ($route['connectionId'] ?? '')) {
                return false;
            }
        }
        return true;
    }

    /**
     * @param array<string,mixed> $row
     * @param array<mixed> $routes
     */
    private function assertRoutesCurrent(array $row, array $routes): void
    {
        if (!self::sameApprovedSenders($row, $routes)) {
            throw new DomainException('Emissores mudaram.');
        }
        $query = LegacyDb::connection()->prepare('SELECT community_instance_id,community_jid,whatsapp_account_id '
            . 'FROM campaign_broadcast_targets WHERE broadcast_id = :id ORDER BY id ASC');
        $query->execute(['id' => $row['broadcast_id']]);
        $targets = $query->fetchAll();
        $ids = array_map(static fn (array $target): int => (int) $target['community_instance_id'], $targets);
        $instances = app(CampaignRepository::class)->activeCommunityInstancesForBroadcast(
            (int) $row['campaign_id'],
            $this->context->userId(),
            $ids
        );
        if (count($routes) !== count($targets) || count($instances) !== count($targets)) {
            throw new DomainException('Destinos do disparo mudaram.');
        }
        $byJid = [];
        $liveById = [];
        foreach ($instances as $instance) {
            $liveById[(int) $instance['id']] = (string) $instance['community_jid'];
        }
        foreach ($targets as $target) {
            if (($liveById[(int) $target['community_instance_id']] ?? null) !== (string) $target['community_jid']) {
                throw new DomainException('A comunidade mudou desde a aprovação.');
            }
        }
        foreach ($targets as $target) {
            $byJid[(string) $target['community_jid']] = (int) $target['whatsapp_account_id'];
        }
        foreach ($routes as $route) {
            if (($byJid[(string) ($route['communityId'] ?? '')] ?? null) !== (int) ($route['whatsappAccountId'] ?? 0)) {
                throw new DomainException('Rotas do disparo mudaram.');
            }
        }
    }

    /** @param array<string,mixed> $row */
    private function assertOwned(array $row, int $clientId, int $campaignId): void
    {
        if ((int) $row['authorization_id'] !== $this->context->authorizationId()
            || (int) $row['user_id'] !== $this->context->userId()
            || (int) $row['client_id'] !== $clientId || (int) $row['campaign_id'] !== $campaignId) {
            throw new DomainException('Disparo não autorizado.');
        }
    }

    /** @return array<string,mixed>|false */
    private static function byApproval(string $approvalId): array|false
    {
        if (preg_match('/^[a-f0-9]{48}$/D', $approvalId) !== 1) {
            throw new InvalidArgumentException('Aprovação inválida.');
        }
        $query = LegacyDb::connection()->prepare('SELECT * FROM mcp_broadcast_sends WHERE approval_id = :id');
        $query->execute(['id' => $approvalId]);
        return $query->fetch();
    }

    /**
     * @return array<string,mixed>
     * @param array<mixed> $row
     */
    private static function broadcast(array $row): array
    {
        $query = LegacyDb::connection()->prepare('SELECT message_text,disable_replies,image_path,audio_path,poll_options_json,poll_selectable_count FROM campaign_broadcasts '
            . 'WHERE id = :id AND campaign_id = :campaign_id');
        $query->execute(['id' => $row['broadcast_id'], 'campaign_id' => $row['campaign_id']]);
        $broadcast = $query->fetch();
        if (!is_array($broadcast)) {
            throw new DomainException('Disparo indisponível.');
        }
        return $broadcast;
    }

    /**
     * @return array<string,mixed>
     * @param array<mixed> $row
     */
    private static function result(array $row, string $status, ?string $jobId = null): array
    {
        $query = LegacyDb::connection()->prepare('SELECT status FROM campaign_broadcasts WHERE id = :id AND campaign_id = :campaign_id');
        $query->execute(['id' => $row['broadcast_id'], 'campaign_id' => $row['campaign_id']]);
        $targets = LegacyDb::connection()->prepare('SELECT status,COUNT(*) AS total FROM campaign_broadcast_targets '
            . 'WHERE broadcast_id = :id GROUP BY status');
        $targets->execute(['id' => $row['broadcast_id']]);
        return ['client_id' => (int) $row['client_id'], 'campaign_id' => (int) $row['campaign_id'],
            'broadcast_id' => (int) $row['broadcast_id'], 'operation_id' => (string) $row['operation_id'],
            'connector_job_id' => $jobId ?? ($row['connector_job_id'] ?: null), 'status' => $status,
            'broadcast_status' => $query->fetchColumn(), 'targets' => $targets->fetchAll()];
    }

    /** @param null|array<mixed> $result */
    private static function jobId(?array $result): string
    {
        $id = is_array($result) ? (string) ($result['jobId'] ?? $result['id'] ?? '') : '';
        return preg_match('/^[0-9a-f]{8}-(?:[0-9a-f]{4}-){3}[0-9a-f]{12}$/iD', $id) === 1 ? $id : '';
    }

    /** @param array<string,mixed> $value */
    private static function hash(array $value): string
    {
        return hash('sha256', json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
    }

    /**
     * @param array<mixed> $input
     * @return array<mixed>
     */
    private static function canonical(array $input, string $message, bool $disableReplies): array
    {
        $content = app(McpContentSnapshot::class)->normalize($input);
        if (!in_array($content['type'], ['text','image','audio','poll'], true)) {
            throw new InvalidArgumentException('Formato não disponível no broadcast nativo; modelos usam o fluxo próprio.');
        }
        if (trim($message) !== ($content['type'] === 'poll' ? $content['question'] : $content['text']) || $disableReplies !== ($content['disable_replies'] ?? false)) {
            throw new InvalidArgumentException('Conteúdo diverge dos parâmetros da mensagem.');
        }
        return $content;
    }

    /**
     * @param null|array<mixed> $input
     * @return null|array<mixed>
     */
    private function content(int $clientId, ?array $input, string $message, bool $disableReplies): ?array
    {
        if ($input === null) {
            return null;
        }
        $content = self::canonical($input, $message, $disableReplies);
        $this->asset($clientId, $content);
        return $content;
    }

    /** @param array<mixed> $content */
    private function asset(int $clientId, array $content): ?string
    {
        if (!isset($content['asset_id'])) {
            return null;
        }
        return app(McpContentAssets::class)->resolve($this->context, $clientId, McpScopes::SEND_BROADCASTS, $content['asset_id'], $content['asset_sha256'], $content['type'], 'message')['path'];
    }

    /**
     * @param array<mixed> $content
     * @return array<mixed>
     */
    private static function descriptor(array $content, ?string $path): array
    {
        return ['message' => $content['type'] === 'poll' ? $content['question'] : $content['text'],
            'imagePath' => $content['type'] === 'image' ? $path : null,'audioPath' => $content['type'] === 'audio' ? $path : null,
            'disableReplies' => $content['disable_replies'] ?? false,
            'poll' => $content['type'] === 'poll' ? ['question' => $content['question'],'options' => $content['options'],'selectableCount' => $content['selectable_count']] : null,
            'mediaSha256' => $content['asset_sha256'] ?? null];
    }
}
