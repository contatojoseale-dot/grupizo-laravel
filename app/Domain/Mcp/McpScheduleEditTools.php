<?php

declare(strict_types=1);

namespace App\Domain\Mcp;

use App\Domain\Campaigns\CampaignRepository;
use App\Domain\Campaigns\CampaignScheduleDate;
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

/** Edição do mesmo job; intenção durável impede disparo durante a reconciliação. */
final class McpScheduleEditTools
{
    private Closure $editConnector;
    private Closure $statusConnector;

    /** @param null|Closure $editConnector
     *  @param null|Closure $statusConnector */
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
            ?array $content = null,
            ?string $expectedContentRevision = null
        ): ?array =>
            app(WhatsAppConnector::class)->editScheduledCommunityBroadcast(
                $connectionId,
                $jobId,
                $operationId,
                $revision,
                $scheduledAt,
                $message,
                $disableReplies,
                null,
                null,
                $content,
                $expectedContentRevision
            );
        $this->statusConnector = $statusConnector ?? static fn (string $connectionId, string $jobId): ?array =>
            app(WhatsAppConnector::class)->broadcastStatus($connectionId, $jobId);
    }

    /**
     * @param ?array<string,mixed> $content
     * @return array<mixed>
     */
    public function prepare(
        int $clientId,
        int $campaignId,
        int $scheduleId,
        string $message,
        string $scheduledAtLocal,
        string $timezone,
        bool $disableReplies,
        string $idempotencyKey,
        ?array $content = null
    ): array {
        $this->context->requireClient($clientId, McpScopes::EDIT_SCHEDULES);
        $canonical = $content === null ? null : $this->content($clientId, $content, $message, $disableReplies);
        $message = $canonical === null ? self::message($message) : $message;
        $date = self::date($scheduledAtLocal, $timezone);
        $schedule = $this->owned($clientId, $campaignId, $scheduleId, $canonical !== null);
        $remote = ($this->statusConnector)((string) $schedule['connection_id'], (string) $schedule['connector_job_id']);
        $expectedHash = hash('sha256', (string) $schedule['message_text']);
        if (!is_array($remote) || ($remote['dispatchGuardEnabled'] ?? false) !== true
            || (string) ($remote['status'] ?? '') !== 'scheduled'
            || !is_int($remote['revision'] ?? null) || $remote['revision'] < 0
            || !hash_equals($expectedHash, (string) ($remote['messageSha256'] ?? ''))
            || strtotime((string) ($remote['scheduledAt'] ?? '')) !== strtotime(self::utc((string) $schedule['scheduled_for']))) {
            throw new DomainException('O agendamento divergiu do conector. Consulte o estado antes de editar.');
        }
        $expected = self::expected($schedule, $remote['revision']);
        if ($canonical !== null) {
            $descriptor = self::descriptor($schedule, $remote['mediaSha256'] ?? null);
            if (!hash_equals(self::descriptorHash($descriptor), (string) ($remote['contentRevision'] ?? ''))) {
                throw new DomainException('Conteúdo local divergiu do conector. Reconcilie antes de editar.');
            }
            $expected['content_revision'] = self::descriptorHash($descriptor);
            $expected['media_sha256'] = $descriptor['mediaSha256'];
        }
        $params = self::parameters($campaignId, $scheduleId, $expected, $message, $scheduledAtLocal, $timezone, $disableReplies);
        if ($canonical !== null) {
            $params['content'] = $canonical;
        }
        $prepared = app(McpApprovals::class)->prepare(
            $this->context,
            $clientId,
            McpScopes::EDIT_SCHEDULES,
            'grupizo_campaign_schedule_edit',
            $params,
            ['action_key' => 'schedule_edit', 'resource' => '#' . $scheduleId . ' · '
                . app(CampaignScheduleDate::class)->campaignScheduleDate((string) $schedule['scheduled_for'], 'd/m/Y H:i')
                . ' → ' . $date->format('d/m/Y H:i') . ' (' . $timezone . ')',
                'message' => $message . ($canonical === null ? '' : ' · ' . $canonical['type']
                    . ($canonical['type'] === 'poll' ? ' · Alternativas: ' . implode(' / ', $canonical['options'])
                        . ' · Respostas selecionáveis: ' . $canonical['selectable_count'] : '')
                    . ' · SHA-256 ' . app(McpContentSnapshot::class)->hash($canonical))],
            $idempotencyKey
        );
        return [...$prepared, 'expected_state' => $expected];
    }

    /**
     * @param array<string,mixed> $expectedState
     * @param null|array<mixed> $content
     * @return array<mixed>
     */
    public function edit(
        int $clientId,
        int $campaignId,
        int $scheduleId,
        array $expectedState,
        string $message,
        string $scheduledAtLocal,
        string $timezone,
        bool $disableReplies,
        string $approvalId,
        ?array $content = null
    ): array {
        $this->context->requireClient($clientId, McpScopes::EDIT_SCHEDULES);
        $expected = self::validateExpected($expectedState);
        $canonical = $content === null ? null : $this->content($clientId, $content, $message, $disableReplies);
        if (($canonical !== null) !== isset($expected['content_revision'])) {
            throw new InvalidArgumentException('Snapshot de conteúdo incompatível.');
        }
        $message = $canonical === null ? self::message($message) : $message;
        $date = self::date($scheduledAtLocal, $timezone);
        $params = self::parameters($campaignId, $scheduleId, $expected, $message, $scheduledAtLocal, $timezone, $disableReplies);
        if ($canonical !== null) {
            $params['content'] = $canonical;
        }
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
                    McpScopes::EDIT_SCHEDULES,
                    'grupizo_campaign_schedule_edit',
                    $params
                );
                $lock = $pdo->prepare('SELECT id FROM campaign_broadcasts WHERE id = :id AND campaign_id = :campaign_id'
                    . (LegacyDb::supportsForUpdate() ? ' FOR UPDATE' : ''));
                $lock->execute(['id' => $scheduleId, 'campaign_id' => $campaignId]);
                if ($lock->fetchColumn() === false) {
                    throw new DomainException('Agendamento não encontrado.');
                }
                $schedule = $this->owned($clientId, $campaignId, $scheduleId, $canonical !== null);
                $currentExpected = self::expected($schedule, $expected['revision']);
                if ($canonical !== null) {
                    $currentExpected['content_revision'] = self::descriptorHash(self::descriptor($schedule, $expected['media_sha256']));
                    $currentExpected['media_sha256'] = $expected['media_sha256'];
                }
                if ($currentExpected !== $expected) {
                    throw new DomainException('Agendamento alterado. Prepare a edição novamente.');
                }
                $connectionId = (string) $schedule['connection_id'];
                $jobId = (string) $schedule['connector_job_id'];
                if (app(McpScheduleCancellation::class)->hasBlockingIntent($connectionId, $jobId)
                    || self::hasBlockingIntent($connectionId, $jobId)) {
                    throw new DomainException('Outra operação neste agendamento está pendente.');
                }
                $insert = $pdo->prepare('INSERT INTO mcp_schedule_edits '
                    . '(approval_id,authorization_id,user_id,client_id,campaign_id,schedule_id,connection_id,connector_job_id,'
                    . 'operation_id,params_sha256,expected_scheduled_for,expected_message_sha256,expected_disable_replies,'
                    . 'expected_revision,new_scheduled_for,new_message,disable_replies) VALUES '
                    . '(:approval_id,:authorization_id,:user_id,:client_id,:campaign_id,:schedule_id,:connection_id,:connector_job_id,'
                    . ':operation_id,:params_sha256,:expected_scheduled_for,:expected_message_sha256,:expected_disable_replies,'
                    . ':expected_revision,:new_scheduled_for,:new_message,:disable_replies)');
                $insert->execute(['approval_id' => $approvalId, 'authorization_id' => $this->context->authorizationId(),
                    'user_id' => $this->context->userId(), 'client_id' => $clientId, 'campaign_id' => $campaignId,
                    'schedule_id' => $scheduleId, 'connection_id' => $connectionId, 'connector_job_id' => $jobId,
                    'operation_id' => 'mcp-schedule-edit-' . $approvalId, 'params_sha256' => $hash,
                    'expected_scheduled_for' => $expected['scheduled_for'], 'expected_message_sha256' => $expected['message_sha256'],
                    'expected_disable_replies' => $expected['disable_replies'] ? 1 : 0, 'expected_revision' => $expected['revision'],
                    'new_scheduled_for' => app(CampaignScheduleDate::class)->campaignScheduleStorageDate($date),
                    'new_message' => $message, 'disable_replies' => $disableReplies ? 1 : 0]);
                if ($canonical !== null) {
                    $pdo->prepare('UPDATE mcp_schedule_edits SET expected_content_json=?,new_content_json=? WHERE approval_id=?')
                        ->execute([json_encode(self::descriptor($schedule, $expected['media_sha256']), JSON_THROW_ON_ERROR),
                            json_encode(['canonical' => $canonical, 'descriptor' => $this->contentDescriptor($clientId, $canonical)], JSON_THROW_ON_ERROR), $approvalId]);
                }
                app(AuditLogger::class)->recordStrict('mcp_campaign_schedule_edit_requested', $this->context->userId(), [
                    'client_id' => $clientId, 'resource_type' => 'schedule', 'resource_id' => $scheduleId,
                    'mcp_tool' => 'grupizo_campaign_schedule_edit', 'mcp_grant_id' => $this->context->authorizationId(),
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
        return $this->advance($approvalId, false);
    }

    /** @return array<string,mixed> */
    public function editStatus(int $clientId, string $approvalId): array
    {
        $this->context->requireClient($clientId, McpScopes::EDIT_SCHEDULES);
        $row = self::byApproval($approvalId);
        if (!is_array($row) || (int) $row['client_id'] !== $clientId
            || (int) $row['authorization_id'] !== $this->context->authorizationId()
            || (int) $row['user_id'] !== $this->context->userId()) {
            throw new DomainException('Edição de agendamento não encontrada.');
        }
        return $this->advance($approvalId, false);
    }

    /** @return list<array<string,mixed>> */
    public static function pending(int $limit = 50): array
    {
        $query = LegacyDb::connection()->prepare("SELECT * FROM mcp_schedule_edits WHERE status IN ('pending','dispatching','uncertain') ORDER BY created_at ASC LIMIT :limit");
        $query->bindValue(':limit', max(1, min(200, $limit)), PDO::PARAM_INT);
        $query->execute();
        return $query->fetchAll();
    }

    /**
     * Internal worker entry; already-started intents recover by GET after revocation.
     * @return array<mixed>
     */
    public static function processOne(string $approvalId, ?Closure $editConnector = null, ?Closure $statusConnector = null): array
    {
        $row = self::byApproval($approvalId);
        if (!is_array($row)) {
            throw new DomainException('Edição de agendamento não encontrada.');
        }
        $context = new McpTokenContext(
            (int) $row['user_id'],
            (int) $row['authorization_id'],
            new McpAuthorizationRepository(LegacyDb::connection()),
            [McpScopes::EDIT_SCHEDULES]
        );
        return (new self($context, $editConnector, $statusConnector))->advance($approvalId, true);
    }

    public static function hasBlockingIntent(string $connectionId, string $jobId): bool
    {
        $query = LegacyDb::connection()->prepare("SELECT 1 FROM mcp_schedule_edits WHERE connection_id = :connection_id "
            . "AND connector_job_id = :job_id AND status IN ('pending','dispatching','uncertain') LIMIT 1");
        $query->execute(['connection_id' => $connectionId, 'job_id' => $jobId]);
        return $query->fetchColumn() !== false;
    }

    /** Nenhuma chamada externa ocorre antes de sair de pending; uma intenção abandonada pode ser descartada. */
    public static function expireUnclaimed(string $approvalId): bool
    {
        $update = LegacyDb::connection()->prepare("UPDATE mcp_schedule_edits SET status = 'rejected', updated_at = CURRENT_TIMESTAMP "
            . "WHERE approval_id = :id AND status = 'pending' AND created_at < :stale");
        $update->execute(['id' => $approvalId, 'stale' => gmdate('Y-m-d H:i:s', time() - 120)]);
        return $update->rowCount() === 1;
    }

    /**
     * GET-only reconciliation; never repeats an uncertain PATCH.
     * @return array<mixed>
     */
    public static function reconcile(string $approvalId, Closure $statusConnector): array
    {
        $row = self::byApproval($approvalId);
        if (!is_array($row)) {
            throw new DomainException('Edição de agendamento não encontrada.');
        }
        if ((string) $row['status'] === 'completed') {
            return self::result($row, 'edited');
        }
        if ((string) $row['status'] === 'rejected') {
            return self::result($row, 'not_edited');
        }
        if ((string) $row['status'] === 'pending') {
            return self::result($row, 'pending_confirmation');
        }
        $remote = null;
        try {
            $remote = $statusConnector((string) $row['connection_id'], (string) $row['connector_job_id']);
        } catch (Throwable $error) {
            Log::warning('MCP schedule edit status pending: ' . $error::class);
        }
        if (!is_array($remote) || (string) ($remote['lastEditOperationId'] ?? '') !== (string) $row['operation_id']) {
            return self::result($row, 'pending_confirmation');
        }
        if ((string) ($remote['status'] ?? '') !== 'scheduled'
            || (int) ($remote['revision'] ?? -1) !== (int) $row['expected_revision'] + 1
            || !hash_equals(hash('sha256', (string) $row['new_message']), (string) ($remote['messageSha256'] ?? ''))
            || strtotime((string) ($remote['scheduledAt'] ?? '')) !== strtotime(self::utc((string) $row['new_scheduled_for']))) {
            return self::result($row, 'pending_confirmation');
        }
        if (!empty($row['new_content_json'])) {
            $new = json_decode($row['new_content_json'], true, 32, JSON_THROW_ON_ERROR);
            if (!hash_equals(self::descriptorHash($new['descriptor']), (string) ($remote['contentRevision'] ?? ''))) {
                return self::result($row, 'pending_confirmation');
            }
        }
        return self::finalize($row);
    }

    /** @return array<string,mixed> */
    private function advance(string $approvalId, bool $mayPatch): array
    {
        $row = self::byApproval($approvalId);
        if (!is_array($row)) {
            throw new DomainException('Edição de agendamento não encontrada.');
        }
        if ((string) $row['status'] === 'pending' && $mayPatch) {
            $claim = LegacyDb::connection()->prepare("UPDATE mcp_schedule_edits SET status = 'dispatching', updated_at = CURRENT_TIMESTAMP "
                . "WHERE approval_id = :id AND status = 'pending'");
            $claim->execute(['id' => $approvalId]);
            if ($claim->rowCount() === 1) {
                $submitted = false;
                try {
                    $this->context->requireClient((int) $row['client_id'], McpScopes::EDIT_SCHEDULES);
                    if (!LegacyConfig::bool('MCP_WRITE_APPROVALS_ENABLED', false)) {
                        throw new DomainException('Operações desativadas.');
                    }
                    $rich = !empty($row['new_content_json']);
                    $schedule = $this->owned((int) $row['client_id'], (int) $row['campaign_id'], (int) $row['schedule_id'], $rich);
                    if ($schedule['scheduled_for'] !== $row['expected_scheduled_for']
                        || !hash_equals(hash('sha256', (string) $schedule['message_text']), $row['expected_message_sha256'])
                        || (bool) $schedule['disable_replies'] !== (bool) $row['expected_disable_replies']
                        || $schedule['connection_id'] !== $row['connection_id']
                        || $schedule['connector_job_id'] !== $row['connector_job_id']
                        || strtotime(self::utc($row['new_scheduled_for'])) <= time() + 60) {
                        throw new DomainException('Estado aprovado alterado ou horário expirado.');
                    }
                    $payload = null;
                    $contentRevision = null;
                    if ($rich) {
                        $expectedContent = json_decode($row['expected_content_json'], true, 32, JSON_THROW_ON_ERROR);
                        $new = json_decode($row['new_content_json'], true, 32, JSON_THROW_ON_ERROR);
                        if (self::descriptor($schedule, $expectedContent['mediaSha256']) !== $expectedContent
                            || $this->contentDescriptor((int) $row['client_id'], $new['canonical']) !== $new['descriptor']) {
                            throw new DomainException('Conteúdo ou mídia mudou após aprovação.');
                        }
                        $contentRevision = self::descriptorHash($expectedContent);
                        $payload = array_intersect_key($new['descriptor'], array_flip(['imagePath','audioPath','poll','mediaSha256']));
                    }
                    $submitted = true;
                    ($this->editConnector)(
                        (string) $row['connection_id'],
                        (string) $row['connector_job_id'],
                        (string) $row['operation_id'],
                        (int) $row['expected_revision'],
                        self::utc((string) $row['new_scheduled_for']),
                        (string) $row['new_message'],
                        (bool) $row['disable_replies'],
                        $payload,
                        $contentRevision
                    );
                } catch (Throwable $error) {
                    if (!$submitted) {
                        LegacyDb::connection()->prepare("UPDATE mcp_schedule_edits SET status='rejected',updated_at=CURRENT_TIMESTAMP WHERE approval_id=? AND status='dispatching'")->execute([$approvalId]);
                    }
                    Log::warning('MCP schedule edit submission uncertain: ' . $error::class);
                }
            }
        }
        $result = self::reconcile($approvalId, $this->statusConnector);
        if ($result['status'] === 'pending_confirmation') {
            LegacyDb::connection()->prepare("UPDATE mcp_schedule_edits SET status = 'uncertain', updated_at = CURRENT_TIMESTAMP "
                . "WHERE approval_id = :id AND status = 'dispatching'")->execute(['id' => $approvalId]);
        }
        return $result;
    }

    /**
     * @param array<string,mixed> $row
     * @return array<mixed>
     */
    private static function finalize(array $row): array
    {
        $pdo = LegacyDb::connection();
        LegacyDb::begin();
        try {
            $lock = $pdo->prepare('SELECT status FROM mcp_schedule_edits WHERE approval_id = :id'
                . (LegacyDb::supportsForUpdate() ? ' FOR UPDATE' : ''));
            $lock->execute(['id' => $row['approval_id']]);
            if ($lock->fetchColumn() === 'completed') {
                LegacyDb::commit();
                return self::result($row, 'edited');
            }
            $schedule = $pdo->prepare('SELECT * FROM campaign_broadcasts '
                . 'WHERE id = :id AND campaign_id = :campaign_id' . (LegacyDb::supportsForUpdate() ? ' FOR UPDATE' : ''));
            $schedule->execute(['id' => $row['schedule_id'], 'campaign_id' => $row['campaign_id']]);
            $current = $schedule->fetch();
            if (!is_array($current) || (string) $current['status'] !== 'scheduled'
                || (string) $current['scheduled_for'] !== (string) $row['expected_scheduled_for']
                || !hash_equals(hash('sha256', (string) $current['message_text']), (string) $row['expected_message_sha256'])
                || (bool) $current['disable_replies'] !== (bool) $row['expected_disable_replies']
                || (string) $current['connector_job_id'] !== (string) $row['connector_job_id']) {
                throw new RuntimeException('Conector editado, mas o registro local divergiu. Reconciliação manual necessária.');
            }
            $newContent = null;
            if (!empty($row['new_content_json'])) {
                $expectedContent = json_decode($row['expected_content_json'], true, 32, JSON_THROW_ON_ERROR);
                if (self::descriptor($current, $expectedContent['mediaSha256']) !== $expectedContent) {
                    throw new RuntimeException('Conteúdo local divergiu durante reconciliação.');
                }
                $newContent = json_decode($row['new_content_json'], true, 32, JSON_THROW_ON_ERROR)['descriptor'];
            }
            $update = $pdo->prepare("UPDATE campaign_broadcasts SET message_text = :message, disable_replies = :disable_replies, "
                . "scheduled_for = :scheduled_for, updated_at = CURRENT_TIMESTAMP WHERE id = :id AND campaign_id = :campaign_id AND status = 'scheduled'");
            $update->execute(['message' => $row['new_message'], 'disable_replies' => (int) $row['disable_replies'],
                'scheduled_for' => $row['new_scheduled_for'], 'id' => $row['schedule_id'], 'campaign_id' => $row['campaign_id']]);
            if ($update->rowCount() !== 1) {
                throw new RuntimeException('Edição local não confirmada; a intenção permanece bloqueada para reconciliação.');
            }
            if ($newContent !== null) {
                $pdo->prepare('UPDATE campaign_broadcasts SET image_path=?,audio_path=?,poll_options_json=?,poll_selectable_count=? WHERE id=? AND campaign_id=?')
                    ->execute([$newContent['imagePath'], $newContent['audioPath'],
                        $newContent['poll'] === null ? null : json_encode($newContent['poll']['options'], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
                        $newContent['poll']['selectableCount'] ?? null, $row['schedule_id'], $row['campaign_id']]);
            }
            app(AuditLogger::class)->recordStrict('mcp_campaign_schedule_edited', (int) $row['user_id'], [
                'client_id' => (int) $row['client_id'], 'resource_type' => 'schedule', 'resource_id' => (int) $row['schedule_id'],
                'mcp_tool' => 'grupizo_campaign_schedule_edit', 'mcp_grant_id' => (int) $row['authorization_id'],
                'mcp_approval_hash' => hash('sha256', (string) $row['approval_id'])]);
            $pdo->prepare("UPDATE mcp_schedule_edits SET status = 'completed', updated_at = CURRENT_TIMESTAMP "
                . "WHERE approval_id = :id")->execute(['id' => $row['approval_id']]);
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
    private function owned(int $clientId, int $campaignId, int $scheduleId, bool $rich = false): array
    {
        if ($scheduleId < 1) {
            throw new InvalidArgumentException('Agendamento inválido.');
        }
        $campaign = app(CampaignRepository::class)->forUser($campaignId, $this->context->userId());
        if (!is_array($campaign) || (int) $campaign['client_id'] !== $clientId) {
            throw new DomainException('Campanha não autorizada.');
        }
        $schedule = app(CampaignRepository::class)->scheduledBroadcastForUser($scheduleId, $campaignId, $this->context->userId());
        if (!is_array($schedule) || !in_array((string) $schedule['schedule_type'], $rich ? ['broadcast','poll'] : ['broadcast'], true)
            || (!$rich && ($schedule['image_path'] !== null || $schedule['audio_path'] !== null))
            || (string) ($schedule['connection_id'] ?? '') === ''
            || preg_match('/^[0-9a-f-]{36}$/iD', (string) ($schedule['connector_job_id'] ?? '')) !== 1) {
            throw new DomainException('Somente agendamentos de texto ainda não iniciados podem ser editados.');
        }
        return $schedule;
    }

    /**
     * @param array<string,mixed> $schedule
     * @return array<mixed>
     */
    private static function expected(array $schedule, int $revision): array
    {
        return ['scheduled_for' => (string) $schedule['scheduled_for'],
            'message_sha256' => hash('sha256', (string) $schedule['message_text']),
            'disable_replies' => (bool) $schedule['disable_replies'], 'revision' => $revision,
            'connector_job_id' => (string) $schedule['connector_job_id']];
    }

    /**
     * @param array<string,mixed> $value
     * @return array<mixed>
     */
    private static function validateExpected(array $value): array
    {
        if (!is_string($value['scheduled_for'] ?? null) || !is_string($value['message_sha256'] ?? null)
            || preg_match('/^[a-f0-9]{64}$/D', $value['message_sha256']) !== 1
            || !is_bool($value['disable_replies'] ?? null) || !is_int($value['revision'] ?? null)
            || $value['revision'] < 0 || !is_string($value['connector_job_id'] ?? null)
            || preg_match('/^[0-9a-f-]{36}$/iD', $value['connector_job_id']) !== 1) {
            throw new InvalidArgumentException('Estado esperado do agendamento inválido.');
        }
        $result = ['scheduled_for' => $value['scheduled_for'], 'message_sha256' => $value['message_sha256'],
            'disable_replies' => $value['disable_replies'], 'revision' => $value['revision'],
            'connector_job_id' => $value['connector_job_id']];
        if (array_key_exists('content_revision', $value)) {
            if (!is_string($value['content_revision']) || preg_match('/^[a-f0-9]{64}$/D', $value['content_revision']) !== 1
                || !array_key_exists('media_sha256', $value)
                || ($value['media_sha256'] !== null && (!is_string($value['media_sha256'])
                    || preg_match('/^[a-f0-9]{64}$/D', $value['media_sha256']) !== 1))) {
                throw new InvalidArgumentException('Snapshot completo inválido.');
            }
            $result['content_revision'] = $value['content_revision'];
            $result['media_sha256'] = $value['media_sha256'];
        }
        return $result;
    }

    /**
     * @param array<mixed> $input
     * @return array<mixed>
     */
    private function content(int $clientId, array $input, string $message, bool $disableReplies): array
    {
        $content = app(McpContentSnapshot::class)->normalize($input);
        if (!in_array($content['type'], ['text','image','audio','poll'], true)) {
            throw new InvalidArgumentException('Formato não editável neste job.');
        }
        $expectedMessage = $content['type'] === 'poll' ? $content['question'] : $content['text'];
        if ($message !== $expectedMessage || $disableReplies !== ($content['disable_replies'] ?? false)) {
            throw new InvalidArgumentException('Texto e opções devem corresponder ao conteúdo canônico.');
        }
        $this->contentDescriptor($clientId, $content);
        return $content;
    }

    /**
     * @param array<mixed> $content
     * @return array<mixed>
     */
    private function contentDescriptor(int $clientId, array $content): array
    {
        $path = null;
        if (isset($content['asset_id'])) {
            $path = app(McpContentAssets::class)->resolve(
                $this->context,
                $clientId,
                McpScopes::EDIT_SCHEDULES,
                $content['asset_id'],
                $content['asset_sha256'],
                $content['type'] === 'audio' ? 'audio' : 'image',
                'message'
            )['path'];
        }
        return ['message' => $content['type'] === 'poll' ? $content['question'] : $content['text'],
            'imagePath' => $content['type'] === 'image' ? $path : null,
            'audioPath' => $content['type'] === 'audio' ? $path : null,
            'disableReplies' => $content['disable_replies'] ?? false,
            'poll' => $content['type'] === 'poll' ? ['question' => $content['question'],
                'options' => $content['options'], 'selectableCount' => $content['selectable_count']] : null,
            'mediaSha256' => $content['asset_sha256'] ?? null];
    }

    /**
     * @param array<mixed> $row
     * @return array<mixed>
     */
    public static function descriptor(array $row, ?string $mediaHash): array
    {
        return ['message' => (string) $row['message_text'], 'imagePath' => $row['image_path'] ?? null,
            'audioPath' => $row['audio_path'] ?? null, 'disableReplies' => (bool) $row['disable_replies'],
            'poll' => ($row['poll_options_json'] ?? null) === null ? null : [
                'question' => (string) $row['message_text'],
                'options' => json_decode($row['poll_options_json'], true, 32, JSON_THROW_ON_ERROR),
                'selectableCount' => (int) $row['poll_selectable_count']],
            'mediaSha256' => $mediaHash];
    }

    /** @param array<mixed> $descriptor */
    public static function descriptorHash(array $descriptor): string
    {
        foreach (['imagePath', 'audioPath'] as $field) {
            if ($descriptor[$field] !== null) {
                $descriptor[$field] = basename($descriptor[$field]);
            }
        }
        return hash('sha256', json_encode($descriptor, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_LINE_TERMINATORS));
    }

    /**
     * @param array<string,mixed> $expected
     * @return array<mixed>
     */
    private static function parameters(
        int $campaignId,
        int $scheduleId,
        array $expected,
        string $message,
        string $scheduledAtLocal,
        string $timezone,
        bool $disableReplies
    ): array {
        return compact('campaignId', 'scheduleId', 'expected', 'message', 'scheduledAtLocal', 'timezone', 'disableReplies');
    }

    private static function message(string $message): string
    {
        $message = trim($message);
        if ($message === '' || mb_strlen($message) > 4000
            || preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', $message) === 1) {
            throw new InvalidArgumentException('Mensagem de texto inválida ou acima de 4.000 caracteres.');
        }
        return $message;
    }

    private static function date(string $local, string $timezone): DateTimeImmutable
    {
        if ($timezone !== 'America/Sao_Paulo') {
            throw new InvalidArgumentException('Use o fuso America/Sao_Paulo do painel.');
        }
        $normalized = str_replace(' ', 'T', trim($local));
        if (preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}$/D', $normalized)) {
            $normalized .= ':00';
        }
        try {
            $date = app(CampaignScheduleDate::class)->parseBroadcastSchedule($normalized);
        } catch (LogicException $exception) {
            throw new \Mcp\Exception\ToolCallException('Data inválida. Use AAAA-MM-DD HH:mm ou AAAA-MM-DDTHH:mm:ss no fuso America/Sao_Paulo.', previous: $exception);
        }
        if ($date <= new DateTimeImmutable('+60 seconds', new DateTimeZone('America/Sao_Paulo'))) {
            throw new InvalidArgumentException('Mantenha pelo menos um minuto até o envio para confirmar a edição.');
        }
        return $date;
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
        $query = LegacyDb::connection()->prepare('SELECT * FROM mcp_schedule_edits WHERE approval_id = :id');
        $query->execute(['id' => $approvalId]);
        return $query->fetch();
    }

    /** @param array<string,mixed> $row */
    private function assertExisting(array $row, int $clientId, int $campaignId, int $scheduleId, string $hash): void
    {
        if ((int) $row['authorization_id'] !== $this->context->authorizationId()
            || (int) $row['user_id'] !== $this->context->userId() || (int) $row['client_id'] !== $clientId
            || (int) $row['campaign_id'] !== $campaignId || (int) $row['schedule_id'] !== $scheduleId
            || !hash_equals((string) $row['params_sha256'], $hash)) {
            throw new DomainException('Operação de edição divergente.');
        }
    }

    /**
     * @param array<string,mixed> $row
     * @return array<mixed>
     */
    private static function result(array $row, string $status): array
    {
        return ['client_id' => (int) $row['client_id'], 'campaign_id' => (int) $row['campaign_id'],
            'schedule_id' => (int) $row['schedule_id'], 'connector_job_id' => (string) $row['connector_job_id'],
            'status' => $status];
    }
}
