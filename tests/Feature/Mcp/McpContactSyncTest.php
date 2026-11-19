<?php

declare(strict_types=1);

namespace Tests\Feature\Mcp;

use App\Domain\Mcp\McpApprovals;
use App\Domain\Mcp\McpAuthorizationRepository;
use App\Domain\Mcp\McpContactSyncTools;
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
 * Porte de tests/mcp_contact_sync_smoke.php do original.
 */
final class McpContactSyncTest extends TestCase
{
    use CampaignFixtures;
    use TruncatesDatabase;

    public function testOriginalScenario(): void
    {
        config(['grupizo.legacy_env.MCP_WRITE_CONTACT_SYNC_ENABLED' => '1']);
        config(['grupizo.legacy_env.MCP_WRITE_APPROVALS_ENABLED' => '1']);


        $pdo = LegacyDb::connection();
        $pdo->exec("INSERT INTO users (id,email,password_hash,email_verified_at) VALUES (1,'owner@example.test','x',CURRENT_TIMESTAMP)");
        $pdo->exec("INSERT INTO clients (id,user_id,name) VALUES (10,1,'Permitido'),(20,1,'Não consentido')");
        $this->legacyOrganizations();
        $pdo->exec("INSERT INTO whatsapp_accounts (id,client_id,connection_id,display_name,phone_number,connection_status) VALUES (100,10,'test-a','A','5511999999999','connected'),(200,20,'test-b','B','5511888888888','connected')");
        $pdo->exec("INSERT INTO campaigns (id,client_id,whatsapp_account_id,name,message_text,status) VALUES (300,10,100,'Permitida','','draft'),(400,20,200,'Restrita','','draft')");
        $pdo->exec("INSERT INTO campaign_community_instances (id,campaign_id,community_jid,community_sequence,community_name,status) VALUES (301,300,'test-301@g.us',1,'Permitida','active'),(401,400,'test-401@g.us',1,'Restrita','active')");
        $pdo->exec("INSERT INTO contact_tags (id,client_id,name) VALUES (501,10,'VIP'),(502,20,'Restrita')");


        $check = static function (bool $ok, string $message): void {
            if (!$ok) {
                throw new RuntimeException($message);
            }
        };
        $denied = static function (callable $fn): void {
            try {
                $fn();
            } catch (DomainException|InvalidArgumentException|LogicException) {
                return;
            } throw new RuntimeException('Unauthorized sync accepted');
        };
        $repo = new McpAuthorizationRepository($pdo);
        $old = $repo->create(1, 'https://test.example/read', 'Read', [10], [McpScopes::READ_CONTACTS]);
        $oldTools = new McpContactSyncTools(new McpTokenContext(1, $old, $repo));
        $denied(fn () => $oldTools->prepare(10, 300, 501, 'sync-contacts-old-0001'));
        $grant = $repo->create(1, 'https://test.example/sync', 'Sync', [10], [McpScopes::SYNC_CAMPAIGN_CONTACTS]);
        $membersCalls = 0;
        $members = static function (string $connection, string $jid) use (&$membersCalls): array {
            $membersCalls++;
            return ['communityId' => $jid,'members' => [['phone' => '+5511999999999','name' => 'Ana']]];
        };
        $tools = new McpContactSyncTools(new McpTokenContext(1, $grant, $repo), $members);
        $denied(fn () => $tools->prepare(20, 400, 502, 'sync-contacts-cross-0001'));
        $denied(fn () => $tools->prepare(10, 300, 502, 'sync-contacts-tag-0001'));
        $prepared = $tools->prepare(10, 300, 501, 'sync-contacts-new-0001');
        $check($prepared['community_count'] === 1 && $membersCalls === 0, 'Prepare read remote members');
        $denied(fn () => $tools->execute(10, 300, 501, $prepared['snapshot'], $prepared['approval_id']));
        app(McpApprovals::class)->decide($prepared['approval_id'], 1, true);
        $denied(fn () => $tools->execute(10, 300, null, $prepared['snapshot'], $prepared['approval_id']));
        $queued = $tools->execute(10, 300, 501, $prepared['snapshot'], $prepared['approval_id']);
        $check($queued['status'] === 'queued' && $membersCalls === 0, 'Execute synchronized before worker');
        $check($tools->status(10, $prepared['approval_id'])['status'] === 'queued' && $membersCalls === 0, 'Status read WhatsApp');
        $wrongSource = static fn (string $connection, string $jid): array => ['communityId' => 'other@g.us','members' => [['phone' => '+5511999999999']]];
        $check(McpContactSyncTools::processOne($prepared['approval_id'], $wrongSource)['status'] === 'queued', 'Wrong Community source accepted');
        $parallel = $tools->prepare(10, 300, 501, 'sync-contacts-parallel-0001');
        app(McpApprovals::class)->decide($parallel['approval_id'], 1, true);
        try {
            $tools->execute(10, 300, 501, $parallel['snapshot'], $parallel['approval_id']);
            throw new RuntimeException('Concurrent operation accepted');
        } catch (PDOException) {
        }
        $this->failingTrigger('sync_audit_failure', 'INSERT', 'security_audit_log', "NEW.event_name='mcp_campaign_contacts_synchronized'", 'controlled audit fault');
        try {
            McpContactSyncTools::processOne($prepared['approval_id'], $members);
            throw new RuntimeException('Expected audit failure');
        } catch (PDOException) {
        }
        $check((int)$pdo->query('SELECT COUNT(*) FROM contacts')->fetchColumn() === 0, 'Audit failure did not rollback contacts');
        $check($tools->status(10, $prepared['approval_id'])['status'] === 'queued', 'Audit failure did not rollback intent');
        $this->dropFailingTrigger('sync_audit_failure', 'security_audit_log');
        $done = McpContactSyncTools::processOne($prepared['approval_id'], $members);
        $check($done['status'] === 'completed' && $done['result']['new'] === 1, 'Sync did not complete');
        $check($tools->status(10, $prepared['approval_id'])['status'] === 'completed' && $membersCalls === 2, 'Status repeated remote call');
        $check(McpContactSyncTools::processOne($prepared['approval_id'], $members)['status'] === 'completed' && $membersCalls === 2, 'Replay repeated sync');
        $check((int)$pdo->query('SELECT COUNT(*) FROM contacts WHERE client_id=10')->fetchColumn() === 1, 'Contact duplicated');
        $check((int)$pdo->query('SELECT COUNT(*) FROM contacts WHERE client_id=20')->fetchColumn() === 0, 'Cross-client contact changed');
        $next = $tools->prepare(10, 300, null, 'sync-contacts-revoke-0001');
        app(McpApprovals::class)->decide($next['approval_id'], 1, true);
        $tools->execute(10, 300, null, $next['snapshot'], $next['approval_id']);
        $check($repo->revoke($grant, 1), 'Revocation failed');
        $check(McpContactSyncTools::processOne($next['approval_id'], $members)['status'] === 'queued' && $membersCalls === 2, 'Revoked sync ran');
        $denied(fn () => $tools->status(10, $next['approval_id']));
        // Original: MCP contact sync: approval, worker, replay, rollback, isolation and revocation OK

        // As conferências acima lançam exceção se o comportamento do original não se mantiver.
        $this->addToAssertionCount(1);
    }
}
