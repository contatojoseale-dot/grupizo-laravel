<?php

declare(strict_types=1);

namespace App\Domain\Mcp;

use App\Domain\Campaigns\CampaignRepository;
use App\Domain\Campaigns\CampaignScheduleDate;
use App\Domain\Security\AuditLogger;
use App\Domain\WhatsApp\WhatsAppConnector;
use App\Domain\Workers\WorkerRuntime;
use App\Support\LegacyDb;
use Closure;
use DateTimeImmutable;
use DomainException;
use InvalidArgumentException;
use Throwable;

/** Reagendamento usa o mesmo conector e repositório do painel, com aprovação vinculada ao horário anterior. */
final class McpScheduleTools
{
    /**
     * @var Closure(string,string,string):?array<mixed>
     */
    private Closure $cancelStatusConnector;

    /** Writes to the connector belong to the workers; only the status read can be replaced (tests). */
    public function __construct(private McpTokenContext $context, ?Closure $cancelStatusConnector = null)
    {
        $this->cancelStatusConnector = $cancelStatusConnector ?? static function (string $type, string $connectionId, string $jobId): ?array {
            return $type === 'model_update'
                ? app(WhatsAppConnector::class)->communityModelUpdateStatus($connectionId, $jobId)
                : app(WhatsAppConnector::class)->broadcastStatus($connectionId, $jobId);
        };
    }

    /** @return array<string,mixed> */
    public function cancelPrepare(int $clientId, int $campaignId, int $scheduleId, string $scheduleType, string $idempotencyKey): array
    {
        $this->context->requireClient($clientId, McpScopes::CANCEL_SCHEDULES);
        $schedule = $this->ownedSchedule($clientId, $campaignId, $scheduleId, $scheduleType);
        $expected = (string) $schedule['scheduled_for'];
        $params = self::cancelParameters($campaignId, $scheduleId, $scheduleType, $expected, (string) $schedule['connector_job_id']);
        $prepared = app(McpApprovals::class)->prepare(
            $this->context,
            $clientId,
            McpScopes::CANCEL_SCHEDULES,
            'grupizo_campaign_schedule_cancel',
            $params,
            ['action_key' => 'schedule_cancel', 'resource' => '#' . $scheduleId . ' · '
                . app(CampaignScheduleDate::class)->campaignScheduleDate($expected, 'd/m/Y H:i:s') . ' · ' . $scheduleType],
            $idempotencyKey
        );
        return [...$prepared, 'expected_scheduled_for' => $expected, 'connector_job_id' => (string) $schedule['connector_job_id']];
    }

    /** @return array{client_id:int,campaign_id:int,schedule_id:int,schedule_type:string,status:string} */
    public function cancel(int $clientId, int $campaignId, int $scheduleId, string $scheduleType, string $expectedScheduledFor, string $connectorJobId, string $approvalId): array
    {
        $this->context->requireClient($clientId, McpScopes::CANCEL_SCHEDULES);
        $pdo = LegacyDb::connection();
        $existing = app(McpScheduleCancellation::class)->byApproval($approvalId);
        if (is_array($existing)) {
            if ((int) $existing['authorization_id'] !== $this->context->authorizationId()
                || (int) $existing['user_id'] !== $this->context->userId()
                || (int) $existing['client_id'] !== $clientId || (int) $existing['campaign_id'] !== $campaignId
                || (int) $existing['schedule_id'] !== $scheduleId || (string) $existing['schedule_type'] !== $scheduleType
                || !hash_equals((string) $existing['connector_job_id'], $connectorJobId)
                || !hash_equals((string) $existing['expected_scheduled_for'], $expectedScheduledFor)) {
                throw new DomainException('Operação de cancelamento divergente.');
            }
        } else {
            $preflightSchedule = $this->ownedSchedule($clientId, $campaignId, $scheduleId, $scheduleType);
            $connectorState = ($this->cancelStatusConnector)(
                $scheduleType === 'model_update' ? 'model_update' : 'broadcast',
                (string) $preflightSchedule['connection_id'],
                $connectorJobId,
            );
            if (!is_array($connectorState) || ($connectorState['dispatchGuardEnabled'] ?? false) !== true
                || !in_array((string) ($connectorState['status'] ?? ''), ['scheduled', 'retrying', 'cancelled'], true)) {
                throw new DomainException('O conector ainda não confirmou a proteção contra disparo após cancelamento.');
            }
            LegacyDb::begin();
            try {
                app(McpApprovals::class)->consume(
                    $this->context,
                    $approvalId,
                    $clientId,
                    McpScopes::CANCEL_SCHEDULES,
                    'grupizo_campaign_schedule_cancel',
                    self::cancelParameters($campaignId, $scheduleId, $scheduleType, $expectedScheduledFor, $connectorJobId)
                );
                $table = $scheduleType === 'model_update' ? 'campaign_community_model_updates' : 'campaign_broadcasts';
                $lock = $pdo->prepare('SELECT id FROM ' . $table . ' WHERE id = :schedule_id AND campaign_id = :campaign_id'
                    . (LegacyDb::supportsForUpdate() ? ' FOR UPDATE' : ''));
                $lock->execute(['schedule_id' => $scheduleId, 'campaign_id' => $campaignId]);
                if ($lock->fetchColumn() === false) {
                    throw new DomainException('Agendamento não encontrado.');
                }
                $schedule = $this->ownedSchedule($clientId, $campaignId, $scheduleId, $scheduleType);
                if (!hash_equals((string) $schedule['scheduled_for'], $expectedScheduledFor)
                    || !hash_equals((string) $schedule['connector_job_id'], $connectorJobId)) {
                    throw new DomainException('Agendamento alterado. Consulte-o novamente.');
                }
                app(AuditLogger::class)->recordStrict('mcp_campaign_schedule_cancel_requested', $this->context->userId(), [
                    'client_id' => $clientId, 'resource_type' => 'schedule', 'resource_id' => $scheduleId,
                    'schedule_type' => $scheduleType, 'mcp_tool' => 'grupizo_campaign_schedule_cancel',
                    'mcp_grant_id' => $this->context->authorizationId(),
                    'mcp_app_hash' => hash('sha256', $this->context->oauthClientId()),
                    'mcp_approval_hash' => hash('sha256', $approvalId),
                ]);
                $insert = $pdo->prepare('INSERT INTO mcp_schedule_cancellations '
                    . '(approval_id,authorization_id,user_id,client_id,campaign_id,schedule_type,schedule_id,connection_id,connector_job_id,expected_scheduled_for) '
                    . 'VALUES (:approval_id,:authorization_id,:user_id,:client_id,:campaign_id,:schedule_type,:schedule_id,:connection_id,:connector_job_id,:expected_scheduled_for)');
                $insert->execute(['approval_id' => $approvalId, 'authorization_id' => $this->context->authorizationId(),
                    'user_id' => $this->context->userId(), 'client_id' => $clientId, 'campaign_id' => $campaignId,
                    'schedule_type' => $scheduleType, 'schedule_id' => $scheduleId,
                    'connection_id' => (string) $schedule['connection_id'], 'connector_job_id' => $connectorJobId,
                    'expected_scheduled_for' => $expectedScheduledFor]);
                LegacyDb::commit();
            } catch (Throwable $exception) {
                if ($pdo->inTransaction()) {
                    LegacyDb::rollBack();
                }
                throw $exception;
            }
        }
        // The request commits the barrier and signals only. External DELETE/GET recovery belongs to the worker.
        $intent = app(McpScheduleCancellation::class)->byApproval($approvalId);
        $state = match ($intent['status'] ?? '') {
            'completed' => 'cancelled', 'rejected' => 'not_cancelled', default => 'pending_confirmation',
        };
        if ($state === 'pending_confirmation') {
            app(WorkerRuntime::class)->signal('mcp-write', $approvalId);
        }
        return ['client_id' => $clientId, 'campaign_id' => $campaignId, 'schedule_id' => $scheduleId,
            'schedule_type' => $scheduleType, 'status' => $state];
    }

    /** @return array<string,mixed> */
    public function reschedulePrepare(int $clientId, int $campaignId, int $scheduleId, string $scheduleType, string $scheduledAtLocal, string $timezone, string $idempotencyKey): array
    {
        $this->context->requireClient($clientId, McpScopes::RESCHEDULE_SCHEDULES);
        $date = self::parseScheduleDate($scheduledAtLocal, $timezone);
        $schedule = $this->ownedSchedule($clientId, $campaignId, $scheduleId, $scheduleType);
        $expectedScheduledFor = (string) $schedule['scheduled_for'];
        $params = self::parameters($campaignId, $scheduleId, $scheduleType, $expectedScheduledFor, $scheduledAtLocal, $timezone);
        $prepared = app(McpApprovals::class)->prepare(
            $this->context,
            $clientId,
            McpScopes::RESCHEDULE_SCHEDULES,
            'grupizo_campaign_schedule_reschedule',
            $params,
            ['action_key' => 'schedule_reschedule', 'resource' => '#' . $scheduleId . ' · '
                . app(CampaignScheduleDate::class)->campaignScheduleDate($expectedScheduledFor, 'd/m/Y H:i:s')
                . ' → ' . $date->format('d/m/Y H:i:s') . ' (' . $timezone . ')'],
            $idempotencyKey,
        );
        return [...$prepared, 'expected_scheduled_for' => $expectedScheduledFor, 'scheduled_at_local' => $scheduledAtLocal, 'timezone' => $timezone];
    }

    /** @return array{client_id:int,campaign_id:int,schedule_id:int,schedule_type:string,scheduled_for:string,timezone:string,status:string} */
    public function reschedule(int $clientId, int $campaignId, int $scheduleId, string $scheduleType, string $expectedScheduledFor, string $scheduledAtLocal, string $timezone, string $approvalId): array
    {
        return app(McpScheduleRescheduling::class)->enqueue(
            $this->context,
            $clientId,
            $campaignId,
            $scheduleId,
            $scheduleType,
            $expectedScheduledFor,
            $scheduledAtLocal,
            $timezone,
            $approvalId
        );
    }

    /**
     * Public status preserves OAuth; internal worker recovery remains possible after revocation.
     * @return array<mixed>
     */
    public function rescheduleStatus(int $clientId, string $approvalId): array
    {
        $this->context->requireClient($clientId, McpScopes::RESCHEDULE_SCHEDULES);
        $row = app(McpScheduleRescheduling::class)->byApproval($approvalId);
        if (!is_array($row) || (int) $row['client_id'] !== $clientId || (int) $row['user_id'] !== $this->context->userId()
            || (int) $row['authorization_id'] !== $this->context->authorizationId()) {
            throw new DomainException('Reagendamento não encontrado.');
        }
        return app(McpScheduleRescheduling::class)->reconcile($approvalId);
    }

    /** @return array<string,mixed> */
    private function ownedSchedule(int $clientId, int $campaignId, int $scheduleId, string $scheduleType): array
    {
        if ($scheduleId < 1 || !in_array($scheduleType, ['broadcast', 'poll', 'model_update'], true)) {
            throw new InvalidArgumentException('Tipo ou identificador de agendamento inválido.');
        }
        $campaign = app(CampaignRepository::class)->forUser($campaignId, $this->context->userId());
        if (!is_array($campaign) || (int) $campaign['client_id'] !== $clientId) {
            throw new DomainException('Campanha não autorizada.');
        }
        $schedule = $scheduleType === 'model_update'
            ? app(CampaignRepository::class)->scheduledCommunityTemplateUpdateForUser($scheduleId, $campaignId, $this->context->userId())
            : app(CampaignRepository::class)->scheduledBroadcastForUser($scheduleId, $campaignId, $this->context->userId());
        if (!is_array($schedule) || ($scheduleType !== 'model_update' && (string) $schedule['schedule_type'] !== $scheduleType)
            || (string) ($schedule['connection_id'] ?? '') === ''
            || preg_match('/^[0-9a-f-]{36}$/iD', (string) ($schedule['connector_job_id'] ?? '')) !== 1) {
            throw new DomainException('Agendamento não disponível ou já iniciado.');
        }
        if ($scheduleType !== 'model_update' && McpScheduleEditTools::hasBlockingIntent(
            (string) $schedule['connection_id'],
            (string) $schedule['connector_job_id']
        )) {
            throw new DomainException('Este agendamento possui uma edição pendente. Aguarde a reconciliação.');
        }
        if ($scheduleType !== 'model_update' && McpScheduleRouteTools::hasBlockingIntent(
            (string) $schedule['connection_id'],
            (string) $schedule['connector_job_id']
        )) {
            throw new DomainException('Este agendamento possui uma troca de destinos pendente. Aguarde a reconciliação.');
        }
        return $schedule;
    }

    private static function parseScheduleDate(string $scheduledAtLocal, string $timezone): DateTimeImmutable
    {
        if ($timezone !== 'America/Sao_Paulo') {
            throw new InvalidArgumentException('O agendamento usa o fuso America/Sao_Paulo do painel.');
        }
        return app(CampaignScheduleDate::class)->parseBroadcastSchedule($scheduledAtLocal);
    }

    /** @return array<string,mixed> */
    private static function parameters(int $campaignId, int $scheduleId, string $scheduleType, string $expectedScheduledFor, string $scheduledAtLocal, string $timezone): array
    {
        return compact('campaignId', 'scheduleId', 'scheduleType', 'expectedScheduledFor', 'scheduledAtLocal', 'timezone');
    }

    /** @return array<string,mixed> */
    private static function cancelParameters(int $campaignId, int $scheduleId, string $scheduleType, string $expectedScheduledFor, string $connectorJobId): array
    {
        return compact('campaignId', 'scheduleId', 'scheduleType', 'expectedScheduledFor', 'connectorJobId');
    }
}
