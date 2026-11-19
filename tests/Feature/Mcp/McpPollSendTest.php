<?php

declare(strict_types=1);

namespace Tests\Feature\Mcp;

use App\Domain\Mcp\McpApprovals;
use App\Domain\Mcp\McpAuthorizationRepository;
use App\Domain\Mcp\McpPollSendTools;
use App\Domain\Mcp\McpScopes;
use App\Domain\Mcp\McpTokenContext;
use App\Support\LegacyDb;
use DomainException;
use InvalidArgumentException;
use LogicException;
use RuntimeException;
use Tests\Support\CampaignFixtures;
use Tests\Support\TruncatesDatabase;
use Tests\TestCase;

/**
 * Porte de tests/mcp_poll_send_smoke.php do original.
 */
final class McpPollSendTest extends TestCase
{
    use CampaignFixtures;
    use TruncatesDatabase;

    public function testOriginalScenario(): void
    {
        config(['grupizo.legacy_env.MCP_WRITE_POLLS_SEND_ENABLED' => '1']);
        config(['grupizo.legacy_env.MCP_WRITE_POLLS_PREPARE_ENABLED' => '1']);
        config(['grupizo.legacy_env.MCP_WRITE_APPROVALS_ENABLED' => '1']);


        $pdo = LegacyDb::connection();
        $pdo->exec("INSERT INTO users (id,email,password_hash,email_verified_at,plan_code) VALUES (1,'owner@example.test','x',CURRENT_TIMESTAMP,'plus')");
        $pdo->exec("INSERT INTO clients (id,user_id,name) VALUES (10,1,'Permitido'),(20,1,'Restrito')");
        $this->legacyOrganizations();
        $pdo->exec("INSERT INTO whatsapp_accounts (id,client_id,connection_id,display_name,phone_number,connection_status) VALUES (100,10,'test-a','A','5511999999999','connected'),(200,20,'test-b','B','5511888888888','connected')");
        $pdo->exec("INSERT INTO campaigns (id,client_id,whatsapp_account_id,name,message_text,status) VALUES (300,10,100,'Permitida','','active'),(400,20,200,'Restrita','','active')");
        $pdo->exec("INSERT INTO campaign_whatsapp_accounts (campaign_id,whatsapp_account_id,execution_weight,is_primary,provisioning_status) VALUES (300,100,100,true,'active'),(400,200,100,true,'active')");
        $pdo->exec("INSERT INTO campaign_community_instances (id,campaign_id,community_jid,community_sequence,community_name,status) VALUES (500,300,'test-500@g.us',1,'Permitida','active'),(600,400,'test-600@g.us',1,'Restrita','active')");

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
        $old = $repo->create(1, 'https://test.example/read', 'Leitura', [10], [McpScopes::PREPARE_POLLS]);
        $oldTools = new McpPollSendTools(new McpTokenContext(1, $old, $repo, [McpScopes::PREPARE_POLLS]));
        $denied(
            fn () => $oldTools->sendPrepare(10, 300, 'Pergunta?', ['Sim', 'Não'], false, [500], 'poll-old-001'),
            'Integração anterior obteve permissão de envio.'
        );
        $grant = $repo->create(1, 'https://test.example/send', 'Envio', [10], [McpScopes::SEND_POLLS]);
        $calls = [];
        $remote = null;
        $jobId = '11111111-1111-4111-8111-111111111111';
        $tools = new McpPollSendTools(
            new McpTokenContext(1, $grant, $repo, [McpScopes::SEND_POLLS]),
            static function (
                string $connectionId,
                array $communities,
                string $question,
                array $options,
                int $selectableCount,
                array $routes,
                string $operationId
            ) use (&$calls, &$remote, $jobId): ?array {
                $calls[] = compact('connectionId', 'communities', 'question', 'options', 'selectableCount', 'routes', 'operationId');
                $remote = ['jobId' => $jobId];
                return $remote;
            },
            static function (string $connectionId, string $operationId) use (&$remote): ?array {
                return $remote;
            },
            static fn (string $connectionId): ?array => ['status' => 'connected']
        );
        $server = \Mcp\Server::builder()->setServerInfo('Poll Send Test', '0.1.0')
            ->addTool([$tools, 'sendPrepare'], name: 'grupizo_poll_send_prepare')
            ->addTool([$tools, 'send'], name: 'grupizo_poll_send')
            ->addTool([$tools, 'sendStatus'], name: 'grupizo_poll_send_status')->build();
        $check($server instanceof \Mcp\Server, 'SDK rejeitou ferramentas de envio.');
        $denied(
            fn () => $tools->sendPrepare(20, 400, 'Pergunta?', ['Sim', 'Não'], false, [600], 'poll-cross-001'),
            'Cliente não consentido preparou enquete.'
        );
        $denied(
            fn () => $tools->sendPrepare(10, 300, 'Pergunta?', ['Sim', 'Não'], false, [600], 'poll-target-001'),
            'Comunidade de outro cliente foi aceita.'
        );
        $prepared = $tools->sendPrepare(10, 300, ' Pergunta? ', [' Sim ', 'Não'], false, [500], 'poll-send-test-0001');
        $check(
            $calls === [] && (int) $pdo->query('SELECT COUNT(*) FROM campaign_broadcasts')->fetchColumn() === 0,
            'Preparação criou registro ou envio.'
        );
        $check(
            $tools->sendPrepare(10, 300, 'Pergunta?', ['Sim', 'Não'], false, [500], 'poll-send-test-0001') === $prepared,
            'Preparação não é idempotente.'
        );
        $denied(
            fn () => $tools->send(10, 300, 'Pergunta?', ['Sim', 'Não'], false, [500], $prepared['approval_id']),
            'Envio sem aprovação foi aceito.'
        );
        app(McpApprovals::class)->decide($prepared['approval_id'], 1, true);
        $denied(
            fn () => $tools->send(10, 300, 'Outra?', ['Sim', 'Não'], false, [500], $prepared['approval_id']),
            'Aprovação aceitou parâmetros diferentes.'
        );
        $result = $tools->send(10, 300, 'Pergunta?', ['Sim', 'Não'], false, [500], $prepared['approval_id']);
        $check(
            $result['status'] === 'queued' && count($calls) === 1 && $calls[0]['question'] === 'Pergunta?'
            && $calls[0]['communities'] === ['test-500@g.us'] && $calls[0]['operationId'] === $result['operation_id'],
            'Enquete não usou serviço/identidade persistente.'
        );
        $check($result['broadcast_status'] === 'scheduled', 'Job aceito não foi registrado no disparo.');
        $check(
            $tools->sendStatus(10, $prepared['approval_id']) === $result && count($calls) === 1,
            'Consulta de status iniciou novo envio.'
        );
        $check(
            $tools->send(10, 300, 'Pergunta?', ['Sim', 'Não'], false, [500], $prepared['approval_id']) === $result
            && count($calls) === 1 && (int) $pdo->query('SELECT COUNT(*) FROM campaign_broadcasts')->fetchColumn() === 1,
            'Repetição duplicou enquete.'
        );
        $reconnectedTools = new McpPollSendTools(
            new McpTokenContext(1, $grant, $repo, [McpScopes::SEND_POLLS]),
            static function (...$args): ?array {
                throw new RuntimeException('Reconexão tentou enfileirar novamente.');
            },
            static fn (string $connectionId, string $operationId): ?array => ['jobId' => $jobId],
            static fn (string $connectionId): ?array => ['status' => 'connected']
        );
        $check(
            $reconnectedTools->sendStatus(10, $prepared['approval_id']) === $result
            && $reconnectedTools->send(10, 300, 'Pergunta?', ['Sim', 'Não'], false, [500], $prepared['approval_id']) === $result,
            'Reconexão do cliente repetiu operação confirmada.'
        );
        $pdo->prepare("UPDATE campaign_broadcasts SET status='completed' WHERE id=?")->execute([$result['poll_id']]);
        $completed = $tools->sendStatus(10, $prepared['approval_id']);
        $check(
            $completed['status'] === 'completed' && $completed['submission_status'] === 'queued'
            && $completed['broadcast_status'] === 'completed' && count($calls) === 1,
            'Consulta de enquete concluída deve informar conclusão sem repetir envio.'
        );
        $check($repo->revoke($grant, 1), 'Revogação falhou.');
        $denied(fn () => $tools->sendStatus(10, $prepared['approval_id']), 'Revogação não bloqueou consulta.');

        $revokedGrant = $repo->create(1, 'https://test.example/revoked', 'Revogado', [10], [McpScopes::SEND_POLLS]);
        $revokedCalls = 0;
        $revokedTools = new McpPollSendTools(
            new McpTokenContext(1, $revokedGrant, $repo, [McpScopes::SEND_POLLS]),
            static function (...$args) use (&$revokedCalls): ?array {
                $revokedCalls++;
                return null;
            }
        );
        $revoked = $revokedTools->sendPrepare(10, 300, 'Revogada?', ['Sim', 'Não'], false, [500], 'poll-revoked-001');
        app(McpApprovals::class)->decide($revoked['approval_id'], 1, true);
        $check($repo->revoke($revokedGrant, 1), 'Revogação intermediária falhou.');
        $beforeRevokedSend = (int) $pdo->query('SELECT COUNT(*) FROM campaign_broadcasts')->fetchColumn();
        $denied(
            fn () => $revokedTools->send(10, 300, 'Revogada?', ['Sim', 'Não'], false, [500], $revoked['approval_id']),
            'Revogação entre aprovação e execução permitiu envio.'
        );
        $check(
            $revokedCalls === 0 && (int) $pdo->query('SELECT COUNT(*) FROM campaign_broadcasts')->fetchColumn() === $beforeRevokedSend,
            'Revogação intermediária criou intenção ou job.'
        );

        $raceGrant = $repo->create(1, 'https://test.example/race', 'Concorrência', [10], [McpScopes::SEND_POLLS]);
        $raceCalls = 0;
        $raceDuringDispatch = [];
        $raceTools = null;
        $raceApprovalId = '';
        $raceJobId = '44444444-4444-4444-8444-444444444444';
        $raceTools = new McpPollSendTools(
            new McpTokenContext(1, $raceGrant, $repo, [McpScopes::SEND_POLLS]),
            static function (...$args) use (&$raceCalls, &$raceDuringDispatch, &$raceTools, &$raceApprovalId, $raceJobId): ?array {
                $raceCalls++;
                $raceDuringDispatch[] = $raceTools->sendStatus(10, $raceApprovalId);
                $raceDuringDispatch[] = $raceTools->send(
                    10,
                    300,
                    'Concorrente?',
                    ['Sim', 'Não'],
                    false,
                    [500],
                    $raceApprovalId
                );
                return ['jobId' => $raceJobId];
            },
            static fn (string $connectionId, string $operationId): ?array => null,
            static fn (string $connectionId): ?array => ['status' => 'connected']
        );
        $racePrepared = $raceTools->sendPrepare(
            10,
            300,
            'Concorrente?',
            ['Sim', 'Não'],
            false,
            [500],
            'poll-race-test-0001'
        );
        $raceApprovalId = $racePrepared['approval_id'];
        app(McpApprovals::class)->decide($raceApprovalId, 1, true);
        $raceResult = $raceTools->send(10, 300, 'Concorrente?', ['Sim', 'Não'], false, [500], $raceApprovalId);
        $check(
            $raceCalls === 1 && count($raceDuringDispatch) === 2
            && $raceDuringDispatch[0]['status'] === 'pending_confirmation'
            && $raceDuringDispatch[1]['status'] === 'pending_confirmation',
            'Consulta e segunda execução durante dispatch repetiram o envio.'
        );
        $check(
            $raceResult['status'] === 'queued' && $raceResult['broadcast_status'] === 'scheduled',
            'Confirmação do job após consulta concorrente deixou disparo sem agendamento.'
        );
        $check(
            $raceTools->sendStatus(10, $raceApprovalId) === $raceResult && $raceCalls === 1,
            'Consulta final do cenário concorrente reexecutou o envio.'
        );

        $uncertainGrant = $repo->create(1, 'https://test.example/uncertain', 'Incerto', [10], [McpScopes::SEND_POLLS]);
        $uncertainCalls = 0;
        $uncertainRemote = null;
        $uncertainTools = new McpPollSendTools(
            new McpTokenContext(1, $uncertainGrant, $repo, [McpScopes::SEND_POLLS]),
            static function (...$args) use (&$uncertainCalls): ?array {
                $uncertainCalls++;
                return null;
            },
            static function (string $connectionId, string $operationId) use (&$uncertainRemote): ?array {
                return $uncertainRemote;
            },
            static fn (string $connectionId): ?array => ['status' => 'connected']
        );
        $uncertain = $uncertainTools->sendPrepare(10, 300, 'Incerta?', ['Sim', 'Não'], true, [500], 'poll-uncertain-001');
        app(McpApprovals::class)->decide($uncertain['approval_id'], 1, true);
        $pending = $uncertainTools->send(10, 300, 'Incerta?', ['Sim', 'Não'], true, [500], $uncertain['approval_id']);
        $check($pending['status'] === 'pending_confirmation' && $uncertainCalls === 1, 'Timeout não ficou incerto.');
        $uncertainTools->sendStatus(10, $uncertain['approval_id']);
        $uncertainTools->send(10, 300, 'Incerta?', ['Sim', 'Não'], true, [500], $uncertain['approval_id']);
        $check($uncertainCalls === 1, 'Consulta ou retry repetiu envio incerto.');
        $uncertainRemote = ['jobId' => '22222222-2222-4222-8222-222222222222'];
        $restartedTools = new McpPollSendTools(
            new McpTokenContext(1, $uncertainGrant, $repo, [McpScopes::SEND_POLLS]),
            static function (...$args): ?array {
                throw new RuntimeException('Reinício tentou enfileirar novamente.');
            },
            static function (string $connectionId, string $operationId) use (&$uncertainRemote): ?array {
                return $uncertainRemote;
            },
            static fn (string $connectionId): ?array => ['status' => 'connected']
        );
        $resolved = $restartedTools->sendStatus(10, $uncertain['approval_id']);
        $check($resolved['status'] === 'queued' && $uncertainCalls === 1, 'GET não reconciliou resultado incerto.');
        $check(
            $restartedTools->send(10, 300, 'Incerta?', ['Sim', 'Não'], true, [500], $uncertain['approval_id']) === $resolved,
            'Reconexão após resultado incerto tentou novo envio.'
        );

        $offlineGrant = $repo->create(1, 'https://test.example/offline', 'Offline', [10], [McpScopes::SEND_POLLS]);
        $offlineCalls = 0;
        $online = false;
        $offlineTools = new McpPollSendTools(
            new McpTokenContext(1, $offlineGrant, $repo, [McpScopes::SEND_POLLS]),
            static function (...$args) use (&$offlineCalls): ?array {
                $offlineCalls++;
                return ['jobId' => '33333333-3333-4333-8333-333333333333'];
            },
            null,
            static function (string $connectionId) use (&$online): ?array {
                return ['status' => $online ? 'connected' : 'disconnected'];
            }
        );
        $offline = $offlineTools->sendPrepare(10, 300, 'Offline?', ['Sim', 'Não'], false, [500], 'poll-offline-test-0001');
        app(McpApprovals::class)->decide($offline['approval_id'], 1, true);
        $waiting = $offlineTools->send(10, 300, 'Offline?', ['Sim', 'Não'], false, [500], $offline['approval_id']);
        $check($waiting['status'] === 'waiting_for_connection' && $offlineCalls === 0, 'Conexão indisponível enviou enquete.');
        $statusOnly = $offlineTools->sendStatus(10, $offline['approval_id']);
        $check($statusOnly['status'] === 'ready' && $offlineCalls === 0, 'Consulta de status iniciou job pendente.');
        $online = true;
        $check(
            $offlineTools->sendStatus(10, $offline['approval_id'])['status'] === 'ready' && $offlineCalls === 0,
            'Consulta de status criou job após reconexão.'
        );
        $check($offlineTools->send(10, 300, 'Offline?', ['Sim', 'Não'], false, [500], $offline['approval_id'])['status'] === 'queued'
            && $offlineCalls === 1, 'Execução explícita não retomou job uma vez.');
        config(['grupizo.legacy_env.MCP_WRITE_POLLS_SEND_ENABLED' => '0']);
        $denied(fn () => $offlineTools->sendStatus(10, $offline['approval_id']), 'Flag desativada manteve acesso ao envio.');

        // Original: MCP: enquetes com prévia, aprovação, isolamento, idempotência, revogação e status GET-only OK

        // As conferências acima lançam exceção se o comportamento do original não se mantiver.
        $this->addToAssertionCount(1);
    }
}
