<?php

declare(strict_types=1);

namespace Tests\Feature\Mcp;

use App\Domain\Mcp\McpApprovals;
use App\Domain\Mcp\McpAuthorizationRepository;
use App\Domain\Mcp\McpScheduleCreation;
use App\Domain\Mcp\McpScopes;
use App\Domain\Mcp\McpTokenContext;
use App\Support\LegacyDb;
use DateTimeImmutable;
use DateTimeZone;
use DomainException;
use InvalidArgumentException;
use LogicException;
use RuntimeException;
use Tests\Support\CampaignFixtures;
use Tests\Support\TruncatesDatabase;
use Tests\TestCase;

/**
 * Porte de tests/mcp_schedule_create_smoke.php do original.
 */
final class McpScheduleCreateTest extends TestCase
{
    use CampaignFixtures;
    use TruncatesDatabase;

    public function testOriginalScenario(): void
    {
        config(['grupizo.legacy_env.MCP_WRITE_SCHEDULE_CREATE_ENABLED' => '1']);
        config(['grupizo.legacy_env.MCP_WRITE_APPROVALS_ENABLED' => '1']);


        $pdo = LegacyDb::connection();
        $pdo->exec("INSERT INTO users (id,email,password_hash,email_verified_at,plan_code) VALUES (1,'owner@example.test','x',CURRENT_TIMESTAMP,'plus')");
        $pdo->exec("INSERT INTO clients (id,user_id,name) VALUES (10,1,'Permitido'),(20,1,'Restrito')");
        $this->legacyOrganizations();
        $pdo->exec("INSERT INTO whatsapp_accounts (id,client_id,connection_id,display_name,phone_number,connection_status) VALUES (100,10,'test-a','A','5511999999999','connected'),(200,20,'test-b','B','5511888888888','connected')");
        $pdo->exec("INSERT INTO campaigns (id,client_id,whatsapp_account_id,name,message_text,status) VALUES (300,10,100,'Permitida','','active'),(400,20,200,'Restrita','','active')");
        $pdo->exec("INSERT INTO campaign_whatsapp_accounts (campaign_id,whatsapp_account_id,execution_weight,is_primary,provisioning_status) VALUES (300,100,100,true,'active'),(400,200,100,true,'active')");
        $pdo->exec("INSERT INTO campaign_community_instances (id,campaign_id,community_jid,community_sequence,community_name,status) VALUES (500,300,'test-500@g.us',1,'Permitida','active'),(600,400,'test-600@g.us',1,'Restrita','active')");
        $tomorrow = (new DateTimeImmutable('now', new DateTimeZone('America/Sao_Paulo')))->modify('+2 days')->format('Y-m-d\TH:i:s');
        $check = static function (bool $condition, string $message): void {
            if (!$condition) {
                throw new RuntimeException($message);
            }
        };
        $denied = static function (callable $action, string $message): void {
            try {
                $action();
            } catch (DomainException|InvalidArgumentException|LogicException) {
                return;
            }
            throw new RuntimeException($message);
        };
        $repo = new McpAuthorizationRepository($pdo);
        $readGrant = $repo->create(1, 'https://test.example/read', 'Leitura', [10], [McpScopes::READ_SCHEDULES]);
        $readTools = new McpScheduleCreation(new McpTokenContext(1, $readGrant, $repo, [McpScopes::READ_SCHEDULES]));
        $denied(fn () => $readTools->createPrepare(10, 300, 'Teste', [500], $tomorrow, 'America/Sao_Paulo', false, 'schedule-read-0001'), 'Concessão de leitura preparou envio.');
        $grant = $repo->create(1, 'https://test.example/create', 'Criação', [10], [McpScopes::CREATE_SCHEDULES]);
        $calls = [];
        $remote = null;
        $online = true;
        $jobId = '11111111-1111-4111-8111-111111111111';
        $tools = new McpScheduleCreation(
            new McpTokenContext(1, $grant, $repo, [McpScopes::CREATE_SCHEDULES]),
            $send = static function (string $connectionId, array $communities, string $message, string $utc, string $operationId, bool $disableReplies, array $routes) use (&$calls, &$remote, $jobId): ?array {
                $calls[] = compact('connectionId', 'communities', 'message', 'utc', 'operationId', 'disableReplies', 'routes');
                $remote = ['jobId' => $jobId];
                return $remote;
            },
            $status = static function (string $connectionId, string $operationId) use (&$remote): ?array {
                return $remote;
            },
            $connection = static function (string $connectionId) use (&$online): ?array {
                return ['status' => $online ? 'connected' : 'disconnected'];
            }
        );
        $server = \Mcp\Server::builder()->setServerInfo('Schedule Creation Test', '0.1.0')
            ->addTool([$tools, 'createPrepare'], name: 'grupizo_campaign_schedule_create_prepare')
            ->addTool([$tools, 'create'], name: 'grupizo_campaign_schedule_create')
            ->addTool([$tools, 'createStatus'], name: 'grupizo_campaign_schedule_create_status')->build();
        $check($server instanceof \Mcp\Server, 'SDK rejeitou esquema da criação.');
        $denied(fn () => $tools->createPrepare(20, 400, 'Teste', [600], $tomorrow, 'America/Sao_Paulo', false, 'schedule-cross-0001'), 'Cliente não consentido preparou envio.');
        $denied(fn () => $tools->createPrepare(10, 300, 'Teste', [600], $tomorrow, 'America/Sao_Paulo', false, 'schedule-target-0001'), 'Comunidade de outro cliente foi aceita.');
        $prepared = $tools->createPrepare(10, 300, 'Teste', [500], $tomorrow, 'America/Sao_Paulo', false, 'schedule-create-0001');
        $check((int) $pdo->query('SELECT COUNT(*) FROM campaign_broadcasts')->fetchColumn() === 0 && $calls === [], 'Preparação criou job.');
        $check($tools->createPrepare(10, 300, 'Teste', [500], $tomorrow, 'America/Sao_Paulo', false, 'schedule-create-0001') === $prepared, 'Preparação não foi idempotente.');
        $denied(fn () => $tools->create(10, 300, 'Teste', [500], $tomorrow, 'America/Sao_Paulo', false, $prepared['approval_id']), 'Criação sem aprovação foi aceita.');
        app(McpApprovals::class)->decide($prepared['approval_id'], 1, true);
        $denied(fn () => $tools->create(10, 300, 'Mensagem alterada', [500], $tomorrow, 'America/Sao_Paulo', false, $prepared['approval_id']), 'Conteúdo divergente foi aceito.');
        $result = $tools->create(10, 300, 'Teste', [500], $tomorrow, 'America/Sao_Paulo', false, $prepared['approval_id']);
        $check($result['status'] === 'pending_routing' && $calls === [], 'Request dispatched schedule');
        $check($tools->createStatus(10, $prepared['approval_id'])['status'] === 'pending_routing' && $calls === [], 'Status dispatched schedule');
        $result = McpScheduleCreation::processOne($prepared['approval_id'], $send, $status, $connection);
        $check($result['status'] === 'scheduled' && count($calls) === 1 && $calls[0]['operationId'] === $result['operation_id']
            && $calls[0]['communities'] === ['test-500@g.us'], 'Criação não reutilizou roteamento e ID estável.');
        $check($pdo->query('SELECT status FROM campaign_broadcasts WHERE id = ' . (int) $result['schedule_id'])->fetchColumn() === 'scheduled', 'Job aceito não foi marcado como agendado.');
        $check($tools->create(10, 300, 'Teste', [500], $tomorrow, 'America/Sao_Paulo', false, $prepared['approval_id']) === $result
            && count($calls) === 1 && (int) $pdo->query('SELECT COUNT(*) FROM campaign_broadcasts')->fetchColumn() === 1, 'Repetição duplicou job ou registro.');
        $check($tools->createStatus(10, $prepared['approval_id']) === $result, 'Consulta alterou agendamento confirmado.');
        $check($repo->revoke($grant, 1), 'Revogação falhou.');
        $denied(fn () => $tools->createStatus(10, $prepared['approval_id']), 'Revogação manteve consulta de escrita.');

        $unknownGrant = $repo->create(1, 'https://test.example/unknown', 'Incerto', [10], [McpScopes::CREATE_SCHEDULES]);
        $unknownCalls = 0;
        $remoteJob = null;
        $unknownTools = new McpScheduleCreation(
            new McpTokenContext(1, $unknownGrant, $repo, [McpScopes::CREATE_SCHEDULES]),
            $unknownSend = static function (string $connectionId, array $communities, string $message, string $utc, string $operationId, bool $disableReplies, array $routes) use (&$unknownCalls): ?array {
                $unknownCalls++;
                return null;
            },
            $unknownStatus = static function (string $connectionId, string $operationId) use (&$remoteJob): ?array {
                return $remoteJob;
            },
            static fn (string $connectionId): ?array => ['status' => 'connected']
        );
        $unknown = $unknownTools->createPrepare(10, 300, 'Incerta', [500], $tomorrow, 'America/Sao_Paulo', true, 'schedule-unknown-0001');
        app(McpApprovals::class)->decide($unknown['approval_id'], 1, true);
        $uncertain = $unknownTools->create(10, 300, 'Incerta', [500], $tomorrow, 'America/Sao_Paulo', true, $unknown['approval_id']);
        $uncertain = McpScheduleCreation::processOne($unknown['approval_id'], $unknownSend, $unknownStatus, $connection);
        $check($uncertain['status'] === 'pending_confirmation' && $unknownCalls === 1, 'Timeout não ficou incerto.');
        $unknownTools->create(10, 300, 'Incerta', [500], $tomorrow, 'America/Sao_Paulo', true, $unknown['approval_id']);
        $check($unknownCalls === 1 && (int) $pdo->query('SELECT COUNT(*) FROM campaign_broadcasts')->fetchColumn() === 2, 'Retry de resultado incerto duplicou envio.');
        $remoteJob = ['jobId' => '22222222-2222-4222-8222-222222222222'];
        $repo->revoke($unknownGrant, 1);
        config(['grupizo.legacy_env.MCP_WRITE_SCHEDULE_CREATE_ENABLED' => '0']);
        $resolved = McpScheduleCreation::processOne($unknown['approval_id'], static function (): never {
            throw new RuntimeException('Recovery POST');
        }, $unknownStatus, $connection);
        config(['grupizo.legacy_env.MCP_WRITE_SCHEDULE_CREATE_ENABLED' => '1']);
        $check(
            $resolved['status'] === 'scheduled' && $resolved['connector_job_id'] === $remoteJob['jobId'] && $unknownCalls === 1,
            'Consulta não reconciliou job remoto pelo ID estável.'
        );

        $offlineGrant = $repo->create(1, 'https://test.example/offline', 'Offline', [10], [McpScopes::CREATE_SCHEDULES]);
        $offlineCalls = 0;
        $offlineOnline = false;
        $offlineTools = new McpScheduleCreation(
            new McpTokenContext(1, $offlineGrant, $repo, [McpScopes::CREATE_SCHEDULES]),
            $offlineSend = static function (string $connectionId, array $communities, string $message, string $utc, string $operationId, bool $disableReplies, array $routes) use (&$offlineCalls): ?array {
                $offlineCalls++;
                return ['jobId' => '33333333-3333-4333-8333-333333333333'];
            },
            null,
            $offlineConnection = static function (string $connectionId) use (&$offlineOnline): ?array {
                return ['status' => $offlineOnline ? 'connected' : 'disconnected'];
            }
        );
        $offline = $offlineTools->createPrepare(10, 300, 'Aguardar número', [500], $tomorrow, 'America/Sao_Paulo', false, 'schedule-offline-0001');
        app(McpApprovals::class)->decide($offline['approval_id'], 1, true);
        $waiting = $offlineTools->create(10, 300, 'Aguardar número', [500], $tomorrow, 'America/Sao_Paulo', false, $offline['approval_id']);
        $waiting = McpScheduleCreation::processOne($offline['approval_id'], $offlineSend, null, $offlineConnection);
        $check($waiting['status'] === 'waiting_for_connection' && $offlineCalls === 0, 'Número desconectado acionou envio.');
        $offlineOnline = true;
        $check(McpScheduleCreation::processOne($offline['approval_id'], $offlineSend, null, $offlineConnection)['status'] === 'scheduled'
            && $offlineCalls === 1, 'Retomada segura não agendou uma vez.');
        // Original: MCP: criação aprovada de agendamento, roteamento real, idempotência, isolamento, resultado incerto e revogação OK

        // As conferências acima lançam exceção se o comportamento do original não se mantiver.
        $this->addToAssertionCount(1);
    }
}
