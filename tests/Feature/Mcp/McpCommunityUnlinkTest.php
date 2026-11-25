<?php

declare(strict_types=1);

namespace Tests\Feature\Mcp;

use App\Domain\Mcp\McpApprovals;
use App\Domain\Mcp\McpAuthorizationRepository;
use App\Domain\Mcp\McpCommunityTools;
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
 * Porte de tests/mcp_community_unlink_smoke.php do original.
 */
final class McpCommunityUnlinkTest extends TestCase
{
    use CampaignFixtures;
    use TruncatesDatabase;

    public function testOriginalScenario(): void
    {
        config(['grupizo.legacy_env.MCP_WRITE_COMMUNITY_UNLINK_ENABLED' => '1']);
        config(['grupizo.legacy_env.MCP_WRITE_APPROVALS_ENABLED' => '1']);


        $pdo = LegacyDb::connection();
        $pdo->exec("INSERT INTO users (id,email,password_hash,email_verified_at) VALUES (1,'owner@example.test','x',CURRENT_TIMESTAMP)");
        $pdo->exec("INSERT INTO clients (id,user_id,name) VALUES (10,1,'Permitido'),(20,1,'Não consentido')");
        $this->legacyOrganizations();
        $pdo->exec("INSERT INTO whatsapp_accounts (id,client_id,connection_id,display_name,phone_number,connection_status) VALUES (100,10,'allowed','A','5511999999999','connected'),(200,20,'other','B','5511888888888','connected')");
        $pdo->exec("INSERT INTO campaigns (id,client_id,whatsapp_account_id,name,message_text,status,structure_type,community_jid) VALUES (300,10,100,'Permitida','','active','community','primary@g.us'),(400,20,200,'Não consentida','','active','community','other-primary@g.us')");
        $pdo->exec("INSERT INTO campaign_community_instances (id,campaign_id,community_jid,community_sequence,community_name,status) VALUES (500,300,'primary@g.us',1,'Principal','active'),(501,300,'secondary@g.us',2,'Secundária','active'),(502,300,'another@g.us',3,'Outra','active'),(600,400,'other-primary@g.us',1,'Principal alheia','active'),(601,400,'other-secondary@g.us',2,'Alheia','active')");
        $pdo->exec('INSERT INTO campaign_contact_monitors (campaign_id,community_instance_id) VALUES (300,501)');
        $pdo->exec("INSERT INTO campaign_community_member_events (campaign_id,community_instance_id,community_jid,group_jid,participant_hash,event_type,event_key,occurred_at) VALUES (300,501,'secondary@g.us','secondary@g.us','hash','remove','test-event',CURRENT_TIMESTAMP)");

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
        $oldGrant = $repo->create(1, 'https://test.example/read', 'Leitura', [10], [McpScopes::READ_GROUPS]);
        $oldTools = new McpCommunityTools(new McpTokenContext(1, $oldGrant, $repo, [McpScopes::READ_GROUPS]));
        $denied(fn () => $oldTools->unlinkPrepare(10, 300, 501, 'old-unlink-0001'), 'Concessão antiga preparou desvinculação.');
        $grant = $repo->create(1, 'https://test.example/unlink', 'Desvincular', [10], [McpScopes::UNLINK_COMMUNITIES]);
        $tools = new McpCommunityTools(new McpTokenContext(1, $grant, $repo, [McpScopes::UNLINK_COMMUNITIES]));
        $server = \Mcp\Server::builder()->setServerInfo('Community Test', '0.1.0')
            ->addTool([$tools, 'unlinkPrepare'], name: 'grupizo_campaign_community_unlink_prepare')
            ->addTool([$tools, 'unlink'], name: 'grupizo_campaign_community_unlink')->build();
        $check($server instanceof \Mcp\Server, 'SDK rejeitou esquema de desvinculação.');
        $denied(fn () => $tools->unlinkPrepare(20, 400, 601, 'cross-unlink-0001'), 'Cliente não consentido foi aceito.');
        $denied(fn () => $tools->unlinkPrepare(10, 300, 500, 'primary-unlink-0001'), 'Comunidade principal foi aceita.');
        $prepared = $tools->unlinkPrepare(10, 300, 501, 'community-unlink-0001');
        $check($prepared['expected_state']['community_jid'] === 'secondary@g.us'
            && $pdo->query('SELECT status FROM campaign_community_instances WHERE id = 501')->fetchColumn() === 'active', 'Preparação alterou associação.');
        $check($tools->unlinkPrepare(10, 300, 501, 'community-unlink-0001') === $prepared, 'Preparação repetida não foi idempotente.');
        $denied(fn () => $tools->unlink(10, 300, 501, $prepared['expected_state'], $prepared['approval_id']), 'Execução sem aprovação foi aceita.');
        app(McpApprovals::class)->decide($prepared['approval_id'], 1, true);
        $tampered = $prepared['expected_state'];
        $tampered['community_jid'] = 'tampered@g.us';
        $denied(fn () => $tools->unlink(10, 300, 501, $tampered, $prepared['approval_id']), 'Parâmetros divergentes foram aceitos.');
        $pdo->exec("UPDATE campaign_community_instances SET community_name = 'Alterada' WHERE id = 501");
        $denied(fn () => $tools->unlink(10, 300, 501, $prepared['expected_state'], $prepared['approval_id']), 'Edição concorrente foi ignorada.');
        $pdo->exec("UPDATE campaign_community_instances SET community_name = 'Secundária' WHERE id = 501");
        $pdo->exec("INSERT INTO campaign_broadcasts (id,campaign_id,whatsapp_account_id,message_text,delivery_mode,status) VALUES (700,300,100,'Pendente','scheduled','scheduled')");
        $pdo->exec("INSERT INTO campaign_broadcast_targets (id,broadcast_id,community_instance_id,community_jid,status) VALUES (701,700,501,'secondary@g.us','scheduled')");
        $denied(fn () => $tools->unlink(10, 300, 501, $prepared['expected_state'], $prepared['approval_id']), 'Envio pendente não bloqueou desvinculação.');
        $pdo->exec("UPDATE campaign_broadcasts SET status = 'completed' WHERE id = 700");
        $reorderedState = ['primary_jid' => $prepared['expected_state']['primary_jid'],
            'status' => $prepared['expected_state']['status'], 'community_name' => $prepared['expected_state']['community_name'],
            'community_jid' => $prepared['expected_state']['community_jid']];
        $result = $tools->unlink(10, 300, 501, $reorderedState, $prepared['approval_id']);
        $row = $pdo->query('SELECT status, community_jid, detached_community_jid FROM campaign_community_instances WHERE id = 501')->fetch();
        $check($result['status'] === 'unlinked' && $result['whatsapp_community_deleted'] === false
            && $row['status'] === 'detached' && $row['community_jid'] === null && $row['detached_community_jid'] === 'secondary@g.us', 'Desvinculação não preservou identidade histórica.');
        $check(
            (int) $pdo->query('SELECT COUNT(*) FROM campaign_contact_monitors WHERE community_instance_id = 501')->fetchColumn() === 0
            && (int) $pdo->query('SELECT COUNT(*) FROM campaign_community_member_events WHERE community_instance_id = 501')->fetchColumn() === 1
            && (int) $pdo->query('SELECT COUNT(*) FROM campaign_broadcast_targets WHERE community_instance_id = 501')->fetchColumn() === 1,
            'Desvinculação não preservou histórico ou não parou o monitor.'
        );
        $check((int) $pdo->query("SELECT COUNT(*) FROM security_audit_log WHERE event_name = 'mcp_campaign_community_unlinked'")->fetchColumn() === 1, 'Desvinculação não foi auditada.');
        $denied(fn () => $tools->unlink(10, 300, 501, $prepared['expected_state'], $prepared['approval_id']), 'Aprovação foi reutilizada.');
        $noAudit = $tools->unlinkPrepare(10, 300, 502, 'unlink-no-audit-0001');
        app(McpApprovals::class)->decide($noAudit['approval_id'], 1, true);
        $this->failingTrigger('audit_unavailable', 'INSERT', 'security_audit_log', null, 'auditoria indisponível');
        try {
            $tools->unlink(10, 300, 502, $noAudit['expected_state'], $noAudit['approval_id']);
            throw new RuntimeException('Desvinculação sem auditoria foi aceita.');
        } catch (PDOException) {
            $check($pdo->query('SELECT status FROM campaign_community_instances WHERE id = 502')->fetchColumn() === 'active', 'Falha de auditoria não desfez desvinculação.');
            $check($pdo->query("SELECT status FROM mcp_operation_approvals WHERE id = '" . $noAudit['approval_id'] . "'")->fetchColumn() === 'approved', 'Falha consumiu aprovação.');
        }
        $check($repo->revoke($grant, 1), 'Revogação falhou.');
        $denied(fn () => $tools->unlink(10, 300, 502, $noAudit['expected_state'], $noAudit['approval_id']), 'Concessão revogada desvinculou comunidade.');
        // Original: MCP: desvinculação sem exclusão no WhatsApp, aprovação, isolamento, concorrência, histórico, auditoria e revogação OK

        // As conferências acima lançam exceção se o comportamento do original não se mantiver.
        $this->addToAssertionCount(1);
    }
}
