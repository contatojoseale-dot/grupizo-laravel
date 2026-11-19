<?php

declare(strict_types=1);

namespace App\Domain\Mcp;

use App\Domain\Campaigns\CampaignRepository;
use App\Domain\Campaigns\CampaignWhatsAppAccountRepository;
use App\Domain\Security\AuditLogger;
use App\Domain\WhatsApp\WhatsAppConnector;
use App\Support\LegacyDb;
use Closure;
use DomainException;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;
use RuntimeException;
use Throwable;

/** Envio de enquetes: intenção persistente, aprovação web e uma única tentativa externa. */
final class McpPollSendTools
{
    private Closure $queuePoll;
    private Closure $operationStatus;
    private Closure $connectionStatus;

    public function __construct(
        private McpTokenContext $context,
        ?Closure $queuePoll = null,
        ?Closure $operationStatus = null,
        ?Closure $connectionStatus = null
    ) {
        $this->queuePoll = $queuePoll ?? static fn (
            string $connectionId,
            array $communities,
            string $question,
            array $options,
            int $selectableCount,
            array $routes,
            string $operationId
        ): ?array =>
            app(WhatsAppConnector::class)->queueCommunityPoll(
                $connectionId,
                $communities,
                $question,
                $options,
                $selectableCount,
                $routes,
                $operationId
            );
        $this->operationStatus = $operationStatus ?? static fn (string $connectionId, string $operationId): ?array =>
            app(WhatsAppConnector::class)->broadcastOperationStatus($connectionId, $operationId);
        $this->connectionStatus = $connectionStatus ?? static fn (string $connectionId): ?array =>
            app(WhatsAppConnector::class)->connectionStatus($connectionId);
    }

    /**
     * @param list<string> $options
     * @param array<mixed> $communityInstanceIds
     * @return array<mixed>
     */
    public function sendPrepare(
        int $clientId,
        int $campaignId,
        string $question,
        array $options,
        bool $allowMultiple,
        array $communityInstanceIds,
        string $idempotencyKey
    ): array {
        $preview = (new McpPollTools($this->context))->validateForSend(
            $clientId,
            $campaignId,
            $question,
            $options,
            $allowMultiple,
            $communityInstanceIds
        );
        $params = self::parameters($campaignId, $preview, $communityInstanceIds);
        $accounts = app(CampaignWhatsAppAccountRepository::class)->allForCampaign($campaignId, $this->context->userId());
        $available = count(array_filter($accounts, static fn (array $account): bool =>
            ($account['connection_status'] ?? null) === 'connected'
            && ($account['provisioning_status'] ?? null) === 'active'
            && (int) ($account['execution_weight'] ?? 0) > 0));
        if ($available === 0) {
            throw new DomainException('Nenhum número ativo da campanha está conectado.');
        }
        $prepared = app(McpApprovals::class)->prepare(
            $this->context,
            $clientId,
            McpScopes::SEND_POLLS,
            'grupizo_poll_send',
            $params,
            ['action_key' => 'poll_send',
                'resource' => 'Campanha #' . $campaignId . ' · ' . $preview['target_count'] . ' comunidade(s) · '
                    . $available . ' número(s) disponível(is)', 'question' => $preview['question'],
                'options' => $preview['options']],
            $idempotencyKey
        );
        return [...$prepared, 'campaign_id' => $campaignId, 'target_count' => $preview['target_count']];
    }

    /**
     * @param list<string> $options
     * @param array<mixed> $communityInstanceIds
     * @return array<mixed>
     */
    public function send(
        int $clientId,
        int $campaignId,
        string $question,
        array $options,
        bool $allowMultiple,
        array $communityInstanceIds,
        string $approvalId
    ): array {
        $preview = (new McpPollTools($this->context))->validateForSend(
            $clientId,
            $campaignId,
            $question,
            $options,
            $allowMultiple,
            $communityInstanceIds
        );
        $params = self::parameters($campaignId, $preview, $communityInstanceIds);
        $hash = hash('sha256', json_encode($params, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
        $row = self::byApproval($approvalId);
        if (is_array($row)) {
            $this->assertOwned($row, $clientId, $campaignId, $hash);
        } else {
            $pdo = LegacyDb::connection();
            LegacyDb::begin();
            try {
                app(McpApprovals::class)->consume(
                    $this->context,
                    $approvalId,
                    $clientId,
                    McpScopes::SEND_POLLS,
                    'grupizo_poll_send',
                    $params
                );
                $instances = app(CampaignRepository::class)->activeCommunityInstancesForBroadcast(
                    $campaignId,
                    $this->context->userId(),
                    $params['communityInstanceIds']
                );
                if (count($instances) !== count($params['communityInstanceIds'])) {
                    throw new DomainException('Os destinos da enquete mudaram.');
                }
                $campaign = app(CampaignRepository::class)->forUser($campaignId, $this->context->userId());
                if (!is_array($campaign) || (int) $campaign['client_id'] !== $clientId) {
                    throw new DomainException('Campanha não autorizada.');
                }
                app(CampaignWhatsAppAccountRepository::class)->ensurePrimaryAccount(
                    $pdo,
                    $campaignId,
                    (int) $campaign['whatsapp_account_id']
                );
                $broadcastId = app(CampaignRepository::class)->createPollBroadcast(
                    $campaignId,
                    $this->context->userId(),
                    $params['question'],
                    $params['options'],
                    $params['selectableCount'],
                    'now',
                    'draft',
                    null,
                    $instances
                );
                $insert = $pdo->prepare('INSERT INTO mcp_poll_sends '
                    . '(approval_id,authorization_id,user_id,client_id,campaign_id,broadcast_id,params_sha256,operation_id) '
                    . 'VALUES (:approval_id,:authorization_id,:user_id,:client_id,:campaign_id,:broadcast_id,:params_sha256,:operation_id)');
                $insert->execute(['approval_id' => $approvalId, 'authorization_id' => $this->context->authorizationId(),
                    'user_id' => $this->context->userId(), 'client_id' => $clientId, 'campaign_id' => $campaignId,
                    'broadcast_id' => $broadcastId, 'params_sha256' => $hash,
                    'operation_id' => 'campaign-broadcast-' . $broadcastId]);
                app(AuditLogger::class)->recordStrict('mcp_poll_send_requested', $this->context->userId(), [
                    'client_id' => $clientId, 'resource_type' => 'poll', 'resource_id' => $broadcastId,
                    'mcp_tool' => 'grupizo_poll_send', 'mcp_grant_id' => $this->context->authorizationId(),
                    'mcp_app_hash' => hash('sha256', $this->context->oauthClientId()),
                    'mcp_approval_hash' => hash('sha256', $approvalId), 'target_count' => count($instances),
                ]);
                LegacyDb::commit();
            } catch (Throwable $exception) {
                if ($pdo->inTransaction()) {
                    LegacyDb::rollBack();
                }
                throw $exception;
            }
        }
        return $this->advance($approvalId, true);
    }

    /**
     * Consulta por GET e reconciliação local; nunca roteia nem cria job.
     * @return array<mixed>
     */
    public function sendStatus(int $clientId, string $approvalId): array
    {
        $this->context->requireClient($clientId, McpScopes::SEND_POLLS);
        $row = self::byApproval($approvalId);
        if (!is_array($row) || (int) $row['client_id'] !== $clientId
            || (int) $row['authorization_id'] !== $this->context->authorizationId()
            || (int) $row['user_id'] !== $this->context->userId()) {
            throw new DomainException('Operação de enquete não encontrada.');
        }
        return $this->advance($approvalId, false);
    }

    /** @return array<string,mixed> */
    private function advance(string $approvalId, bool $mayDispatch): array
    {
        $row = self::byApproval($approvalId);
        if (!is_array($row)) {
            throw new DomainException('Operação de enquete não encontrada.');
        }
        $this->assertOwned($row, (int) $row['client_id'], (int) $row['campaign_id'], (string) $row['params_sha256']);
        $pdo = LegacyDb::connection();
        if ($row['status'] === 'pending_routing' && $mayDispatch) {
            try {
                $assignment = app(CampaignWhatsAppAccountRepository::class)->assignBroadcastTargets(
                    (int) $row['broadcast_id'],
                    (int) $row['campaign_id'],
                    $this->context->userId()
                );
                $pdo->prepare("UPDATE mcp_poll_sends SET status = 'ready', connection_id = :connection_id, "
                    . "routes_json = :routes_json, updated_at = CURRENT_TIMESTAMP WHERE approval_id = :id AND status = 'pending_routing'")
                    ->execute(['connection_id' => (string) $assignment['coordinator']['connection_id'],
                        'routes_json' => json_encode($assignment['routes'], JSON_THROW_ON_ERROR), 'id' => $approvalId]);
            } catch (Throwable $exception) {
                Log::warning('MCP poll routing pending: ' . $exception::class);
                return self::result($row, 'pending_routing');
            }
            $row = self::byApproval($approvalId);
        }
        if (!is_array($row)) {
            throw new RuntimeException('Operação de enquete indisponível.');
        }
        if ($row['status'] === 'ready' && $mayDispatch) {
            $broadcast = self::broadcast($row);
            $routes = json_decode((string) $row['routes_json'], true, 32, JSON_THROW_ON_ERROR);
            if (!is_array($routes) || $routes === []) {
                throw new RuntimeException('Rotas da enquete inválidas.');
            }
            $this->assertRoutesCurrent($row, $routes);
            $connectionIds = array_unique(array_merge(
                [(string) $row['connection_id']],
                array_map(static fn (array $route): string => (string) $route['connectionId'], $routes)
            ));
            foreach ($connectionIds as $connectionId) {
                $live = ($this->connectionStatus)($connectionId);
                if (!is_array($live) || ($live['status'] ?? null) !== 'connected') {
                    return self::result($row, 'waiting_for_connection');
                }
            }
            $claim = $pdo->prepare("UPDATE mcp_poll_sends SET status = 'dispatching', updated_at = CURRENT_TIMESTAMP "
                . "WHERE approval_id = :id AND status = 'ready'");
            $claim->execute(['id' => $approvalId]);
            if ($claim->rowCount() === 1) {
                $remote = null;
                try {
                    $remote = ($this->queuePoll)(
                        (string) $row['connection_id'],
                        array_map(static fn (array $route): string => (string) $route['communityId'], $routes),
                        (string) $broadcast['message_text'],
                        $broadcast['poll_options'],
                        (int) $broadcast['poll_selectable_count'],
                        $routes,
                        (string) $row['operation_id']
                    );
                } catch (Throwable $exception) {
                    Log::warning('MCP poll submission uncertain: ' . $exception::class);
                }
                $jobId = self::jobId($remote);
                if ($jobId !== '') {
                    return $this->confirmJob($row, $jobId);
                }
            }
            $row = self::byApproval($approvalId);
        }
        if (!is_array($row)) {
            throw new RuntimeException('Operação de enquete indisponível.');
        }
        if (in_array((string) $row['status'], ['dispatching', 'uncertain'], true)) {
            $remote = null;
            try {
                $remote = ($this->operationStatus)((string) $row['connection_id'], (string) $row['operation_id']);
            } catch (Throwable $exception) {
                Log::warning('MCP poll status uncertain: ' . $exception::class);
            }
            $jobId = self::jobId($remote);
            if ($jobId !== '') {
                return $this->confirmJob($row, $jobId);
            }
            $pdo->prepare("UPDATE mcp_poll_sends SET status = 'uncertain', updated_at = CURRENT_TIMESTAMP "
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
            $lock = $pdo->prepare('SELECT status,connector_job_id FROM mcp_poll_sends WHERE approval_id = :id'
                . (LegacyDb::supportsForUpdate() ? ' FOR UPDATE' : ''));
            $lock->execute(['id' => $row['approval_id']]);
            $current = $lock->fetch();
            if (!is_array($current)) {
                throw new DomainException('Operação de enquete não encontrada.');
            }
            if ($current['status'] === 'queued') {
                if (!hash_equals((string) $current['connector_job_id'], $jobId)) {
                    throw new DomainException('Job divergente para esta enquete.');
                }
                LegacyDb::commit();
                return self::result($row, 'queued', $jobId);
            }
            if (!in_array((string) $current['status'], ['dispatching', 'uncertain'], true)) {
                throw new DomainException('Enquete não aguarda confirmação do conector.');
            }
            if (!app(CampaignRepository::class)->markBroadcastScheduled(
                (int) $row['broadcast_id'],
                (int) $row['campaign_id'],
                $this->context->userId(),
                $jobId
            )) {
                throw new RuntimeException('Job aceito; registro local requer reconciliação.');
            }
            $update = $pdo->prepare("UPDATE mcp_poll_sends SET status = 'queued', connector_job_id = :job_id, "
                . "updated_at = CURRENT_TIMESTAMP WHERE approval_id = :id AND status IN ('dispatching','uncertain')");
            $update->execute(['job_id' => $jobId, 'id' => $row['approval_id']]);
            if ($update->rowCount() !== 1) {
                throw new RuntimeException('Estado da enquete mudou durante reconciliação.');
            }
            app(AuditLogger::class)->recordStrict('mcp_poll_send_queued', $this->context->userId(), [
                'client_id' => (int) $row['client_id'], 'resource_type' => 'poll',
                'resource_id' => (int) $row['broadcast_id'], 'mcp_tool' => 'grupizo_poll_send',
                'mcp_grant_id' => $this->context->authorizationId(),
                'mcp_app_hash' => hash('sha256', $this->context->oauthClientId()),
                'mcp_approval_hash' => hash('sha256', (string) $row['approval_id']),
            ]);
            LegacyDb::commit();
        } catch (Throwable $exception) {
            if ($pdo->inTransaction()) {
                LegacyDb::rollBack();
            }
            throw $exception;
        }
        return self::result($row, 'queued', $jobId);
    }

    /**
     * @param array<string,mixed> $row
     * @param array<mixed> $routes
     */
    private function assertRoutesCurrent(array $row, array $routes): void
    {
        $accounts = app(CampaignWhatsAppAccountRepository::class)->allForCampaign((int) $row['campaign_id'], $this->context->userId());
        $active = [];
        foreach ($accounts as $account) {
            if (($account['provisioning_status'] ?? null) === 'active'
                && ($account['connection_status'] ?? null) === 'connected'
                && (int) ($account['execution_weight'] ?? 0) > 0) {
                $active[(int) $account['whatsapp_account_id']] = (string) $account['connection_id'];
            }
        }
        $query = LegacyDb::connection()->prepare('SELECT community_instance_id,community_jid FROM campaign_broadcast_targets WHERE broadcast_id = :id');
        $query->execute(['id' => $row['broadcast_id']]);
        $targets = $query->fetchAll();
        $ids = array_map(static fn (array $target): int => (int) $target['community_instance_id'], $targets);
        $instances = app(CampaignRepository::class)->activeCommunityInstancesForBroadcast(
            (int) $row['campaign_id'],
            $this->context->userId(),
            $ids
        );
        $jids = [];
        foreach ($instances as $instance) {
            $jids[(string) $instance['community_jid']] = true;
        }
        if (count($routes) !== count($targets) || count($instances) !== count($targets)) {
            throw new DomainException('Destinos da enquete mudaram. Nenhum envio foi iniciado.');
        }
        foreach ($routes as $route) {
            if (!isset($jids[(string) ($route['communityId'] ?? '')])
                || ($active[(int) ($route['whatsappAccountId'] ?? 0)] ?? null) !== (string) ($route['connectionId'] ?? '')) {
                throw new DomainException('Destinos ou números mudaram. Nenhum envio foi iniciado.');
            }
        }
    }

    /**
     * @param array<string,mixed> $preview
     * @param array<mixed> $ids
     * @return array<mixed>
     */
    private static function parameters(int $campaignId, array $preview, array $ids): array
    {
        sort($ids, SORT_NUMERIC);
        return ['campaignId' => $campaignId, 'question' => $preview['question'], 'options' => $preview['options'],
            'selectableCount' => $preview['selectable_count'], 'communityInstanceIds' => $ids];
    }

    /** @param array<string,mixed> $row */
    private function assertOwned(array $row, int $clientId, int $campaignId, string $hash): void
    {
        $this->context->requireClient($clientId, McpScopes::SEND_POLLS);
        if ((int) $row['authorization_id'] !== $this->context->authorizationId()
            || (int) $row['user_id'] !== $this->context->userId()
            || (int) $row['client_id'] !== $clientId || (int) $row['campaign_id'] !== $campaignId
            || !hash_equals((string) $row['params_sha256'], $hash)) {
            throw new DomainException('Operação de enquete divergente.');
        }
    }

    /** @return array<string,mixed>|false */
    private static function byApproval(string $approvalId): array|false
    {
        if (preg_match('/^[a-f0-9]{48}$/D', $approvalId) !== 1) {
            throw new InvalidArgumentException('Aprovação inválida.');
        }
        $query = LegacyDb::connection()->prepare('SELECT * FROM mcp_poll_sends WHERE approval_id = :id');
        $query->execute(['id' => $approvalId]);
        return $query->fetch();
    }

    /**
     * @param array<string,mixed> $row
     * @return array<mixed>
     */
    private static function broadcast(array $row): array
    {
        $query = LegacyDb::connection()->prepare('SELECT message_text,poll_options_json,poll_selectable_count '
            . 'FROM campaign_broadcasts WHERE id = :broadcast_id AND campaign_id = :campaign_id');
        $query->execute(['broadcast_id' => $row['broadcast_id'], 'campaign_id' => $row['campaign_id']]);
        $broadcast = $query->fetch();
        if (!is_array($broadcast)) {
            throw new DomainException('Enquete indisponível.');
        }
        $broadcast['poll_options'] = json_decode((string) $broadcast['poll_options_json'], true, 32, JSON_THROW_ON_ERROR);
        return $broadcast;
    }

    /**
     * @param array<string,mixed> $row
     * @return array<mixed>
     */
    private static function result(array $row, string $status, ?string $jobId = null): array
    {
        $query = LegacyDb::connection()->prepare('SELECT status FROM campaign_broadcasts '
            . 'WHERE id = :broadcast_id AND campaign_id = :campaign_id');
        $query->execute(['broadcast_id' => $row['broadcast_id'], 'campaign_id' => $row['campaign_id']]);
        $broadcastStatus = $query->fetchColumn();
        return ['client_id' => (int) $row['client_id'], 'campaign_id' => (int) $row['campaign_id'],
            'poll_id' => (int) $row['broadcast_id'], 'operation_id' => (string) $row['operation_id'],
            'connector_job_id' => $jobId ?? ($row['connector_job_id'] ?: null),
            'status' => $status === 'queued' && $broadcastStatus === 'completed' ? 'completed' : $status,
            'submission_status' => $status,
            'status_meaning' => $status === 'queued' && $broadcastStatus === 'completed'
                ? 'Processamento concluído; não comprova leitura ou entrega individual no WhatsApp.'
                : 'Estado de processamento da operação; não comprova entrega individual no WhatsApp.',
            'broadcast_status' => is_string($broadcastStatus) ? $broadcastStatus : null];
    }

    /** @param null|array<mixed> $result */
    private static function jobId(?array $result): string
    {
        $id = is_array($result) ? (string) ($result['jobId'] ?? $result['id'] ?? '') : '';
        return preg_match('/^[0-9a-f]{8}-(?:[0-9a-f]{4}-){3}[0-9a-f]{12}$/iD', $id) === 1 ? $id : '';
    }
}
