<?php

declare(strict_types=1);

namespace Tests\Feature\Mcp;

use App\Domain\Mcp\McpAuthorizationRepository;
use App\Domain\Mcp\McpGroupTools;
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
 * Porte de tests/mcp_group_sync_smoke.php do original.
 */
final class McpGroupSyncTest extends TestCase
{
    use CampaignFixtures;
    use TruncatesDatabase;

    public function testOriginalScenario(): void
    {
        config(['grupizo.legacy_env.MCP_WRITE_GROUP_SYNC_ENABLED' => '1']);


        $pdo = LegacyDb::connection();
        $pdo->exec("INSERT INTO users (id,email,password_hash,email_verified_at) VALUES (1,'owner@example.test','x',CURRENT_TIMESTAMP)");
        $pdo->exec("INSERT INTO clients (id,user_id,name) VALUES (10,1,'Permitido'),(20,1,'Restrito')");
        $this->legacyOrganizations();
        $pdo->exec("INSERT INTO whatsapp_accounts (id,client_id,connection_id,display_name,phone_number,connection_status) VALUES (100,10,'test-a','A','5511999999999','connected'),(200,20,'test-b','B','5511888888888','connected')");
        $pdo->exec("INSERT INTO whatsapp_group_catalog (whatsapp_account_id,group_jid,entity_type,group_name,availability_status) VALUES (100,'10000000@g.us','group','Antigo','active')");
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
        $readGrant = $repo->create(1, 'https://test.example/read', 'Leitura', [10], [McpScopes::READ_GROUPS]);
        $read = new McpGroupTools(
            new McpTokenContext(1, $readGrant, $repo, [McpScopes::READ_GROUPS]),
            static fn (string $id): ?array => ['status' => 'connected'],
            static fn (string $id): ?array => ['groups' => [], 'communities' => []]
        );
        $denied(fn () => $read->sync(10, 100), 'Concessão de leitura sincronizou catálogo.');
        $grant = $repo->create(1, 'https://test.example/sync', 'Sync', [10], [McpScopes::SYNC_GROUPS]);
        $stale = false;
        $online = true;
        $malformed = false;
        $tools = new McpGroupTools(
            new McpTokenContext(1, $grant, $repo, [McpScopes::SYNC_GROUPS]),
            static function (string $id) use (&$online): ?array {
                return ['status' => $online ? 'connected' : 'disconnected'];
            },
            static function (string $id) use (&$stale, &$malformed): ?array {
                return ['groups' => [['groupId' => $malformed ? 'bad-id' : '20000000@g.us', 'name' => 'Novo', 'memberCount' => 3]],
                    'communities' => [['communityId' => '30000000@g.us', 'name' => 'Comunidade', 'memberCount' => 5]],
                    'operation' => ['stale' => $stale]];
            }
        );
        $server = \Mcp\Server::builder()->setServerInfo('Group Sync Test', '0.1.0')
            ->addTool([$tools, 'sync'], name: 'grupizo_group_sync')->build();
        $check($server instanceof \Mcp\Server, 'SDK rejeitou esquema da sincronização.');
        $denied(fn () => $tools->sync(20, 200), 'Cliente não consentido sincronizado.');
        $denied(fn () => $tools->sync(10, 200), 'Número de outro cliente sincronizado.');
        $stale = true;
        $denied(fn () => $tools->sync(10, 100), 'Catálogo obsoleto marcou grupos como ausentes.');
        $check($pdo->query("SELECT availability_status FROM whatsapp_group_catalog WHERE group_jid='10000000@g.us'")->fetchColumn() === 'active', 'Resposta obsoleta alterou catálogo.');
        $stale = false;
        $malformed = true;
        $denied(fn () => $tools->sync(10, 100), 'Entrada inválida marcou catálogo como ausente.');
        $check($pdo->query("SELECT availability_status FROM whatsapp_group_catalog WHERE group_jid='10000000@g.us'")->fetchColumn() === 'active', 'Entrada inválida alterou catálogo.');
        $malformed = false;
        $online = false;
        $denied(fn () => $tools->sync(10, 100), 'Número desconectado sincronizado.');
        $online = true;
        $result = $tools->sync(10, 100);
        $check($result['groups'] === 1 && $result['communities'] === 1 && $result['status'] === 'synchronized', 'Resultado de sincronização inválido.');
        $check(
            (int) $pdo->query("SELECT COUNT(*) FROM whatsapp_group_catalog WHERE whatsapp_account_id=100 AND availability_status='active'")->fetchColumn() === 2,
            'Catálogo real não foi atualizado.'
        );
        $check(
            $pdo->query("SELECT availability_status FROM whatsapp_group_catalog WHERE group_jid='10000000@g.us'")->fetchColumn() === 'stale',
            'Entrada antiga não foi marcada como indisponível.'
        );
        $check(
            (int) $pdo->query('SELECT COUNT(*) FROM campaign_community_instances')->fetchColumn() === 0,
            'Sincronização vinculou comunidade a campanha.'
        );
        $check(
            (int) $pdo->query("SELECT COUNT(*) FROM security_audit_log WHERE event_name='mcp_whatsapp_groups_synchronized'")->fetchColumn() === 1,
            'Auditoria da sincronização ausente.'
        );
        $this->failingTrigger('audit_unavailable', 'INSERT', 'security_audit_log', null, 'auditoria indisponível');
        try {
            $tools->sync(10, 100);
            throw new RuntimeException('Sincronização sem auditoria foi aceita.');
        } catch (PDOException) {
            $check(
                (int) $pdo->query("SELECT COUNT(*) FROM whatsapp_group_catalog WHERE whatsapp_account_id=100")->fetchColumn() === 3,
                'Falha de auditoria não reverteu catálogo.'
            );
        }
        $check($repo->revoke($grant, 1), 'Revogação falhou.');
        $denied(fn () => $tools->sync(10, 100), 'Revogação manteve sincronização.');
        config(['grupizo.legacy_env.MCP_WRITE_GROUP_SYNC_ENABLED' => '0']);
        $check(!in_array(McpScopes::SYNC_GROUPS, app(McpScopes::class)->available(), true), 'Flag não ocultou permissão.');
        // Original: MCP: catálogo de grupos e comunidades, isolamento, resposta obsoleta, auditoria e revogação OK

        // As conferências acima lançam exceção se o comportamento do original não se mantiver.
        $this->addToAssertionCount(1);
    }
}
