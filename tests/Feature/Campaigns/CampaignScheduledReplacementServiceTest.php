<?php

declare(strict_types=1);

namespace Tests\Feature\Campaigns;

use App\Domain\Campaigns\CampaignScheduledReplacementService;
use LogicException;
use Tests\Support\TruncatesDatabase;
use Tests\TestCase;

/**
 * Porte de tests/campaign_scheduled_replacement_service_smoke.php do original.
 */
final class CampaignScheduledReplacementServiceTest extends TestCase
{
    use TruncatesDatabase;

    public function testOriginalScenario(): void
    {
        $expectLogicException = static function (callable $callback, string $expectedMessage, string $message): void {
            try {
                $callback();
            } catch (LogicException $exception) {
                self::assertTrue($exception->getMessage() === $expectedMessage, $message . ' (mensagem inesperada)');
                return;
            }
            self::assertTrue(false, $message);
        };

        $jobId = '12345678-1234-1234-1234-123456789abc';
        $schedule = ['id' => 41, 'connection_id' => 'connection-test', 'connector_job_id' => $jobId];

        $calls = [];
        $service = new CampaignScheduledReplacementService(
            function (string $connectionId, string $connectorJobId) use (&$calls): array {
                $calls[] = ['cancel_broadcast', $connectionId, $connectorJobId];
                return ['cancelled' => true];
            },
            function (string $connectionId, string $connectorJobId) use (&$calls): array {
                $calls[] = ['cancel_model', $connectionId, $connectorJobId];
                return ['cancelled' => true];
            },
            function (int $scheduleId, int $campaignId, int $userId) use (&$calls): bool {
                $calls[] = ['delete_broadcast', $scheduleId, $campaignId, $userId];
                return true;
            },
            function (int $scheduleId, int $campaignId, int $userId) use (&$calls): bool {
                $calls[] = ['delete_model', $scheduleId, $campaignId, $userId];
                return true;
            },
        );

        $service->cancelForReplacement($schedule, true, 30, 20);
        self::assertTrue($calls === [
            ['cancel_broadcast', 'connection-test', $jobId],
            ['delete_broadcast', 41, 30, 20],
        ], 'O cancelamento de disparo mudou a ordem ou os argumentos.');

        $calls = [];
        $service->cancelForReplacement($schedule, false, 30, 20);
        self::assertTrue($calls === [
            ['cancel_model', 'connection-test', $jobId],
            ['delete_model', 41, 30, 20],
        ], 'O cancelamento de modelo mudou a ordem ou os argumentos.');

        $invalidMessage = __('campaigns.detail.feedback.nao_foi_possivel_localizar_o_agendamento_original_no_conecto');
        foreach ([
            [],
            ['id' => 0, 'connection_id' => 'connection-test', 'connector_job_id' => $jobId],
            ['id' => 41, 'connection_id' => '', 'connector_job_id' => $jobId],
            ['id' => 41, 'connection_id' => 'connection-test', 'connector_job_id' => 'invalid'],
        ] as $invalidSchedule) {
            $calls = [];
            $expectLogicException(
                static fn (): mixed => $service->cancelForReplacement($invalidSchedule, true, 30, 20),
                $invalidMessage,
                'Um identificador inválido foi aceito.',
            );
            self::assertTrue($calls === [], 'Um identificador inválido alcançou o conector ou o repositório.');
        }

        $connectorFailureCalls = [];
        $connectorFailureService = new CampaignScheduledReplacementService(
            function () use (&$connectorFailureCalls): array {
                $connectorFailureCalls[] = 'cancel';
                return ['cancelled' => false];
            },
            function () use (&$connectorFailureCalls): ?array {
                $connectorFailureCalls[] = 'cancel';
                return null;
            },
            function () use (&$connectorFailureCalls): bool {
                $connectorFailureCalls[] = 'delete';
                return true;
            },
            function () use (&$connectorFailureCalls): bool {
                $connectorFailureCalls[] = 'delete';
                return true;
            },
        );
        $expectLogicException(
            static fn (): mixed => $connectorFailureService->cancelForReplacement($schedule, true, 30, 20),
            __('campaigns.detail.feedback.este_agendamento_ja_comecou_ou_nao_pode_ser_substituido_atua'),
            'Um agendamento iniciado/em execução não preservou a falha do conector.',
        );
        self::assertTrue($connectorFailureCalls === ['cancel'], 'Uma falha do conector alcançou a persistência.');

        $persistenceFailureCalls = [];
        $persistenceFailureService = new CampaignScheduledReplacementService(
            function () use (&$persistenceFailureCalls): array {
                $persistenceFailureCalls[] = 'cancel';
                return ['cancelled' => true];
            },
            function () use (&$persistenceFailureCalls): array {
                $persistenceFailureCalls[] = 'cancel';
                return ['cancelled' => true];
            },
            function (int $scheduleId, int $campaignId, int $userId) use (&$persistenceFailureCalls): bool {
                $persistenceFailureCalls[] = ['delete', $scheduleId, $campaignId, $userId];
                return false;
            },
            function (int $scheduleId, int $campaignId, int $userId) use (&$persistenceFailureCalls): bool {
                $persistenceFailureCalls[] = ['delete', $scheduleId, $campaignId, $userId];
                return false;
            },
        );
        $expectLogicException(
            static fn (): mixed => $persistenceFailureService->cancelForReplacement($schedule, true, 30, 999),
            __('campaigns.detail.feedback.o_agendamento_antigo_foi_cancelado_mas_nao_foi_possivel_atua'),
            'A falha de persistência/isolamento não foi preservada.',
        );
        self::assertTrue($persistenceFailureCalls === [
            'cancel',
            ['delete', 41, 30, 999],
        ], 'A falha parcial mudou a ordem ou duplicou operações.');

        $guardCalls = [];
        $guardedService = new CampaignScheduledReplacementService(
            function () use (&$guardCalls): array {
                $guardCalls[] = 'cancel';
                return ['cancelled' => true];
            },
            function () use (&$guardCalls): array {
                $guardCalls[] = 'cancel_model';
                return ['cancelled' => true];
            },
            function () use (&$guardCalls): bool {
                $guardCalls[] = 'delete';
                return true;
            },
            function () use (&$guardCalls): bool {
                $guardCalls[] = 'delete_model';
                return true;
            },
            function (string $connectionId, string $connectorJobId) use (&$guardCalls, $jobId): bool {
                $guardCalls[] = ['guard', $connectionId, $connectorJobId];
                return $connectorJobId === $jobId;
            },
        );
        $expectLogicException(
            static fn (): mixed => $guardedService->cancelForReplacement($schedule, true, 30, 20),
            __('settings.mcp.schedule_edit_pending'),
            'A substituição não respeitou uma edição MCP pendente.',
        );
        self::assertTrue(
            $guardCalls === [['guard', 'connection-test', $jobId]],
            'Uma edição MCP pendente alcançou o cancelamento ou a exclusão.'
        );

        self::assertTrue(CampaignScheduledReplacementService::production() instanceof CampaignScheduledReplacementService, 'A composição de produção não pode ser criada.');
    }
}
