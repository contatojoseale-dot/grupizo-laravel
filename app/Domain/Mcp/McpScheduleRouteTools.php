<?php

declare(strict_types=1);

namespace App\Domain\Mcp;

use App\Domain\Campaigns\CampaignRepository;
use App\Domain\Campaigns\CampaignWhatsAppAccountRepository;
use App\Domain\Media\ManagedMedia;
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
use PDO;
use RuntimeException;
use Throwable;

/** Changes recipients and explicit senders on the same guarded connector job. */
final class McpScheduleRouteTools
{
    private Closure $editConnector;
    private Closure $statusConnector;

    public function __construct(private McpTokenContext $context, ?Closure $editConnector = null, ?Closure $statusConnector = null)
    {
        $this->editConnector = $editConnector ?? static fn (
            string $connectionId,
            string $jobId,
            string $operationId,
            int $revision,
            string $scheduledAt,
            string $message,
            bool $disableReplies,
            array $communityIds,
            array $routes,
            ?array $content = null,
            ?string $contentRevision = null
        ): ?array => app(WhatsAppConnector::class)->editScheduledCommunityBroadcast(
            $connectionId,
            $jobId,
            $operationId,
            $revision,
            $scheduledAt,
            $message,
            $disableReplies,
            $communityIds,
            $routes,
            $content,
            $contentRevision
        );
        $this->statusConnector = $statusConnector ?? static fn (string $connectionId, string $jobId): ?array =>
            app(WhatsAppConnector::class)->broadcastStatus($connectionId, $jobId);
    }

    /**
     * @param list<array<string,mixed>> $destinations
     * @return array<mixed>
     */
    public function prepare(int $clientId, int $campaignId, int $scheduleId, array $destinations, string $idempotencyKey): array
    {
        $this->context->requireClient($clientId, McpScopes::EDIT_SCHEDULE_ROUTES);
        $schedule = $this->owned($clientId, $campaignId, $scheduleId);
        $old = self::targets($scheduleId);
        $remote = ($this->statusConnector)((string) $schedule['connection_id'], (string) $schedule['connector_job_id']);
        if (!self::remoteMatchesCurrent($schedule, $old, $remote)) {
            throw new DomainException('Agendamento e conector divergiram; não é seguro trocar as rotas.');
        }
        $new = $this->resolveDestinations($campaignId, $destinations);
        $expected = ['revision' => (int) $remote['revision'], 'targets_sha256' => self::hashTargets($old),
            'scheduled_for' => (string) $schedule['scheduled_for'],
            'message_sha256' => hash('sha256', (string) $schedule['message_text']),
            'disable_replies' => (bool) $schedule['disable_replies'],
            'connector_job_id' => (string) $schedule['connector_job_id']];
        if (self::hasRichContent($schedule)) {
            $descriptor = self::storedContent($schedule);
            $expected['content_revision'] = McpScheduleEditTools::descriptorHash($descriptor);
            if (!hash_equals($expected['content_revision'], (string) ($remote['contentRevision'] ?? ''))) {
                throw new DomainException('Conteúdo do agendamento divergiu do conector.');
            }
        }
        $params = self::parameters($campaignId, $scheduleId, $expected, $new);
        $prepared = app(McpApprovals::class)->prepare(
            $this->context,
            $clientId,
            McpScopes::EDIT_SCHEDULE_ROUTES,
            'grupizo_campaign_schedule_routes_edit',
            $params,
            ['action_key' => 'schedule_edit', 'resource' => 'Campanha #' . $campaignId . ' · agendamento #' . $scheduleId
                . ' · ' . count($old) . ' → ' . count($new) . ' comunidade(s) · emissores: '
                . implode(', ', array_values(array_unique(array_column($new, 'connection_id'))))],
            $idempotencyKey
        );
        return [...$prepared, 'expected_state' => $expected, 'destinations' => self::publicDestinations($new)];
    }

    /**
     * @param array<string,mixed> $expectedState
     * @param array<mixed> $destinations
     * @return array<mixed>
     */
    public function edit(
        int $clientId,
        int $campaignId,
        int $scheduleId,
        array $expectedState,
        array $destinations,
        string $approvalId
    ): array {
        $this->context->requireClient($clientId, McpScopes::EDIT_SCHEDULE_ROUTES);
        $expected = self::expected($expectedState);
        $new = $this->resolveDestinations($campaignId, $destinations);
        $params = self::parameters($campaignId, $scheduleId, $expected, $new);
        $hash = hash('sha256', json_encode($params, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
        $existing = self::byApproval($approvalId);
        if (is_array($existing)) {
            $this->assertExisting($existing, $clientId, $campaignId, $scheduleId, $hash);
        } else {
            $pdo = LegacyDb::connection();
            LegacyDb::begin();
            try {
                app(McpApprovals::class)->consume(
                    $this->context,
                    $approvalId,
                    $clientId,
                    McpScopes::EDIT_SCHEDULE_ROUTES,
                    'grupizo_campaign_schedule_routes_edit',
                    $params
                );
                $lock = $pdo->prepare('SELECT id FROM campaign_broadcasts WHERE id = :id AND campaign_id = :campaign_id'
                    . (LegacyDb::supportsForUpdate() ? ' FOR UPDATE' : ''));
                $lock->execute(['id' => $scheduleId, 'campaign_id' => $campaignId]);
                if ($lock->fetchColumn() === false) {
                    throw new DomainException('Agendamento não encontrado.');
                }
                $schedule = $this->owned($clientId, $campaignId, $scheduleId);
                $descriptor = self::approvedContent($schedule, $expected['content_revision'] ?? null);
                if ((string) $schedule['scheduled_for'] !== $expected['scheduled_for']
                    || !hash_equals(hash('sha256', (string) $schedule['message_text']), $expected['message_sha256'])
                    || (bool) $schedule['disable_replies'] !== $expected['disable_replies']
                    || (string) $schedule['connector_job_id'] !== $expected['connector_job_id']
                    || !hash_equals(self::hashTargets(self::targets($scheduleId)), $expected['targets_sha256'])) {
                    throw new DomainException('O agendamento mudou. Prepare a operação novamente.');
                }
                $connectionId = (string) $schedule['connection_id'];
                $jobId = (string) $schedule['connector_job_id'];
                if (app(McpScheduleCancellation::class)->hasBlockingIntent($connectionId, $jobId)) {
                    throw new DomainException('Outra operação deste agendamento está pendente.');
                }
                $insert = $pdo->prepare('INSERT INTO mcp_schedule_route_edits '
                    . '(approval_id,authorization_id,user_id,client_id,campaign_id,schedule_id,connection_id,connector_job_id,'
                    . 'operation_id,params_sha256,expected_revision,expected_scheduled_for,expected_message_sha256,'
                    . 'expected_disable_replies,expected_targets_sha256,new_targets_json,expected_content_json) VALUES '
                    . '(:approval_id,:authorization_id,:user_id,:client_id,:campaign_id,:schedule_id,:connection_id,:connector_job_id,'
                    . ':operation_id,:params_sha256,:expected_revision,:expected_scheduled_for,:expected_message_sha256,'
                    . ':expected_disable_replies,:expected_targets_sha256,:new_targets_json,:expected_content_json)');
                $insert->execute(['approval_id' => $approvalId, 'authorization_id' => $this->context->authorizationId(),
                    'user_id' => $this->context->userId(), 'client_id' => $clientId, 'campaign_id' => $campaignId,
                    'schedule_id' => $scheduleId, 'connection_id' => $connectionId, 'connector_job_id' => $jobId,
                    'operation_id' => 'mcp-schedule-edit-' . $approvalId, 'params_sha256' => $hash,
                    'expected_revision' => $expected['revision'], 'expected_scheduled_for' => $expected['scheduled_for'],
                    'expected_message_sha256' => $expected['message_sha256'],
                    'expected_disable_replies' => $expected['disable_replies'] ? 1 : 0,
                    'expected_content_json' => $descriptor === null ? null : json_encode($descriptor, JSON_THROW_ON_ERROR),
                    'expected_targets_sha256' => $expected['targets_sha256'],
                    'new_targets_json' => json_encode($new, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)]);
                app(AuditLogger::class)->recordStrict('mcp_campaign_schedule_routes_requested', $this->context->userId(), [
                    'client_id' => $clientId, 'resource_type' => 'schedule', 'resource_id' => $scheduleId,
                    'mcp_tool' => 'grupizo_campaign_schedule_routes_edit', 'mcp_grant_id' => $this->context->authorizationId(),
                    'mcp_approval_hash' => hash('sha256', $approvalId), 'target_count' => count($new)]);
                LegacyDb::commit();
            } catch (Throwable $error) {
                if ($pdo->inTransaction()) {
                    LegacyDb::rollBack();
                }
                // Two callers may observe no intent before one consumes the approval.
                // A later caller must join the persisted operation, never PATCH again.
                $raced = self::byApproval($approvalId);
                if (is_array($raced)) {
                    $this->assertExisting($raced, $clientId, $campaignId, $scheduleId, $hash);
                    return $this->advance($approvalId, false);
                }
                throw $error;
            }
        }
        app(WorkerRuntime::class)->signal('mcp-write', $approvalId);
        return $this->advance($approvalId, false);
    }

    /**
     * GET-only reconciliation.
     * @return array<mixed>
     */
    public function editStatus(int $clientId, string $approvalId): array
    {
        $this->context->requireClient($clientId, McpScopes::EDIT_SCHEDULE_ROUTES);
        $row = self::byApproval($approvalId);
        if (!is_array($row) || (int) $row['client_id'] !== $clientId
            || (int) $row['authorization_id'] !== $this->context->authorizationId()
            || (int) $row['user_id'] !== $this->context->userId()) {
            throw new DomainException('Edição de rotas não encontrada.');
        }
        return $this->advance($approvalId, false);
    }

    public static function hasBlockingIntent(string $connectionId, string $jobId): bool
    {
        $query = LegacyDb::connection()->prepare("SELECT 1 FROM mcp_schedule_route_edits WHERE connection_id = :connection_id "
            . "AND connector_job_id = :job_id AND status IN ('pending','dispatching','uncertain') LIMIT 1");
        $query->execute(['connection_id' => $connectionId, 'job_id' => $jobId]);
        return $query->fetchColumn() !== false;
    }

    /** @return list<array<string,mixed>> */
    public static function pending(int $limit = 50): array
    {
        $query = LegacyDb::connection()->prepare("SELECT * FROM mcp_schedule_route_edits "
            . "WHERE status IN ('pending','dispatching','uncertain') ORDER BY created_at ASC LIMIT :limit");
        $query->bindValue(':limit', max(1, min(200, $limit)), PDO::PARAM_INT);
        $query->execute();
        return $query->fetchAll();
    }

    public static function expireUnclaimed(string $approvalId): bool
    {
        $query = LegacyDb::connection()->prepare("UPDATE mcp_schedule_route_edits SET status = 'rejected', updated_at = CURRENT_TIMESTAMP "
            . "WHERE approval_id = :id AND status = 'pending' AND created_at < :stale");
        $query->execute(['id' => $approvalId, 'stale' => gmdate('Y-m-d H:i:s', time() - 120)]);
        return $query->rowCount() === 1;
    }

    /** @return array<string,mixed> */
    private function advance(string $approvalId, bool $mayPatch): array
    {
        $row = self::byApproval($approvalId);
        if (!is_array($row)) {
            throw new DomainException('Edição de rotas não encontrada.');
        }
        $mayPatch = $mayPatch && LegacyConfig::bool('MCP_WRITE_SCHEDULE_ROUTING_ENABLED', false)
            && LegacyConfig::bool('MCP_WRITE_APPROVALS_ENABLED', false);
        if ((string) $row['status'] === 'pending' && $mayPatch) {
            $claim = LegacyDb::connection()->prepare("UPDATE mcp_schedule_route_edits SET status = 'dispatching', updated_at = CURRENT_TIMESTAMP "
                . "WHERE approval_id = :id AND status = 'pending'");
            $claim->execute(['id' => $approvalId]);
            if ($claim->rowCount() === 1) {
                $submitted = false;
                try {
                    $this->context->requireClient((int) $row['client_id'], McpScopes::EDIT_SCHEDULE_ROUTES);
                    $schedule = $this->owned((int) $row['client_id'], (int) $row['campaign_id'], (int) $row['schedule_id']);
                    if ((string) $schedule['scheduled_for'] !== (string) $row['expected_scheduled_for']
                        || !hash_equals(hash('sha256', (string) $schedule['message_text']), (string) $row['expected_message_sha256'])
                        || (bool) $schedule['disable_replies'] !== (bool) $row['expected_disable_replies']
                        || !hash_equals(
                            self::hashTargets(self::targets((int) $row['schedule_id'])),
                            (string) $row['expected_targets_sha256']
                        )) {
                        throw new DomainException('Agendamento alterado após aprovação; alteração externa não iniciada.');
                    }
                    $new = self::decodeTargets((string) $row['new_targets_json']);
                    if ($this->resolveDestinations((int) $row['campaign_id'], self::publicDestinations($new)) !== $new) {
                        throw new DomainException('Destinos ou emissores alterados após aprovação.');
                    }
                    $content = empty($row['expected_content_json']) ? null : json_decode($row['expected_content_json'], true, 32, JSON_THROW_ON_ERROR);
                    $contentRevision = $content === null ? null : McpScheduleEditTools::descriptorHash($content);
                    self::approvedContent($schedule, $contentRevision);
                    $submitted = true;
                    ($this->editConnector)(
                        (string) $row['connection_id'],
                        (string) $row['connector_job_id'],
                        (string) $row['operation_id'],
                        (int) $row['expected_revision'],
                        self::utc((string) $schedule['scheduled_for']),
                        (string) $schedule['message_text'],
                        (bool) $schedule['disable_replies'],
                        array_column($new, 'community_jid'),
                        self::routes($new),
                        $content === null ? null : array_intersect_key($content, array_flip(['imagePath','audioPath','poll','mediaSha256'])),
                        $contentRevision
                    );
                } catch (Throwable $error) {
                    if (!$submitted) {
                        LegacyDb::connection()->prepare("UPDATE mcp_schedule_route_edits SET status = 'rejected', "
                            . "updated_at = CURRENT_TIMESTAMP WHERE approval_id = :id AND status = 'dispatching'")
                            ->execute(['id' => $approvalId]);
                    }
                    Log::warning(($submitted ? 'MCP schedule route edit uncertain: ' : 'MCP schedule route edit rejected before PATCH: ')
                        . $error::class);
                }
            }
        }
        $result = self::reconcile($approvalId, $this->statusConnector);
        if ($result['status'] === 'pending_confirmation') {
            LegacyDb::connection()->prepare("UPDATE mcp_schedule_route_edits SET status = 'uncertain', updated_at = CURRENT_TIMESTAMP "
                . "WHERE approval_id = :id AND status = 'dispatching'")->execute(['id' => $approvalId]);
        }
        return $result;
    }

    /**
     * Worker-only transport; reconciliation remains available with writing disabled.
     * @return array<mixed>
     */
    public static function processOne(string $approvalId, ?Closure $editConnector = null, ?Closure $statusConnector = null): array
    {
        $row = self::byApproval($approvalId);
        if (!is_array($row)) {
            throw new DomainException('Edição de rotas não encontrada.');
        }
        $context = new McpTokenContext(
            (int) $row['user_id'],
            (int) $row['authorization_id'],
            new McpAuthorizationRepository(LegacyDb::connection()),
            [McpScopes::EDIT_SCHEDULE_ROUTES]
        );
        return (new self($context, $editConnector, $statusConnector))->advance($approvalId, true);
    }

    /**
     * Reads connector status only; never repeats the PATCH.
     * @return array<mixed>
     */
    public static function reconcile(string $approvalId, Closure $statusConnector): array
    {
        $row = self::byApproval($approvalId);
        if (!is_array($row)) {
            throw new DomainException('Edição de rotas não encontrada.');
        }
        if ($row['status'] === 'completed') {
            return self::result($row, 'edited');
        }
        if ($row['status'] === 'rejected') {
            return self::result($row, 'not_edited');
        }
        if ($row['status'] === 'pending') {
            return self::result($row, 'pending_confirmation');
        }
        try {
            $remote = $statusConnector((string) $row['connection_id'], (string) $row['connector_job_id']);
        } catch (Throwable $error) {
            $remote = null;
            Log::warning('MCP schedule route status unavailable: ' . $error::class);
        }
        $new = self::decodeTargets((string) $row['new_targets_json']);
        $content = empty($row['expected_content_json']) ? null : json_decode($row['expected_content_json'], true, 32, JSON_THROW_ON_ERROR);
        if (!is_array($remote) || (string) ($remote['lastEditOperationId'] ?? '') !== (string) $row['operation_id']
            || (string) ($remote['status'] ?? '') !== 'scheduled'
            || (int) ($remote['revision'] ?? -1) !== (int) $row['expected_revision'] + 1
            || strtotime((string) ($remote['scheduledAt'] ?? '')) !== strtotime(self::utc((string) $row['expected_scheduled_for']))
            || !self::remoteMatchesDestinations($remote, $new)
            || ($content !== null && !hash_equals(McpScheduleEditTools::descriptorHash($content), (string) ($remote['contentRevision'] ?? '')))) {
            return self::result($row, 'pending_confirmation');
        }
        return self::finalize($row, $new);
    }

    /**
     * @param list<array<string,mixed>> $new
     * @return array<mixed>
     * @param array<mixed> $row
     */
    private static function finalize(array $row, array $new): array
    {
        $pdo = LegacyDb::connection();
        LegacyDb::begin();
        try {
            $lock = $pdo->prepare('SELECT status FROM mcp_schedule_route_edits WHERE approval_id = :id'
                . (LegacyDb::supportsForUpdate() ? ' FOR UPDATE' : ''));
            $lock->execute(['id' => $row['approval_id']]);
            if ($lock->fetchColumn() === 'completed') {
                LegacyDb::commit();
                return self::result($row, 'edited');
            }
            $schedule = $pdo->prepare('SELECT status,connector_job_id,scheduled_for,message_text,disable_replies,image_path,audio_path,poll_options_json,poll_selectable_count '
                . 'FROM campaign_broadcasts WHERE id = :id AND campaign_id = :campaign_id'
                . (LegacyDb::supportsForUpdate() ? ' FOR UPDATE' : ''));
            $schedule->execute(['id' => $row['schedule_id'], 'campaign_id' => $row['campaign_id']]);
            $current = $schedule->fetch();
            if (is_array($current)) {
                $content = empty($row['expected_content_json']) ? null : json_decode($row['expected_content_json'], true, 32, JSON_THROW_ON_ERROR);
                self::approvedContent($current, $content === null ? null : McpScheduleEditTools::descriptorHash($content));
            }
            if (!is_array($current) || $current['status'] !== 'scheduled'
                || (string) $current['connector_job_id'] !== (string) $row['connector_job_id']
                || (string) $current['scheduled_for'] !== (string) $row['expected_scheduled_for']
                || !hash_equals(hash('sha256', (string) $current['message_text']), (string) $row['expected_message_sha256'])
                || (bool) $current['disable_replies'] !== (bool) $row['expected_disable_replies']
                || !hash_equals(self::hashTargets(self::targets((int) $row['schedule_id'])), (string) $row['expected_targets_sha256'])) {
                throw new RuntimeException('Conector editado, mas os destinos locais divergiram; reconciliação manual necessária.');
            }
            $pdo->prepare('DELETE FROM campaign_broadcast_targets WHERE broadcast_id = :id')->execute(['id' => $row['schedule_id']]);
            $insert = $pdo->prepare('INSERT INTO campaign_broadcast_targets '
                . '(broadcast_id,whatsapp_account_id,community_instance_id,community_jid,status) '
                . "VALUES (:broadcast_id,:account_id,:instance_id,:community_jid,'scheduled')");
            foreach ($new as $target) {
                $insert->execute(['broadcast_id' => $row['schedule_id'], 'account_id' => $target['whatsapp_account_id'],
                    'instance_id' => $target['community_instance_id'], 'community_jid' => $target['community_jid']]);
            }
            $pdo->prepare('UPDATE campaign_broadcasts SET target_count = :count, updated_at = CURRENT_TIMESTAMP WHERE id = :id')
                ->execute(['count' => count($new), 'id' => $row['schedule_id']]);
            app(AuditLogger::class)->recordStrict('mcp_campaign_schedule_routes_edited', (int) $row['user_id'], [
                'client_id' => (int) $row['client_id'], 'resource_type' => 'schedule', 'resource_id' => (int) $row['schedule_id'],
                'mcp_tool' => 'grupizo_campaign_schedule_routes_edit', 'mcp_grant_id' => (int) $row['authorization_id'],
                'mcp_approval_hash' => hash('sha256', (string) $row['approval_id']), 'target_count' => count($new)]);
            $pdo->prepare("UPDATE mcp_schedule_route_edits SET status = 'completed', updated_at = CURRENT_TIMESTAMP WHERE approval_id = :id")
                ->execute(['id' => $row['approval_id']]);
            LegacyDb::commit();
        } catch (Throwable $error) {
            if ($pdo->inTransaction()) {
                LegacyDb::rollBack();
            }
            throw $error;
        }
        return self::result($row, 'edited');
    }

    /** @return array<string,mixed> */
    private function owned(int $clientId, int $campaignId, int $scheduleId): array
    {
        $campaign = app(CampaignRepository::class)->forUser($campaignId, $this->context->userId());
        if (!is_array($campaign) || (int) $campaign['client_id'] !== $clientId) {
            throw new DomainException('Campanha não autorizada.');
        }
        $schedule = app(CampaignRepository::class)->scheduledBroadcastForUser($scheduleId, $campaignId, $this->context->userId());
        if (!is_array($schedule) || !in_array((string) $schedule['schedule_type'], ['broadcast', 'poll'], true)
            || preg_match('/^[0-9a-f-]{36}$/iD', (string) ($schedule['connector_job_id'] ?? '')) !== 1
            || (string) ($schedule['connection_id'] ?? '') === '') {
            throw new DomainException('Somente mensagens ou enquetes pendentes podem trocar emissor e destinos.');
        }
        return $schedule;
    }

    /** @return list<array{community_instance_id:int,community_jid:string,whatsapp_account_id:int,connection_id:string}> */
    private static function targets(int $scheduleId): array
    {
        $query = LegacyDb::connection()->prepare('SELECT t.community_instance_id,t.community_jid,t.whatsapp_account_id,a.connection_id '
            . 'FROM campaign_broadcast_targets AS t LEFT JOIN whatsapp_accounts AS a ON a.id = t.whatsapp_account_id '
            . 'WHERE t.broadcast_id = :id ORDER BY t.community_instance_id ASC');
        $query->execute(['id' => $scheduleId]);
        $targets = [];
        foreach ($query->fetchAll() as $target) {
            if ((int) ($target['whatsapp_account_id'] ?? 0) < 1 || (string) ($target['connection_id'] ?? '') === '') {
                throw new DomainException('Destinos existentes sem emissor persistido não podem ser trocados.');
            }
            $targets[] = ['community_instance_id' => (int) $target['community_instance_id'],
                'community_jid' => (string) $target['community_jid'],
                'whatsapp_account_id' => (int) $target['whatsapp_account_id'],
                'connection_id' => rtrim((string) $target['connection_id'])];
        }
        return $targets;
    }

    /**
     * @param array<mixed> $destinations untrusted MCP input
     * @return array<mixed>
     */
    private function resolveDestinations(int $campaignId, array $destinations): array
    {
        if (count($destinations) < 1 || count($destinations) > 100 || !array_is_list($destinations)) {
            throw new InvalidArgumentException('Selecione de 1 a 100 destinos.');
        }
        $accounts = [];
        foreach (app(CampaignWhatsAppAccountRepository::class)->allForCampaign($campaignId, $this->context->userId()) as $account) {
            if (($account['provisioning_status'] ?? null) === 'active'
                && ($account['connection_status'] ?? null) === 'connected'
                && (int) ($account['execution_weight'] ?? 0) > 0) {
                $accounts[(int) $account['whatsapp_account_id']] = rtrim((string) $account['connection_id']);
            }
        }
        $ids = [];
        foreach ($destinations as $destination) {
            if (!is_array($destination) || !is_int($destination['communityInstanceId'] ?? null)
                || !is_int($destination['whatsappAccountId'] ?? null)
                || $destination['communityInstanceId'] < 1 || !isset($accounts[$destination['whatsappAccountId']])) {
                throw new DomainException('Destino ou número emissor não autorizado ou indisponível.');
            }
            $id = $destination['communityInstanceId'];
            if (isset($ids[$id])) {
                throw new InvalidArgumentException('Destino repetido.');
            }
            $ids[$id] = $destination['whatsappAccountId'];
        }
        $instances = app(CampaignRepository::class)->activeCommunityInstancesForBroadcast($campaignId, $this->context->userId(), array_keys($ids));
        if (count($instances) !== count($ids)) {
            throw new DomainException('Uma ou mais comunidades não estão ativas nesta campanha.');
        }
        $new = [];
        foreach ($instances as $instance) {
            $id = (int) $instance['id'];
            $new[] = ['community_instance_id' => $id, 'community_jid' => (string) $instance['community_jid'],
                'whatsapp_account_id' => $ids[$id], 'connection_id' => $accounts[$ids[$id]]];
        }
        usort($new, static fn (array $a, array $b): int => $a['community_instance_id'] <=> $b['community_instance_id']);
        return $new;
    }

    /**
     * @param list<array<string,mixed>> $targets
     * @return array<mixed>
     */
    private static function publicDestinations(array $targets): array
    {
        return array_map(static fn (array $target): array => ['communityInstanceId' => $target['community_instance_id'],
            'whatsappAccountId' => $target['whatsapp_account_id']], $targets);
    }

    /**
     * @param list<array<string,mixed>> $targets
     * @return array<mixed>
     */
    private static function routes(array $targets): array
    {
        return array_map(static fn (array $target): array => ['communityId' => $target['community_jid'],
            'connectionId' => $target['connection_id'], 'strictSender' => true], $targets);
    }

    /** @param list<array<string,mixed>> $targets */
    private static function hashTargets(array $targets): string
    {
        return hash('sha256', json_encode($targets, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
    }

    /**
     * @param array<string,mixed> $schedule
     * @param array<mixed> $targets
     */
    private static function remoteMatchesCurrent(array $schedule, array $targets, mixed $remote): bool
    {
        return is_array($remote) && ($remote['dispatchGuardEnabled'] ?? false) === true
            && ($remote['status'] ?? null) === 'scheduled' && is_int($remote['revision'] ?? null)
            && $remote['revision'] >= 0
            && hash_equals(hash('sha256', (string) $schedule['message_text']), (string) ($remote['messageSha256'] ?? ''))
            && strtotime((string) ($remote['scheduledAt'] ?? '')) === strtotime(self::utc((string) $schedule['scheduled_for']))
            && self::remoteMatchesDestinations($remote, $targets);
    }

    /**
     * @param list<array<string,mixed>> $targets
     * @param array<mixed> $remote
     */
    private static function remoteMatchesDestinations(array $remote, array $targets): bool
    {
        $remoteIds = $remote['communityIds'] ?? null;
        $remoteRoutes = $remote['routes'] ?? null;
        if (!is_array($remoteIds) || !is_array($remoteRoutes) || count($remoteIds) !== count($targets)
            || count($remoteRoutes) !== count($targets)) {
            return false;
        }
        $byJid = [];
        foreach ($remoteRoutes as $route) {
            if (!is_array($route) || !is_string($route['communityId'] ?? null)
                || !is_string($route['connectionId'] ?? null) || isset($byJid[$route['communityId']])) {
                return false;
            }
            $byJid[$route['communityId']] = $route['connectionId'];
        }
        foreach ($targets as $target) {
            if (($byJid[$target['community_jid']] ?? null) !== $target['connection_id']) {
                return false;
            }
        }
        sort($remoteIds);
        $expectedIds = array_column($targets, 'community_jid');
        sort($expectedIds);
        return $remoteIds === $expectedIds;
    }

    /** @return list<array<string,mixed>> */
    private static function decodeTargets(string $json): array
    {
        $targets = json_decode($json, true, 32, JSON_THROW_ON_ERROR);
        if (!is_array($targets) || $targets === []) {
            throw new RuntimeException('Destinos persistidos inválidos.');
        }
        return $targets;
    }

    /**
     * @param array<string,mixed> $value
     * @return array<mixed>
     */
    private static function expected(array $value): array
    {
        if (!is_int($value['revision'] ?? null) || $value['revision'] < 0
            || !is_string($value['targets_sha256'] ?? null) || preg_match('/^[a-f0-9]{64}$/D', $value['targets_sha256']) !== 1
            || !is_string($value['message_sha256'] ?? null) || preg_match('/^[a-f0-9]{64}$/D', $value['message_sha256']) !== 1
            || !is_string($value['scheduled_for'] ?? null)
            || !is_bool($value['disable_replies'] ?? null)
            || !is_string($value['connector_job_id'] ?? null)
            || preg_match('/^[0-9a-f-]{36}$/iD', $value['connector_job_id']) !== 1) {
            throw new InvalidArgumentException('Estado esperado das rotas inválido.');
        }
        $content = [];
        if (array_key_exists('content_revision', $value)) {
            if (!is_string($value['content_revision']) || preg_match('/^[a-f0-9]{64}$/D', $value['content_revision']) !== 1) {
                throw new InvalidArgumentException('Revisão do conteúdo inválida.');
            }
            $content['content_revision'] = $value['content_revision'];
        }
        return ['revision' => $value['revision'], 'targets_sha256' => $value['targets_sha256'],
            'scheduled_for' => $value['scheduled_for'], 'message_sha256' => $value['message_sha256'],
            'disable_replies' => $value['disable_replies'],
            'connector_job_id' => $value['connector_job_id'], ...$content];
    }

    /** @param array<mixed> $schedule */
    private static function hasRichContent(array $schedule): bool
    {
        return !empty($schedule['image_path']) || !empty($schedule['audio_path']) || ($schedule['poll_options_json'] ?? null) !== null;
    }

    /**
     * Reuses the content-edit fingerprint; paths come only from the owned schedule.
     * @param array<mixed> $schedule
     * @return array<mixed>
     */
    private static function storedContent(array $schedule): array
    {
        $hash = null;
        foreach (['image_path' => 'campaign-message-uploads', 'audio_path' => 'campaign-voice-note-uploads'] as $field => $directory) {
            if (empty($schedule[$field])) {
                continue;
            }
            $path = app(ManagedMedia::class)->resolveStoredPath($schedule[$field], $directory);
            if ($path === null || !is_file($path) || ($hash = hash_file('sha256', $path)) === false) {
                throw new DomainException('Mídia do agendamento indisponível.');
            }
        }
        return McpScheduleEditTools::descriptor($schedule, $hash);
    }

    /**
     * @param array<mixed> $schedule
     * @return null|array<mixed>
     */
    private static function approvedContent(array $schedule, ?string $revision): ?array
    {
        if (!self::hasRichContent($schedule) && $revision === null) {
            return null;
        }
        $content = self::storedContent($schedule);
        if ($revision === null || !hash_equals(McpScheduleEditTools::descriptorHash($content), $revision)) {
            throw new DomainException('Conteúdo alterado após aprovação; prepare novamente.');
        }
        return $content;
    }

    /**
     * @param array<string,mixed> $expected
     * @param array<mixed> $new
     * @return array<mixed>
     */
    private static function parameters(int $campaignId, int $scheduleId, array $expected, array $new): array
    {
        return compact('campaignId', 'scheduleId', 'expected', 'new');
    }

    private static function utc(string $stored): string
    {
        return (new DateTimeImmutable($stored, new DateTimeZone('America/Sao_Paulo')))
            ->setTimezone(new DateTimeZone('UTC'))->format(DATE_ATOM);
    }

    /** @return array<string,mixed>|false */
    private static function byApproval(string $approvalId): array|false
    {
        if (preg_match('/^[a-f0-9]{48}$/D', $approvalId) !== 1) {
            throw new InvalidArgumentException('Aprovação inválida.');
        }
        $query = LegacyDb::connection()->prepare('SELECT * FROM mcp_schedule_route_edits WHERE approval_id = :id');
        $query->execute(['id' => $approvalId]);
        return $query->fetch();
    }

    /** @param array<mixed> $row */
    private function assertExisting(array $row, int $clientId, int $campaignId, int $scheduleId, string $hash): void
    {
        if ((int) $row['authorization_id'] !== $this->context->authorizationId()
            || (int) $row['user_id'] !== $this->context->userId() || (int) $row['client_id'] !== $clientId
            || (int) $row['campaign_id'] !== $campaignId || (int) $row['schedule_id'] !== $scheduleId
            || !hash_equals((string) $row['params_sha256'], $hash)) {
            throw new DomainException('Operação de rotas divergente.');
        }
    }

    /**
     * @param array<mixed> $row
     * @return array<mixed>
     */
    private static function result(array $row, string $status): array
    {
        return ['client_id' => (int) $row['client_id'], 'campaign_id' => (int) $row['campaign_id'],
            'schedule_id' => (int) $row['schedule_id'], 'connector_job_id' => (string) $row['connector_job_id'],
            'status' => $status];
    }
}
