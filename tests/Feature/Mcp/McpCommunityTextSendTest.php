<?php

declare(strict_types=1);

namespace Tests\Feature\Mcp;

use App\Domain\Mcp\McpApprovals;
use App\Domain\Mcp\McpAuthorizationRepository;
use App\Domain\Mcp\McpCommunityTextSendTools;
use App\Domain\Mcp\McpScopes;
use App\Domain\Mcp\McpTokenContext;
use App\Support\LegacyDb;
use DomainException;
use InvalidArgumentException;
use LogicException;
use PDOException;
use RuntimeException;
use Tests\Support\CampaignFixtures;
use Tests\Support\TruncatesDatabase;
use Tests\TestCase;

/**
 * Porte de tests/mcp_community_text_send_smoke.php do original.
 */
final class McpCommunityTextSendTest extends TestCase
{
    use CampaignFixtures;
    use TruncatesDatabase;

    public function testOriginalScenario(): void
    {
        config(['grupizo.legacy_env.MCP_WRITE_COMMUNITY_TEXT_SEND_ENABLED' => '1']);
        config(['grupizo.legacy_env.MCP_WRITE_APPROVALS_ENABLED' => '1']);


        $pdo = LegacyDb::connection();
        $pdo->exec("INSERT INTO users (id,email,password_hash,email_verified_at,plan_code) VALUES (1,'owner@example.test','x',CURRENT_TIMESTAMP,'plus')");
        $pdo->exec("INSERT INTO clients (id,user_id,name) VALUES (10,1,'Permitido'),(20,1,'Restrito')");
        $this->legacyOrganizations();
        $pdo->exec("INSERT INTO whatsapp_accounts (id,client_id,connection_id,display_name,phone_number,connection_status) VALUES (100,10,'test-a','A','5511999999999','connected'),(200,20,'test-b','B','5511888888888','connected')");
        $pdo->exec("INSERT INTO campaigns (id,client_id,whatsapp_account_id,name,message_text,status) VALUES (300,10,100,'Permitida','','active'),(400,20,200,'Restrita','','active')");
        $pdo->exec("INSERT INTO campaign_whatsapp_accounts (campaign_id,whatsapp_account_id,execution_weight,is_primary,provisioning_status) VALUES (300,100,100,true,'active'),(400,200,100,true,'active')");
        $pdo->exec("INSERT INTO campaign_community_instances (id,campaign_id,community_jid,community_sequence,community_name,status) VALUES (500,300,'test-500@g.us',1,'Permitida','active'),(600,400,'test-600@g.us',1,'Restrita','active')");
        $pdo->exec("INSERT INTO whatsapp_group_catalog (whatsapp_account_id,group_jid,entity_type,group_name,availability_status) VALUES (100,'test-500@g.us','community','Permitida','active'),(200,'test-600@g.us','community','Restrita','active')");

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
        $readGrant = $repo->create(1, 'https://test.example/read-message', 'Leitura', [10], [McpScopes::READ_GROUPS]);
        $readTools = new McpCommunityTextSendTools(new McpTokenContext(1, $readGrant, $repo, [McpScopes::READ_GROUPS]));
        $denied(
            fn () => $readTools->prepare(10, 300, 500, 100, 'test-a', 'Teste', 'message-read-test-01'),
            'Leitura ganhou permissão de envio.'
        );
        $grant = $repo->create(1, 'https://test.example/send-message', 'Envio', [10], [McpScopes::SEND_COMMUNITY_TEXT]);
        $calls = [];
        $remote = null;
        $sendText = static function (string $connectionId, string $jid, string $message, string $operationId) use (&$calls, &$remote): ?array {
            $calls[] = compact('connectionId', 'jid', 'message', 'operationId');
            $remote = ['status' => 'sent', 'messageId' => 'provider-1'];
            return $remote;
        };
        $statusText = static function (string $connectionId, string $operationId) use (&$remote): ?array {
            return $remote;
        };
        $connected = static fn (string $connectionId): ?array => ['status' => 'connected'];
        $tools = new McpCommunityTextSendTools(
            new McpTokenContext(1, $grant, $repo, [McpScopes::SEND_COMMUNITY_TEXT]),
            $sendText,
            $statusText,
            $connected
        );
        $server = \Mcp\Server::builder()->setServerInfo('Message Test', '0.1.0')
            ->addTool([$tools, 'prepare'], name: 'grupizo_community_text_send_prepare')
            ->addTool([$tools, 'send'], name: 'grupizo_community_text_send')
            ->addTool([$tools, 'sendStatus'], name: 'grupizo_community_text_send_status')->build();
        $check($server instanceof \Mcp\Server, 'SDK rejeitou ferramenta de mensagem.');
        $denied(
            fn () => $tools->prepare(20, 400, 600, 200, 'test-b', 'Teste', 'message-cross-0001'),
            'Cliente não consentido preparou mensagem.'
        );
        $denied(
            fn () => $tools->prepare(10, 300, 600, 100, 'test-a', 'Teste', 'message-target-0001'),
            'Comunidade de outro cliente foi aceita.'
        );
        $denied(
            fn () => $tools->prepare(10, 300, 500, 200, 'test-b', 'Teste', 'message-account-0001'),
            'Número de outro cliente foi aceito.'
        );
        $prepared = $tools->prepare(10, 300, 500, 100, 'test-a', ' Mensagem de teste ', 'message-send-test-0001');
        $check(
            $calls === [] && (int) $pdo->query('SELECT COUNT(*) FROM mcp_community_text_sends')->fetchColumn() === 0,
            'Preparação criou intenção ou enviou mensagem.'
        );
        $check(
            $tools->prepare(10, 300, 500, 100, 'test-a', 'Mensagem de teste', 'message-send-test-0001') === $prepared,
            'Preparação não é idempotente.'
        );
        $denied(
            fn () => $tools->send(10, 300, 500, 100, 'test-a', 'Mensagem de teste', $prepared['approval_id']),
            'Envio sem aprovação foi aceito.'
        );
        app(McpApprovals::class)->decide($prepared['approval_id'], 1, true);
        $denied(
            fn () => $tools->send(10, 300, 500, 100, 'test-a', 'Mensagem alterada', $prepared['approval_id']),
            'Aprovação aceitou conteúdo diferente.'
        );
        $denied(
            fn () => $tools->send(10, 300, 500, 100, 'test-b', 'Mensagem de teste', $prepared['approval_id']),
            'Aprovação aceitou outra conexão.'
        );
        $queued = $tools->send(10, 300, 500, 100, 'test-a', 'Mensagem de teste', $prepared['approval_id']);
        $check(
            $queued['status'] === 'queued' && $calls === []
            && $tools->sendStatus(10, $prepared['approval_id'])['status'] === 'queued',
            'Requisição MCP ou consulta de status executou envio externo.'
        );
        config(['grupizo.legacy_env.MCP_WRITE_COMMUNITY_TEXT_SEND_ENABLED' => '0']);
        $paused = McpCommunityTextSendTools::processOne($prepared['approval_id'], $sendText, $statusText, $connected);
        $check(
            $paused['status'] === 'queued' && $calls === []
            && !in_array($prepared['approval_id'], McpCommunityTextSendTools::pending(20, true), true)
            && McpCommunityTextSendTools::pending(20, false) === [],
            'Flag desativada permitiu o despacho de uma mensagem enfileirada.'
        );
        config(['grupizo.legacy_env.MCP_WRITE_COMMUNITY_TEXT_SEND_ENABLED' => '1']);
        $sent = McpCommunityTextSendTools::processOne($prepared['approval_id'], $sendText, $statusText, $connected);
        $check($sent['status'] === 'sent' && $sent['provider_message_id'] === 'provider-1'
            && count($calls) === 1 && $calls[0]['jid'] === 'test-500@g.us'
            && $calls[0]['operationId'] === $sent['operation_id'], 'Envio não preservou destino e identidade.');
        $check(
            (int) $pdo->query("SELECT COUNT(*) FROM security_audit_log WHERE event_name = 'mcp_community_text_send_requested'")->fetchColumn() === 1
            && (int) $pdo->query("SELECT COUNT(*) FROM security_audit_log WHERE event_name = 'mcp_community_text_send_confirmed'")->fetchColumn() === 1,
            'Envio não foi auditado uma vez em cada etapa.'
        );
        $check(!str_contains(
            (string) $pdo->query("SELECT context_json FROM security_audit_log WHERE event_name = 'mcp_community_text_send_confirmed'")->fetchColumn(),
            'Mensagem de teste'
        ), 'Auditoria armazenou conteúdo da mensagem.');
        $check(
            $tools->sendStatus(10, $prepared['approval_id']) === $sent && count($calls) === 1,
            'Consulta de status repetiu mensagem.'
        );
        $check($tools->send(10, 300, 500, 100, 'test-a', 'Mensagem de teste', $prepared['approval_id']) === $sent
            && count($calls) === 1, 'Repetição enviou novamente.');
        $reconnected = new McpCommunityTextSendTools(
            new McpTokenContext(1, $grant, $repo, [McpScopes::SEND_COMMUNITY_TEXT]),
            static function (...$args): ?array {
                throw new RuntimeException('Reconexão enviou novamente.');
            }
        );
        $check(
            $reconnected->sendStatus(10, $prepared['approval_id']) === $sent
            && $reconnected->send(10, 300, 500, 100, 'test-a', 'Mensagem de teste', $prepared['approval_id']) === $sent,
            'Reconexão repetiu mensagem.'
        );
        $check($repo->revoke($grant, 1), 'Revogação falhou.');
        $denied(fn () => $tools->sendStatus(10, $prepared['approval_id']), 'Revogação não bloqueou consulta.');

        $revokedGrant = $repo->create(1, 'https://test.example/revoke-message', 'Revogado', [10], [McpScopes::SEND_COMMUNITY_TEXT]);
        $revokedCalls = 0;
        $revokedTools = new McpCommunityTextSendTools(
            new McpTokenContext(1, $revokedGrant, $repo, [McpScopes::SEND_COMMUNITY_TEXT]),
            static function (...$args) use (&$revokedCalls): ?array {
                $revokedCalls++;
                return null;
            }
        );
        $revoked = $revokedTools->prepare(10, 300, 500, 100, 'test-a', 'Revogada', 'message-revoked-0001');
        app(McpApprovals::class)->decide($revoked['approval_id'], 1, true);
        $revokedTools->send(10, 300, 500, 100, 'test-a', 'Revogada', $revoked['approval_id']);
        $repo->revoke($revokedGrant, 1);
        $denied(
            fn () => $revokedTools->send(10, 300, 500, 100, 'test-a', 'Revogada', $revoked['approval_id']),
            'Revogação antes da execução não bloqueou mensagem.'
        );
        $check(
            McpCommunityTextSendTools::processOne(
                $revoked['approval_id'],
                static function (...$args) use (&$revokedCalls): ?array {
                    $revokedCalls++;
                    return null;
                }
            )['status'] === 'rejected',
            'Worker não rejeitou operação após revogação.'
        );
        $check($revokedCalls === 0, 'Revogação produziu chamada externa.');

        $uncertainGrant = $repo->create(1, 'https://test.example/uncertain-message', 'Incerto', [10], [McpScopes::SEND_COMMUNITY_TEXT]);
        $uncertainCalls = 0;
        $uncertainRemote = null;
        $uncertainSend = static function (...$args) use (&$uncertainCalls): ?array {
            $uncertainCalls++;
            return null;
        };
        $uncertainStatus = static function (string $connectionId, string $operationId) use (&$uncertainRemote): ?array {
            return $uncertainRemote;
        };
        $uncertainTools = new McpCommunityTextSendTools(
            new McpTokenContext(1, $uncertainGrant, $repo, [McpScopes::SEND_COMMUNITY_TEXT]),
            $uncertainSend,
            $uncertainStatus,
            $connected
        );
        $uncertain = $uncertainTools->prepare(10, 300, 500, 100, 'test-a', 'Incerta', 'message-uncertain-0001');
        app(McpApprovals::class)->decide($uncertain['approval_id'], 1, true);
        $uncertainTools->send(10, 300, 500, 100, 'test-a', 'Incerta', $uncertain['approval_id']);
        $pending = McpCommunityTextSendTools::processOne($uncertain['approval_id'], $uncertainSend, $uncertainStatus, $connected);
        $check($pending['status'] === 'pending_confirmation' && $uncertainCalls === 1, 'Resultado incerto foi considerado enviado.');
        $uncertainTools->sendStatus(10, $uncertain['approval_id']);
        $uncertainTools->send(10, 300, 500, 100, 'test-a', 'Incerta', $uncertain['approval_id']);
        $check(
            McpCommunityTextSendTools::processOne($uncertain['approval_id'], $uncertainSend, $uncertainStatus, $connected)['status'] === 'pending_confirmation',
            'Worker não preservou resultado incerto.'
        );
        $check($uncertainCalls === 1, 'Consulta ou repetição refez envio incerto.');
        config(['grupizo.legacy_env.MCP_WRITE_COMMUNITY_TEXT_SEND_ENABLED' => '0']);
        $check(
            in_array($uncertain['approval_id'], McpCommunityTextSendTools::pending(20, true), true)
            && McpCommunityTextSendTools::processOne($uncertain['approval_id'], $uncertainSend, $uncertainStatus, $connected)['status'] === 'pending_confirmation'
            && $uncertainCalls === 1,
            'Flag desativada bloqueou reconciliação ou repetiu envio incerto.'
        );
        $uncertainRemote = ['status' => 'sent', 'messageId' => 'provider-uncertain'];
        $resolved = McpCommunityTextSendTools::processOne($uncertain['approval_id'], $uncertainSend, $uncertainStatus, $connected);
        $check($resolved['status'] === 'sent' && $resolved['provider_message_id'] === 'provider-uncertain'
            && $uncertainCalls === 1, 'GET não reconciliou resultado incerto.');
        config(['grupizo.legacy_env.MCP_WRITE_COMMUNITY_TEXT_SEND_ENABLED' => '1']);

        $failureGrant = $repo->create(1, 'https://test.example/failure-message', 'Falha', [10], [McpScopes::SEND_COMMUNITY_TEXT]);
        $failureCalls = 0;
        $failureSend = static function (...$args) use (&$failureCalls): ?array {
            $failureCalls++;
            return ['status' => 'sent', 'messageId' => 'provider-failure'];
        };
        $failureStatus = static fn (string $connectionId, string $operationId): ?array => ['status' => 'sent', 'messageId' => 'provider-failure'];
        $failureTools = new McpCommunityTextSendTools(
            new McpTokenContext(1, $failureGrant, $repo, [McpScopes::SEND_COMMUNITY_TEXT]),
            $failureSend,
            $failureStatus,
            $connected
        );
        $failure = $failureTools->prepare(10, 300, 500, 100, 'test-a', 'Persistência', 'message-failure-0001');
        app(McpApprovals::class)->decide($failure['approval_id'], 1, true);
        $failureTools->send(10, 300, 500, 100, 'test-a', 'Persistência', $failure['approval_id']);
        $this->failingTrigger('fail_message_audit', 'INSERT', 'security_audit_log', "NEW.event_name = 'mcp_community_text_send_confirmed'", 'audit unavailable');
        try {
            McpCommunityTextSendTools::processOne($failure['approval_id'], $failureSend, $failureStatus, $connected);
            throw new RuntimeException('Falha de persistência não interrompeu a resposta.');
        } catch (PDOException) {
            $check($failureCalls === 1, 'Falha de persistência repetiu envio.');
        } finally {
            $this->dropFailingTrigger('fail_message_audit', 'security_audit_log');
        }
        $recovered = $failureTools->sendStatus(10, $failure['approval_id']);
        $check(
            $recovered['status'] === 'sent' && $failureCalls === 1,
            'GET não recuperou confirmação após falha de persistência.'
        );
        config(['grupizo.legacy_env.MCP_WRITE_COMMUNITY_TEXT_SEND_ENABLED' => '0']);
        $denied(fn () => $failureTools->sendStatus(10, $failure['approval_id']), 'Flag desativada manteve acesso ao envio.');

        // Original: MCP: mensagem de texto com aprovação, isolamento, idempotência, reconexão, revogação e reconciliação OK

        // As conferências acima lançam exceção se o comportamento do original não se mantiver.
        $this->addToAssertionCount(1);
    }
}
