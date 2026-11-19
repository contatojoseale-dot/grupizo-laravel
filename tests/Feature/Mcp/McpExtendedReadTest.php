<?php

declare(strict_types=1);

namespace Tests\Feature\Mcp;

use App\Domain\Mcp\McpAuthorizationRepository;
use App\Domain\Mcp\McpReadTools;
use App\Domain\Mcp\McpScopes;
use App\Domain\Mcp\McpTokenContext;
use App\Support\LegacyDb;
use DomainException;
use RuntimeException;
use Tests\Support\CampaignFixtures;
use Tests\Support\TruncatesDatabase;
use Tests\TestCase;

/**
 * Porte de tests/mcp_extended_read_smoke.php do original.
 */
final class McpExtendedReadTest extends TestCase
{
    use CampaignFixtures;
    use TruncatesDatabase;

    public function testOriginalScenario(): void
    {
        $pdo = LegacyDb::connection();
        $pdo->exec("INSERT INTO users (id,email,password_hash,email_verified_at) VALUES (1,'owner@example.test','x',CURRENT_TIMESTAMP)");
        $pdo->exec("INSERT INTO clients (id,user_id,name) VALUES (10,1,'Permitido'),(20,1,'Restrito')");
        $this->legacyOrganizations();
        $pdo->exec("INSERT INTO whatsapp_accounts (id,client_id,connection_id,display_name,phone_number,connection_status) VALUES (100,10,'test-a','A','5511999999999','connected'),(200,20,'test-b','B','5511888888888','connected')");
        $pdo->exec("INSERT INTO campaigns (id,client_id,whatsapp_account_id,name,message_text,status,structure_type) VALUES (300,10,100,'Permitida','X','active','community'),(400,20,200,'Restrita','X','active','community')");
        $pdo->exec("INSERT INTO campaign_community_instances (id,campaign_id,community_jid,community_sequence,community_name,status) VALUES (310,300,'120000000310@g.us',1,'Comunidade permitida','active')");
        $pdo->exec("INSERT INTO campaign_engagement_member_aggregates (campaign_id,community_instance_id,participant_identity,participant_phone,participant_name,engagement_score,engagement_classification,reaction_count) VALUES (300,310,'member-a','5511999990000','Pessoa A',75,'high',2)");
        // No esquema atual a tabela tem organization_id; cada link usa a organização do dono do cliente.
        $pdo->exec("INSERT INTO campaign_smart_links (id,campaign_id,client_id,hostname,slug,status,is_primary,organization_id) SELECT 1,300,10,'go.grupizo.com.br','permitida','active',true,(SELECT o.id FROM organizations o JOIN clients c ON c.user_id = o.owner_user_id WHERE c.id = 10) UNION ALL SELECT 2,400,20,'go.grupizo.com.br','restrita','active',true,(SELECT o.id FROM organizations o JOIN clients c ON c.user_id = o.owner_user_id WHERE c.id = 20)");
        $pdo->exec("INSERT INTO user_blacklist (id,user_id,phone,phone_normalized,name,reason) VALUES (1,1,'+55 11 98765-4321','5511987654321','Teste','Solicitação')");
        $pdo->exec("INSERT INTO campaign_broadcasts (id,campaign_id,message_text,delivery_mode,status,target_count,scheduled_for,poll_options_json) VALUES
            (500,300,'Agendada','scheduled','scheduled',1,'2026-09-24 15:00:00',NULL),
            (501,400,'Restrita','scheduled','scheduled',1,'2026-09-24 15:00:00',NULL),
            (502,300,'Rascunho','draft','draft',0,NULL,NULL),
            (503,300,'Qual opção?','now','completed',1,NULL,'[\"A\",\"B\"]')");
        $pdo->exec("INSERT INTO performance_reports (id,public_id,client_id,campaign_id,title,period_start,period_end,sections_json,status,created_by)
            VALUES (600,'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa',10,300,'Permitido','2026-09-01','2026-09-23','[]','completed',1),
                   (601,'bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb',20,400,'Restrito','2026-09-01','2026-09-23','[]','completed',1)");

        $check = static function (bool $condition, string $message): void {
            if (!$condition) {
                throw new RuntimeException($message);
            }
        };
        $denied = static function (callable $action, string $message): void {
            try {
                $action();
            } catch (DomainException $exception) {
                return;
            }
            throw new RuntimeException($message);
        };
        $repo = new McpAuthorizationRepository($pdo);
        $oldGrant = $repo->create(1, 'https://test.example/metadata', 'Teste antigo', [10], [McpScopes::READ_CAMPAIGNS]);
        $oldTools = new McpReadTools(new McpTokenContext(1, $oldGrant, $repo));
        $denied(fn () => $oldTools->blocklist(), 'Grant antigo recebeu blocklist:read.');
        $denied(fn () => $oldTools->schedules(10), 'Grant antigo recebeu schedules:read.');
        $grant = $repo->create(1, 'https://test.example/metadata', 'Teste', [10], [
            McpScopes::READ_CAMPAIGNS, McpScopes::READ_REPORTS, McpScopes::READ_BLOCKLIST, McpScopes::READ_SCHEDULES,
        ]);
        $tools = new McpReadTools(new McpTokenContext(1, $grant, $repo));
        $beforeRead = $pdo->query('SELECT updated_at FROM campaign_broadcasts WHERE id = 502')->fetchColumn();
        $check(($tools->campaignLink(10, 300)['link']['slug'] ?? '') === 'permitida', 'Link salvo incorreto.');
        $check(($tools->campaignLinks(10)['total'] ?? 0) === 1, 'Lista de links vazou outro cliente.');
        $denied(fn () => $tools->campaignLink(20, 400), 'Link de cliente não consentido acessível.');
        $reportLink = $tools->reportDownload(10, 300, 600);
        $check(str_contains((string) ($reportLink['authentication'] ?? ''), 'Bearer MCP OAuth'), 'Download não exige token MCP.');
        $check(str_contains((string) ($reportLink['download_url'] ?? ''), '/mcp-report-pdf.php?client=10&report=600'), 'URL de relatório ausente.');
        $denied(fn () => $tools->reportDownload(10, 300, 601), 'Relatório de outro cliente acessível.');
        $check(($tools->campaignReports(10, 300)['total'] ?? 0) === 1, 'Relatórios do cliente incorretos.');
        $denied(fn () => $tools->blocklist(), 'Concessão parcial leu a lista global da organização.');
        $fullBlocklistGrant = $repo->create(1, 'https://test.example/metadata-full', 'Teste Global', [10, 20], [McpScopes::READ_BLOCKLIST]);
        $fullBlocklistTools = new McpReadTools(new McpTokenContext(1, $fullBlocklistGrant, $repo));
        $check(($fullBlocklistTools->blocklistCheck('5511987654321')['blocked'] ?? false) === true, 'Bloqueio real não encontrado.');
        $check(($fullBlocklistTools->blocklistCheck('5511977777777')['blocked'] ?? true) === false, 'Bloqueio inexistente inventado.');
        $check(($fullBlocklistTools->blocklist(1)['total'] ?? 0) === 1, 'Total de bloqueios incorreto.');
        $check(($tools->schedules(10, null, 'scheduled', '2026-09-24', '2026-09-24')['total'] ?? 0) === 1, 'Filtro de agendamentos incorreto.');
        $check(($tools->schedules(10, null, 'failed')['total'] ?? -1) === 0, 'Status de agendamento incorreto.');
        $denied(fn () => $tools->schedule(10, 300, 'broadcast', 501), 'Agendamento de outra campanha acessível.');
        $check(($tools->drafts(10, 300, 'broadcast')['total'] ?? 0) === 1, 'Rascunho não listado.');
        $check(($tools->draft(10, 300, 'broadcast', 502)['content']['message_text'] ?? '') === 'Rascunho', 'Conteúdo do rascunho incorreto.');
        $check($pdo->query('SELECT updated_at FROM campaign_broadcasts WHERE id = 502')->fetchColumn() === $beforeRead, 'Leitura alterou o rascunho.');
        $pdo->exec("UPDATE campaign_broadcasts SET poll_options_json='[\"Sim\",\"Não\"]',poll_selectable_count=1 WHERE id=502");
        $pollDraft = $tools->draft(10, 300, 'broadcast', 502)['content'];
        $check(
            $pollDraft['content_type'] === 'poll' && $pollDraft['options'] === ['Sim', 'Não']
            && $pollDraft['selectable_count'] === 1 && $pollDraft['question'] === 'Rascunho',
            'Consulta omitiu o conteúdo completo da enquete.'
        );
        $check(
            !isset($pollDraft['image_path'], $pollDraft['audio_path'], $pollDraft['poll_options_json']),
            'Consulta expôs campos internos.'
        );
        $pdo->exec('UPDATE campaign_broadcasts SET poll_options_json=NULL,poll_selectable_count=NULL WHERE id=502');
        $check(($tools->polls(10, 300)['total'] ?? 0) === 1, 'Enquete não listada.');
        $check(($tools->pollResults(10, 300, 503)['response_count'] ?? -1) === 0, 'Enquete inventou votos.');
        $denied(fn () => $tools->pollResults(10, 400, 503), 'Enquete de outra campanha acessível.');
        $check(($tools->campaignEngagement(10, 300, 310)['summary']['average_score'] ?? 0) === 75.0, 'Engajamento divergiu do agregado da aplicação.');
        $denied(fn () => $tools->engagementContacts(10, 300), 'Contatos de engajamento sem contacts:read.');
        $denied(fn () => $tools->campaignEngagement(10, 300, 999), 'Comunidade alheia aceita.');
        $builder = \Mcp\Server::builder()->setServerInfo('Grupizo Test', '0.1.0');
        $readOnly = new \Mcp\Schema\ToolAnnotations(readOnlyHint: true, destructiveHint: false, openWorldHint: false);
        foreach (['campaignLink', 'campaignLinks', 'campaignReports', 'reportDownload', 'blocklist', 'blocklistEntry',
            'blocklistCheck', 'schedules', 'schedule', 'drafts', 'draft', 'polls', 'pollResults', 'campaignEngagement',
            'engagementContacts'] as $method) {
            $builder->addTool([$tools, $method], name: $method, description: 'Consulta de teste.', annotations: $readOnly);
        }
        $builder->build();
        $repo->revoke($grant, 1);
        $denied(fn () => $tools->blocklist(), 'Revogação não bloqueou a lista global.');
        // Original: MCP_EXTENDED_READ_SMOKE=PASS

        // As conferências acima lançam exceção se o comportamento do original não se mantiver.
        $this->addToAssertionCount(1);
    }
}
