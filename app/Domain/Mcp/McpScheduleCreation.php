<?php

declare(strict_types=1);

namespace App\Domain\Mcp;

use App\Domain\Accounts\InstallationPolicy;
use App\Domain\Campaigns\CampaignRepository;
use App\Domain\Campaigns\CampaignScheduleDate;
use App\Domain\Campaigns\CampaignWhatsAppAccountRepository;
use App\Domain\Security\AuditLogger;
use App\Domain\WhatsApp\WhatsAppConnector;
use App\Domain\Workers\WorkerRuntime;
use App\Support\LegacyConfig;
use App\Support\LegacyDb;
use Closure;
use DateTimeImmutable;
use DateTimeZone;
use DomainException;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;
use LogicException;
use PDO;
use RuntimeException;
use Throwable;

/** Criação de envio agendado: reserva transacional e uma única tentativa externa por ID estável. */
final class McpScheduleCreation
{
    private Closure $scheduleConnector;
    private Closure $operationStatus;
    private Closure $connectionStatus;
    private Closure $scheduleContentConnector;

    /**
     * @param null|Closure $scheduleConnector
     * @param null|Closure $operationStatus
     * @param null|Closure $connectionStatus
     */
    public function __construct(
        private McpTokenContext $context,
        ?Closure $scheduleConnector = null,
        ?Closure $operationStatus = null,
        ?Closure $connectionStatus = null,
        ?Closure $scheduleContentConnector = null
    ) {
        $this->scheduleConnector = $scheduleConnector ?? static fn (
            string $connectionId,
            array $communities,
            string $message,
            string $utcTime,
            string $operationId,
            bool $disableReplies,
            array $routes
        ): ?array =>
            app(WhatsAppConnector::class)->scheduleCommunityBroadcast(
                $connectionId,
                $communities,
                $message,
                null,
                $utcTime,
                $disableReplies,
                null,
                $routes,
                $operationId
            );
        $this->operationStatus = $operationStatus ?? static fn (string $connectionId, string $operationId): ?array =>
            app(WhatsAppConnector::class)->broadcastOperationStatus($connectionId, $operationId);
        $this->connectionStatus = $connectionStatus ?? static fn (string $connectionId): ?array =>
            app(WhatsAppConnector::class)->connectionStatus($connectionId);
        $this->scheduleContentConnector = $scheduleContentConnector ?? static function (
            string $connectionId,
            array $communities,
            array $content,
            ?string $assetPath,
            string $utcTime,
            string $operationId,
            array $routes
        ): ?array {
            if ($content['type'] === 'poll') {
                return app(WhatsAppConnector::class)->scheduleCommunityPoll(
                    $connectionId,
                    $communities,
                    $content['question'],
                    $content['options'],
                    $content['selectable_count'],
                    $utcTime,
                    $routes,
                    $operationId
                );
            }
            return app(WhatsAppConnector::class)->scheduleCommunityBroadcast(
                $connectionId,
                $communities,
                $content['text'],
                $content['type'] === 'image' ? $assetPath : null,
                $utcTime,
                $content['disable_replies'],
                $content['type'] === 'audio' ? $assetPath : null,
                $routes,
                $operationId,
                $content['asset_sha256']
            );
        };
    }

    /**
     * @param list<int> $communityInstanceIds
     * @param string $scheduledAtLocal Data local YYYY-MM-DDTHH:mm:ss ou YYYY-MM-DD HH:mm. Antecedência mínima de 1 minuto; repetir o mesmo valor na execução aprovada.
     * @param string $timezone Use America/Sao_Paulo.
     * @return array<string,mixed>
     */
    public function createPrepare(
        int $clientId,
        int $campaignId,
        string $message,
        array $communityInstanceIds,
        string $scheduledAtLocal,
        string $timezone,
        bool $disableReplies,
        string $idempotencyKey
    ): array {
        $this->context->requireClient($clientId, McpScopes::CREATE_SCHEDULES);
        $this->assertCampaign($clientId, $campaignId);
        $message = self::message($message);
        $ids = self::instanceIds($communityInstanceIds);
        $date = self::date($scheduledAtLocal, $timezone);
        $instances = $this->activeInstances($campaignId, $ids);
        $accounts = app(CampaignWhatsAppAccountRepository::class)->allForCampaign($campaignId, $this->context->userId());
        $connectedCount = count(array_filter($accounts, static fn (array $account): bool =>
            ($account['connection_status'] ?? null) === 'connected'
            && ($account['provisioning_status'] ?? null) === 'active'
            && (int) ($account['execution_weight'] ?? 0) > 0));
        if ($connectedCount < 1) {
            throw new DomainException('Nenhum número ativo da campanha está conectado.');
        }
        $params = self::parameters($campaignId, $message, $ids, $scheduledAtLocal, $timezone, $disableReplies);
        $prepared = app(McpApprovals::class)->prepare(
            $this->context,
            $clientId,
            McpScopes::CREATE_SCHEDULES,
            'grupizo_campaign_schedule_create',
            $params,
            ['action_key' => 'schedule_create', 'resource' => 'Campanha #' . $campaignId . ' · '
                . count($instances) . ' comunidade(s) · ' . $connectedCount . ' número(s) disponível(is) · '
                . $date->format('d/m/Y H:i:s') . ' (' . $timezone . ') · Mensagem: ' . $message
                . ($disableReplies ? ' · respostas desativadas' : '')],
            $idempotencyKey
        );
        return [...$prepared, 'campaign_id' => $campaignId, 'community_instance_ids' => $ids,
            'scheduled_at_local' => $scheduledAtLocal, 'timezone' => $timezone];
    }

    /**
     * @param array<string,mixed> $content
     * @param array<mixed> $communityInstanceIds
     * @return array<mixed>
     */
    public function createContentPrepare(
        int $clientId,
        int $campaignId,
        array $content,
        array $communityInstanceIds,
        string $scheduledAtLocal,
        string $timezone,
        string $idempotencyKey
    ): array {
        $this->context->requireClient($clientId, McpScopes::CREATE_SCHEDULES);
        $canonical = self::scheduledContent($content);
        $this->resolveContentAsset($clientId, $canonical);
        $this->assertCampaign($clientId, $campaignId);
        $ids = self::instanceIds($communityInstanceIds);
        $date = self::date($scheduledAtLocal, $timezone);
        $instances = $this->activeInstances($campaignId, $ids);
        $accounts = app(CampaignWhatsAppAccountRepository::class)->allForCampaign($campaignId, $this->context->userId());
        $connectedCount = count(array_filter($accounts, static fn (array $account): bool =>
            ($account['connection_status'] ?? null) === 'connected'
            && ($account['provisioning_status'] ?? null) === 'active'
            && (int) ($account['execution_weight'] ?? 0) > 0));
        if ($connectedCount < 1) {
            throw new DomainException('Nenhum número ativo da campanha está conectado.');
        }
        $params = self::contentParameters($campaignId, $canonical, $ids, $scheduledAtLocal, $timezone);
        $summary = $canonical['type'] === 'poll' ? $canonical['question'] : $canonical['text'];
        $prepared = app(McpApprovals::class)->prepare(
            $this->context,
            $clientId,
            McpScopes::CREATE_SCHEDULES,
            'grupizo_campaign_schedule_content_create',
            $params,
            ['action_key' => 'schedule_create', 'resource' => 'Campanha #' . $campaignId . ' · '
                . count($instances) . ' comunidade(s) · ' . $connectedCount . ' número(s) · '
                . $date->format('d/m/Y H:i:s') . ' (' . $timezone . ') · ' . $canonical['type']
                . ' · ' . $summary . ' · SHA-256 ' . app(McpContentSnapshot::class)->hash($canonical)],
            $idempotencyKey
        );
        return [...$prepared, 'campaign_id' => $campaignId, 'community_instance_ids' => $ids,
            'content_type' => $canonical['type'], 'content_sha256' => app(McpContentSnapshot::class)->hash($canonical),
            'scheduled_at_local' => $scheduledAtLocal, 'timezone' => $timezone];
    }

    /**
     * @param array<string,mixed> $content
     * @param array<mixed> $communityInstanceIds
     * @return array<mixed>
     */
    public function createContent(
        int $clientId,
        int $campaignId,
        array $content,
        array $communityInstanceIds,
        string $scheduledAtLocal,
        string $timezone,
        string $approvalId
    ): array {
        $this->context->requireClient($clientId, McpScopes::CREATE_SCHEDULES);
        $canonical = self::scheduledContent($content);
        $ids = self::instanceIds($communityInstanceIds);
        $params = self::contentParameters($campaignId, $canonical, $ids, $scheduledAtLocal, $timezone);
        $hash = hash('sha256', json_encode($params, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
        $existing = self::byApproval($approvalId);
        if (is_array($existing)) {
            $this->assertExisting($existing, $clientId, $campaignId, $hash);
            if (!is_string($existing['content_json'] ?? null) || $existing['content_json'] === '') {
                throw new DomainException('O agendamento aprovado não contém este formato.');
            }
        } else {
            $assetPath = $this->resolveContentAsset($clientId, $canonical);
            $date = self::date($scheduledAtLocal, $timezone);
            $this->assertCampaign($clientId, $campaignId);
            $pdo = LegacyDb::connection();
            LegacyDb::begin();
            try {
                app(McpApprovals::class)->consume(
                    $this->context,
                    $approvalId,
                    $clientId,
                    McpScopes::CREATE_SCHEDULES,
                    'grupizo_campaign_schedule_content_create',
                    $params
                );
                $instances = $this->activeInstances($campaignId, $ids);
                $campaign = app(CampaignRepository::class)->forUser($campaignId, $this->context->userId());
                if (!is_array($campaign)) {
                    throw new DomainException('Campanha não autorizada.');
                }
                app(CampaignWhatsAppAccountRepository::class)->ensurePrimaryAccount($pdo, $campaignId, (int) $campaign['whatsapp_account_id']);
                if (isset($canonical['asset_id'])) {
                    $this->resolveContentAsset($clientId, $canonical);
                }
                $isPoll = $canonical['type'] === 'poll';
                $broadcastId = app(CampaignRepository::class)->createBroadcast(
                    $campaignId,
                    $this->context->userId(),
                    $isPoll ? $canonical['question'] : $canonical['text'],
                    $canonical['type'] === 'image' ? $assetPath : null,
                    'scheduled',
                    'draft',
                    app(CampaignScheduleDate::class)->campaignScheduleStorageDate($date),
                    $instances,
                    $isPoll ? false : $canonical['disable_replies'],
                    $isPoll ? $canonical['options'] : null,
                    $isPoll ? $canonical['selectable_count'] : null,
                    $canonical['type'] === 'audio' ? $assetPath : null
                );
                $insert = $pdo->prepare('INSERT INTO mcp_schedule_creations '
                    . '(approval_id,authorization_id,user_id,client_id,campaign_id,broadcast_id,params_sha256,operation_id,content_json) '
                    . 'VALUES (:approval_id,:authorization_id,:user_id,:client_id,:campaign_id,:broadcast_id,:params_sha256,:operation_id,:content_json)');
                $insert->execute(['approval_id' => $approvalId, 'authorization_id' => $this->context->authorizationId(),
                    'user_id' => $this->context->userId(), 'client_id' => $clientId, 'campaign_id' => $campaignId,
                    'broadcast_id' => $broadcastId, 'params_sha256' => $hash,
                    'operation_id' => 'campaign-broadcast-' . $broadcastId,
                    'content_json' => json_encode($canonical, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)]);
                app(AuditLogger::class)->recordStrict('mcp_campaign_schedule_content_create_requested', $this->context->userId(), [
                    'client_id' => $clientId, 'resource_type' => 'schedule', 'resource_id' => $broadcastId,
                    'mcp_tool' => 'grupizo_campaign_schedule_content_create',
                    'mcp_grant_id' => $this->context->authorizationId(),
                    'mcp_approval_hash' => hash('sha256', $approvalId), 'target_count' => count($instances),
                    'content_type' => $canonical['type'], 'content_sha256' => app(McpContentSnapshot::class)->hash($canonical),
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
        return $this->advance($approvalId, false);
    }

    /**
     * @param list<int> $communityInstanceIds
     * @return array<mixed>
     */
    public function create(
        int $clientId,
        int $campaignId,
        string $message,
        array $communityInstanceIds,
        string $scheduledAtLocal,
        string $timezone,
        bool $disableReplies,
        string $approvalId
    ): array {
        $this->context->requireClient($clientId, McpScopes::CREATE_SCHEDULES);
        $message = self::message($message);
        $ids = self::instanceIds($communityInstanceIds);
        $params = self::parameters($campaignId, $message, $ids, $scheduledAtLocal, $timezone, $disableReplies);
        $hash = hash('sha256', json_encode($params, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
        $existing = self::byApproval($approvalId);
        if (is_array($existing)) {
            $this->assertExisting($existing, $clientId, $campaignId, $hash);
        } else {
            $date = self::date($scheduledAtLocal, $timezone);
            $this->assertCampaign($clientId, $campaignId);
            $pdo = LegacyDb::connection();
            LegacyDb::begin();
            try {
                app(McpApprovals::class)->consume(
                    $this->context,
                    $approvalId,
                    $clientId,
                    McpScopes::CREATE_SCHEDULES,
                    'grupizo_campaign_schedule_create',
                    $params
                );
                $instances = $this->activeInstances($campaignId, $ids);
                $campaign = app(CampaignRepository::class)->forUser($campaignId, $this->context->userId());
                if (!is_array($campaign)) {
                    throw new DomainException('Campanha não autorizada.');
                }
                app(CampaignWhatsAppAccountRepository::class)->ensurePrimaryAccount($pdo, $campaignId, (int) $campaign['whatsapp_account_id']);
                // O registro fica como rascunho até o conector confirmar o job. Nenhum worker o envia nessa fase.
                $broadcastId = app(CampaignRepository::class)->createBroadcast(
                    $campaignId,
                    $this->context->userId(),
                    $message,
                    null,
                    'scheduled',
                    'draft',
                    app(CampaignScheduleDate::class)->campaignScheduleStorageDate($date),
                    $instances,
                    $disableReplies
                );
                $operationId = 'campaign-broadcast-' . $broadcastId;
                $insert = $pdo->prepare('INSERT INTO mcp_schedule_creations '
                    . '(approval_id,authorization_id,user_id,client_id,campaign_id,broadcast_id,params_sha256,operation_id) '
                    . 'VALUES (:approval_id,:authorization_id,:user_id,:client_id,:campaign_id,:broadcast_id,:params_sha256,:operation_id)');
                $insert->execute(['approval_id' => $approvalId, 'authorization_id' => $this->context->authorizationId(),
                    'user_id' => $this->context->userId(), 'client_id' => $clientId, 'campaign_id' => $campaignId,
                    'broadcast_id' => $broadcastId, 'params_sha256' => $hash, 'operation_id' => $operationId]);
                app(AuditLogger::class)->recordStrict('mcp_campaign_schedule_create_requested', $this->context->userId(), [
                    'client_id' => $clientId, 'resource_type' => 'schedule', 'resource_id' => $broadcastId,
                    'mcp_tool' => 'grupizo_campaign_schedule_create', 'mcp_grant_id' => $this->context->authorizationId(),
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
        app(WorkerRuntime::class)->signal('mcp-write', $approvalId);
        return $this->advance($approvalId, false);
    }

    /**
     * Consulta e reconcilia somente via GET; jamais cria outro job.
     * @return array<mixed>
     */
    public function createStatus(int $clientId, string $approvalId): array
    {
        $this->context->requireClient($clientId, McpScopes::CREATE_SCHEDULES);
        $row = self::byApproval($approvalId);
        if (!is_array($row) || (int) $row['client_id'] !== $clientId
            || (int) $row['authorization_id'] !== $this->context->authorizationId()
            || (int) $row['user_id'] !== $this->context->userId()) {
            throw new DomainException('Operação de agendamento não encontrada.');
        }
        return $this->advance($approvalId, false);
    }

    /** @return array<mixed> */
    public static function pending(int $limit = 20): array
    {
        return LegacyDb::connection()->query("SELECT approval_id FROM mcp_schedule_creations WHERE status IN ('pending_routing','ready','dispatching','uncertain') ORDER BY updated_at,approval_id LIMIT "
            . max(1, min(100, $limit)))->fetchAll(PDO::FETCH_COLUMN);
    }

    /**
     * Only workers may submit. Started operations recover without new authorization or POST.
     * @return array<mixed>
     */
    public static function processOne(
        string $approvalId,
        ?Closure $scheduleConnector = null,
        ?Closure $operationStatus = null,
        ?Closure $connectionStatus = null,
        ?Closure $scheduleContentConnector = null
    ): array {
        $row = self::byApproval($approvalId);
        if (!is_array($row)) {
            throw new DomainException('Operação de agendamento não encontrada.');
        }
        $context = new McpTokenContext(
            (int) $row['user_id'],
            (int) $row['authorization_id'],
            new McpAuthorizationRepository(LegacyDb::connection()),
            [McpScopes::CREATE_SCHEDULES]
        );
        return (new self(
            $context,
            $scheduleConnector,
            $operationStatus,
            $connectionStatus,
            $scheduleContentConnector
        ))->advance($approvalId, true);
    }

    /** @return array<string,mixed> */
    private function advance(string $approvalId, bool $mayCreateJob): array
    {
        $row = self::byApproval($approvalId);
        if (!is_array($row)) {
            throw new DomainException('Operação de agendamento não encontrada.');
        }
        $clientId = (int) $row['client_id'];
        $this->assertExisting($row, $clientId, (int) $row['campaign_id'], (string) $row['params_sha256']);
        $pdo = LegacyDb::connection();
        if ($mayCreateJob && in_array($row['status'], ['pending_routing','ready'], true)) {
            try {
                $this->context->requireClient($clientId, McpScopes::CREATE_SCHEDULES);
                if (!LegacyConfig::bool('MCP_WRITE_APPROVALS_ENABLED', false)) {
                    throw new DomainException('Operações desativadas.');
                }
            } catch (DomainException) {
                $pdo->prepare("UPDATE mcp_schedule_creations SET status='rejected',updated_at=CURRENT_TIMESTAMP WHERE approval_id=? AND status IN ('pending_routing','ready')")->execute([$approvalId]);
                return self::result($row, 'rejected');
            }
        }
        if ((string) $row['status'] === 'pending_routing' && $mayCreateJob) {
            try {
                $assignment = app(CampaignWhatsAppAccountRepository::class)->assignBroadcastTargets(
                    (int) $row['broadcast_id'],
                    (int) $row['campaign_id'],
                    $this->context->userId()
                );
                $connectionId = (string) $assignment['coordinator']['connection_id'];
                $routes = $assignment['routes'];
                $set = $pdo->prepare("UPDATE mcp_schedule_creations SET status = 'ready', connection_id = :connection_id, "
                    . "routes_json = :routes_json, updated_at = CURRENT_TIMESTAMP WHERE approval_id = :approval_id AND status = 'pending_routing'");
                $set->execute(['connection_id' => $connectionId, 'routes_json' => json_encode($routes, JSON_THROW_ON_ERROR),
                    'approval_id' => $approvalId]);
            } catch (Throwable $exception) {
                Log::warning('MCP schedule routing pending: approval=' . hash('sha256', $approvalId) . ' ' . $exception::class);
                return self::result($row, 'pending_routing');
            }
            $row = self::byApproval($approvalId);
        }
        if (!is_array($row)) {
            throw new RuntimeException('Operação de agendamento indisponível.');
        }
        if ((string) $row['status'] === 'ready' && $mayCreateJob) {
            $this->assertCampaign($clientId, (int) $row['campaign_id']);
            $broadcast = self::broadcast($row);
            $date = new DateTimeImmutable((string) $broadcast['scheduled_for'], new DateTimeZone('America/Sao_Paulo'));
            if ($date <= new DateTimeImmutable('+60 seconds', new DateTimeZone('America/Sao_Paulo'))) {
                $pdo->prepare("UPDATE mcp_schedule_creations SET status = 'expired', updated_at = CURRENT_TIMESTAMP WHERE approval_id = :id AND status = 'ready'")
                    ->execute(['id' => $approvalId]);
                app(CampaignRepository::class)->markBroadcastFailed((int) $row['broadcast_id'], (int) $row['campaign_id'], $this->context->userId());
                return self::result($row, 'expired');
            }
            $routes = json_decode((string) $row['routes_json'], true, 32, JSON_THROW_ON_ERROR);
            if (!is_array($routes) || $routes === []) {
                throw new RuntimeException('Rotas do agendamento inválidas.');
            }
            $this->assertRoutesCurrent($row, $routes);
            $connectionIds = array_values(array_unique(array_merge(
                [(string) $row['connection_id']],
                array_map(static fn (array $route): string => (string) $route['connectionId'], $routes)
            )));
            foreach ($connectionIds as $connectionId) {
                $live = ($this->connectionStatus)($connectionId);
                if (!is_array($live) || (string) ($live['status'] ?? '') !== 'connected') {
                    return self::result($row, 'waiting_for_connection');
                }
            }
            $scheduledContent = null;
            $scheduledAssetPath = null;
            if (is_string($row['content_json'] ?? null) && $row['content_json'] !== '') {
                $decoded = json_decode($row['content_json'], true, 32, JSON_THROW_ON_ERROR);
                if (!is_array($decoded)) {
                    throw new DomainException('Conteúdo do agendamento inválido.');
                }
                $scheduledContent = self::scheduledContent($decoded);
                $scheduledAssetPath = $this->resolveContentAsset($clientId, $scheduledContent);
            }
            $claim = $pdo->prepare("UPDATE mcp_schedule_creations SET status = 'dispatching', updated_at = CURRENT_TIMESTAMP "
                . "WHERE approval_id = :id AND status = 'ready'");
            $claim->execute(['id' => $approvalId]);
            if ($claim->rowCount() === 1) {
                // Revalidate after connection probes and before the one external start.
                try {
                    $this->context->requireClient($clientId, McpScopes::CREATE_SCHEDULES);
                    if (!LegacyConfig::bool('MCP_WRITE_APPROVALS_ENABLED', false)) {
                        throw new DomainException('Operações desativadas.');
                    }
                } catch (DomainException) {
                    $pdo->prepare("UPDATE mcp_schedule_creations SET status='rejected',updated_at=CURRENT_TIMESTAMP WHERE approval_id=? AND status='dispatching'")->execute([$approvalId]);
                    return self::result($row, 'rejected');
                }
                $communities = array_map(static fn (array $route): string => (string) $route['communityId'], $routes);
                $connectorResult = null;
                try {
                    $utcTime = $date->setTimezone(new DateTimeZone('UTC'))->format(DATE_ATOM);
                    if (is_array($scheduledContent)) {
                        $connectorResult = ($this->scheduleContentConnector)(
                            (string) $row['connection_id'],
                            $communities,
                            $scheduledContent,
                            $scheduledAssetPath,
                            $utcTime,
                            (string) $row['operation_id'],
                            $routes
                        );
                    } else {
                        $connectorResult = ($this->scheduleConnector)(
                            (string) $row['connection_id'],
                            $communities,
                            (string) $broadcast['message_text'],
                            $utcTime,
                            (string) $row['operation_id'],
                            (bool) $broadcast['disable_replies'],
                            $routes
                        );
                    }
                } catch (Throwable $exception) {
                    Log::warning('MCP schedule submission uncertain: approval=' . hash('sha256', $approvalId) . ' ' . $exception::class);
                }
                $jobId = self::jobId($connectorResult);
                if ($jobId !== '') {
                    return $this->confirmJob($row, $jobId);
                }
            }
            $row = self::byApproval($approvalId);
        }
        if (!is_array($row)) {
            throw new RuntimeException('Operação de agendamento indisponível.');
        }
        if (in_array((string) $row['status'], ['dispatching', 'uncertain'], true)) {
            $remote = null;
            try {
                $remote = ($this->operationStatus)((string) $row['connection_id'], (string) $row['operation_id']);
            } catch (Throwable $exception) {
                Log::warning('MCP schedule status uncertain: ' . $exception::class);
            }
            $jobId = self::jobId($remote);
            if ($jobId !== '') {
                return $this->confirmJob($row, $jobId);
            }
            $pdo->prepare("UPDATE mcp_schedule_creations SET status = 'uncertain', updated_at = CURRENT_TIMESTAMP "
                . "WHERE approval_id = :id AND status = 'dispatching'")->execute(['id' => $approvalId]);
            app(CampaignRepository::class)->markBroadcastUnknown((int) $row['broadcast_id'], (int) $row['campaign_id'], $this->context->userId());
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
            $lock = $pdo->prepare('SELECT status,connector_job_id FROM mcp_schedule_creations WHERE approval_id = :id'
                . (LegacyDb::supportsForUpdate() ? ' FOR UPDATE' : ''));
            $lock->execute(['id' => $row['approval_id']]);
            $current = $lock->fetch();
            if (!is_array($current)) {
                throw new DomainException('Operação de agendamento não encontrada.');
            }
            if ((string) $current['status'] === 'scheduled') {
                if (!hash_equals((string) $current['connector_job_id'], $jobId)) {
                    throw new DomainException('Job divergente para este agendamento.');
                }
                LegacyDb::commit();
                return self::result($row, 'scheduled', $jobId);
            }
            if (!in_array((string) $current['status'], ['dispatching', 'uncertain'], true)) {
                throw new DomainException('Agendamento não está aguardando confirmação do conector.');
            }
            if (!app(CampaignRepository::class)->markBroadcastScheduled(
                (int) $row['broadcast_id'],
                (int) $row['campaign_id'],
                $this->context->userId(),
                $jobId
            )) {
                throw new RuntimeException('O job foi aceito, mas o registro local exige reconciliação.');
            }
            $update = $pdo->prepare("UPDATE mcp_schedule_creations SET status = 'scheduled', connector_job_id = :job_id, "
                . "updated_at = CURRENT_TIMESTAMP WHERE approval_id = :id AND status IN ('dispatching','uncertain')");
            $update->execute(['job_id' => $jobId, 'id' => $row['approval_id']]);
            if ($update->rowCount() !== 1) {
                throw new RuntimeException('Estado do agendamento mudou durante a reconciliação.');
            }
            app(AuditLogger::class)->recordStrict('mcp_campaign_schedule_created', $this->context->userId(), [
                'client_id' => (int) $row['client_id'], 'resource_type' => 'schedule', 'resource_id' => (int) $row['broadcast_id'],
                'mcp_tool' => 'grupizo_campaign_schedule_create', 'mcp_grant_id' => $this->context->authorizationId(),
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
        return self::result($row, 'scheduled', $jobId);
    }

    /**
     * @param array<string,mixed> $row
     * @return array<mixed>
     */
    private static function result(array $row, string $status, ?string $jobId = null): array
    {
        $content = is_string($row['content_json'] ?? null) && $row['content_json'] !== ''
            ? json_decode($row['content_json'], true, 32, JSON_THROW_ON_ERROR) : null;
        return ['client_id' => (int) $row['client_id'], 'campaign_id' => (int) $row['campaign_id'],
            'schedule_type' => is_array($content) && ($content['type'] ?? null) === 'poll' ? 'poll' : 'broadcast',
            'schedule_id' => (int) $row['broadcast_id'], 'operation_id' => (string) $row['operation_id'],
            'connector_job_id' => $jobId ?? ($row['connector_job_id'] ?: null), 'status' => $status];
    }

    /** @return array<string,mixed>|false */
    private static function byApproval(string $approvalId): array|false
    {
        if (preg_match('/^[a-f0-9]{48}$/D', $approvalId) !== 1) {
            throw new InvalidArgumentException('Aprovação inválida.');
        }
        $query = LegacyDb::connection()->prepare('SELECT * FROM mcp_schedule_creations WHERE approval_id = :id');
        $query->execute(['id' => $approvalId]);
        return $query->fetch();
    }

    /** @param array<string,mixed> $row */
    private function assertExisting(array $row, int $clientId, int $campaignId, string $hash): void
    {
        if ((int) $row['authorization_id'] !== $this->context->authorizationId()
            || (int) $row['user_id'] !== $this->context->userId()
            || (int) $row['client_id'] !== $clientId || (int) $row['campaign_id'] !== $campaignId
            || !hash_equals((string) $row['params_sha256'], $hash)) {
            throw new DomainException('Operação de agendamento divergente.');
        }
    }

    /**
     * @return array<string,mixed>
     * @param array<mixed> $row
     */
    private static function broadcast(array $row): array
    {
        $query = LegacyDb::connection()->prepare('SELECT message_text,disable_replies,scheduled_for FROM campaign_broadcasts '
            . 'WHERE id = :broadcast_id AND campaign_id = :campaign_id');
        $query->execute(['broadcast_id' => $row['broadcast_id'], 'campaign_id' => $row['campaign_id']]);
        $broadcast = $query->fetch();
        if (!is_array($broadcast)) {
            throw new DomainException('Registro de agendamento indisponível.');
        }
        return $broadcast;
    }

    private function assertCampaign(int $clientId, int $campaignId): void
    {
        $campaign = app(CampaignRepository::class)->forUser($campaignId, $this->context->userId());
        if (!is_array($campaign) || (int) $campaign['client_id'] !== $clientId || (string) $campaign['status'] !== 'active') {
            throw new DomainException('Campanha ativa não autorizada.');
        }
        $query = LegacyDb::connection()->prepare('SELECT plan_code FROM users WHERE id = :id');
        $query->execute(['id' => $this->context->userId()]);
        if (!InstallationPolicy::allows('mcp')) {
            throw new DomainException('Agendamentos de disparo exigem o plano Plus.');
        }
    }

    /**
     * @param list<int> $ids
     * @return array<mixed>
     */
    private function activeInstances(int $campaignId, array $ids): array
    {
        $instances = app(CampaignRepository::class)->activeCommunityInstancesForBroadcast($campaignId, $this->context->userId(), $ids);
        if (count($instances) !== count($ids)) {
            throw new DomainException('Uma ou mais comunidades mudaram ou não estão disponíveis.');
        }
        return $instances;
    }

    /**
     * @param array<string,mixed> $row
     * @param array<mixed> $routes
     */
    private function assertRoutesCurrent(array $row, array $routes): void
    {
        $accounts = app(CampaignWhatsAppAccountRepository::class)->allForCampaign((int) $row['campaign_id'], $this->context->userId());
        $activeAccounts = [];
        foreach ($accounts as $account) {
            if (($account['provisioning_status'] ?? null) === 'active'
                && ($account['connection_status'] ?? null) === 'connected'
                && (int) ($account['execution_weight'] ?? 0) > 0) {
                $activeAccounts[(int) $account['whatsapp_account_id']] = (string) $account['connection_id'];
            }
        }
        $query = LegacyDb::connection()->prepare('SELECT community_instance_id,community_jid FROM campaign_broadcast_targets WHERE broadcast_id = :id');
        $query->execute(['id' => $row['broadcast_id']]);
        $targets = $query->fetchAll();
        $ids = array_map(static fn (array $target): int => (int) $target['community_instance_id'], $targets);
        $live = $this->activeInstances((int) $row['campaign_id'], $ids);
        $liveJids = [];
        foreach ($live as $instance) {
            $liveJids[(string) $instance['community_jid']] = true;
        }
        if (count($routes) !== count($targets) || count($live) !== count($targets)) {
            throw new DomainException('Os destinos do agendamento mudaram. Nenhum job foi criado.');
        }
        foreach ($routes as $route) {
            $jid = (string) ($route['communityId'] ?? '');
            $accountId = (int) ($route['whatsappAccountId'] ?? 0);
            if (!isset($liveJids[$jid]) || ($activeAccounts[$accountId] ?? null) !== (string) ($route['connectionId'] ?? '')) {
                throw new DomainException('Os destinos ou números do agendamento mudaram. Nenhum job foi criado.');
            }
        }
    }

    private static function date(string $local, string $timezone): DateTimeImmutable
    {
        if ($timezone !== 'America/Sao_Paulo') {
            throw new \Mcp\Exception\ToolCallException('Use o fuso America/Sao_Paulo do painel.');
        }
        // Normalize only the date used for validation/transport. The original approved
        // parameters remain unchanged so existing approvals and replay hashes stay valid.
        if (preg_match('/^\d{4}-\d{2}-\d{2}[ T]\d{2}:\d{2}(?::\d{2})?$/D', $local) !== 1) {
            throw new \Mcp\Exception\ToolCallException('scheduledAtLocal inválido. Use YYYY-MM-DDTHH:mm:ss ou YYYY-MM-DD HH:mm, no fuso America/Sao_Paulo.');
        }
        $canonical = str_replace(' ', 'T', $local);
        if (strlen($canonical) === 16) {
            $canonical .= ':00';
        }
        try {
            $date = app(CampaignScheduleDate::class)->parseBroadcastSchedule($canonical);
        } catch (LogicException $error) {
            throw new \Mcp\Exception\ToolCallException($error->getMessage());
        }
        if ($date <= new DateTimeImmutable('+60 seconds', new DateTimeZone('America/Sao_Paulo'))) {
            throw new \Mcp\Exception\ToolCallException('Agende com pelo menos um minuto de antecedência para a confirmação MCP.');
        }
        return $date;
    }

    private static function message(string $value): string
    {
        $value = trim($value);
        if ($value === '' || mb_strlen($value) > 4000
            || preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', $value) === 1) {
            throw new InvalidArgumentException('Mensagem de texto inválida ou acima de 4.000 caracteres.');
        }
        return $value;
    }

    /**
     * @param array<string,mixed> $content
     * @return array<mixed>
     */
    private static function scheduledContent(array $content): array
    {
        $canonical = app(McpContentSnapshot::class)->normalize($content);
        if (!in_array($canonical['type'], ['image', 'audio', 'poll'], true)) {
            throw new InvalidArgumentException('Este agendamento aceita imagem, áudio ou enquete.');
        }
        return $canonical;
    }

    /** @param array<string,mixed> $content */
    private function resolveContentAsset(int $clientId, array $content): ?string
    {
        if (!isset($content['asset_id'])) {
            return null;
        }
        $kind = $content['type'] === 'audio' ? 'audio' : 'image';
        return app(McpContentAssets::class)->resolve(
            $this->context,
            $clientId,
            McpScopes::CREATE_SCHEDULES,
            $content['asset_id'],
            $content['asset_sha256'],
            $kind,
            'message'
        )['path'];
    }

    /**
     * @param array<string,mixed> $content
     * @param array<mixed> $ids
     * @return array<mixed>
     */
    private static function contentParameters(
        int $campaignId,
        array $content,
        array $ids,
        string $local,
        string $timezone
    ): array {
        return ['campaignId' => $campaignId, 'content' => $content, 'communityInstanceIds' => $ids,
            'scheduledAtLocal' => $local, 'timezone' => $timezone];
    }

    /**
     * @param array<mixed> $ids
     * @return array<mixed>
     */
    private static function instanceIds(array $ids): array
    {
        if ($ids === [] || count($ids) > 100 || array_filter($ids, static fn (mixed $id): bool => !is_int($id) || $id < 1) !== []
            || count(array_unique($ids)) !== count($ids)) {
            throw new InvalidArgumentException('Selecione de 1 a 100 comunidades distintas por ID real.');
        }
        sort($ids, SORT_NUMERIC);
        return $ids;
    }

    /**
     * @param list<int> $ids
     * @return array<mixed>
     */
    private static function parameters(int $campaignId, string $message, array $ids, string $local, string $timezone, bool $disableReplies): array
    {
        return ['campaignId' => $campaignId, 'message' => $message, 'communityInstanceIds' => $ids,
            'scheduledAtLocal' => $local, 'timezone' => $timezone, 'disableReplies' => $disableReplies];
    }

    /** @param null|array<mixed> $result */
    private static function jobId(?array $result): string
    {
        $id = is_array($result) ? (string) ($result['jobId'] ?? $result['id'] ?? '') : '';
        return preg_match('/^[0-9a-f]{8}-(?:[0-9a-f]{4}-){3}[0-9a-f]{12}$/iD', $id) === 1 ? $id : '';
    }
}
