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
use PDO;
use PDOException;
use RuntimeException;
use Tests\Support\CampaignFixtures;
use Tests\Support\TruncatesDatabase;
use Tests\TestCase;

/**
 * Porte de tests/mcp_contact_sync_batches_smoke.php do original.
 */
final class McpContactSyncBatchesTest extends TestCase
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

        // The original revoked operation is kept intact; the new campaign has 105 controlled sources.
        $pdo->exec("INSERT INTO campaigns (id,client_id,whatsapp_account_id,name,message_text,status) VALUES (500,10,100,'Batch test','','draft')");
        $insert = $pdo->prepare("INSERT INTO campaign_community_instances (id,campaign_id,community_jid,community_sequence,community_name,status) VALUES (?,500,?,?,?,'active')");
        for ($i = 1;$i <= 105;$i++) {
            $insert->execute([5000 + $i,'batch-'.$i.'@g.us',$i,'Batch '.$i]);
        }
        $batchGrant = $repo->create(1, 'https://test.example/batches', 'Batches', [10], [McpScopes::SYNC_CAMPAIGN_CONTACTS]);
        $calls = [];
        $read = static function (string $connection, string $jid) use (&$calls): array {
            $calls[] = $jid;
            $i = (int)substr($jid, 6);
            return ['communityId' => $jid,'members' => [
                ['phone' => '5511888800000','name' => 'Shared'],
                ['phone' => '55117777'.str_pad((string)$i, 5, '0', STR_PAD_LEFT),'name' => 'Unique']]];
        };
        $batchTools = new McpContactSyncTools(new McpTokenContext(1, $batchGrant, $repo), $read);
        $p = $batchTools->prepare(10, 500, 501, 'batch-sync-approved-0001');
        $check($p['community_count'] === 105 && $calls === [], 'Large preparation performed reads');
        app(McpApprovals::class)->decide($p['approval_id'], 1, true);
        $batchTools->execute(10, 500, 501, $p['snapshot'], $p['approval_id']);
        $this->failingTrigger('batch_audit_failure', 'INSERT', 'security_audit_log', "NEW.event_name='mcp_campaign_contacts_sync_batch'", 'controlled batch audit fault');
        try {
            McpContactSyncTools::processOne($p['approval_id'], $read);
            throw new RuntimeException('Missing audit fault');
        } catch (PDOException) {
        }
        $check((int)$pdo->query('SELECT COUNT(*) FROM mcp_contact_sync_batches')->fetchColumn() === 0, 'Failed batch committed checkpoint');
        $check((int)$pdo->query('SELECT COUNT(*) FROM contacts')->fetchColumn() === 1, 'Failed batch committed contacts');
        $check((int)$pdo->query('SELECT COUNT(*) FROM mcp_contact_sync_seen')->fetchColumn() === 0, 'Failed batch committed dedup ledger');
        $this->dropFailingTrigger('batch_audit_failure', 'security_audit_log');
        $calls = [];
        $step = McpContactSyncTools::processOne($p['approval_id'], $read);
        $check($step['status'] === 'queued' && $step['result']['completed_communities'] === 5 && count($calls) === 5, 'Worker exceeded bounded batch');
        $check($step['result']['new'] === 6, 'Cross-source duplicate counted twice');
        $check($pdo->query('SELECT last_sync_at FROM campaign_contact_settings WHERE campaign_id=500')->fetchColumn() === false, 'Partial sync marked entire campaign synchronized');
        $prior = $calls;
        $batchTools->status(10, $p['approval_id']);
        $batchTools->execute(10, 500, 501, $p['snapshot'], $p['approval_id']);
        $check($calls === $prior, 'Status or replay read remote data');
        $hashes = $pdo->query('SELECT identity_hash FROM mcp_contact_sync_seen')->fetchAll(PDO::FETCH_COLUMN);
        foreach ($hashes as $hash) {
            $check(preg_match('/^[a-f0-9]{64}$/D', $hash) === 1, 'Dedup ledger contains plaintext');
        }
        // Each invocation reconstructs the worker context from durable storage.
        for ($i = 0;$i < 25 && $step['status'] === 'queued';$i++) {
            $step = McpContactSyncTools::processOne($p['approval_id'], $read);
        }
        $check($step['status'] === 'completed', 'Batches did not finish');
        $check(is_string($pdo->query('SELECT last_sync_at FROM campaign_contact_settings WHERE campaign_id=500')->fetchColumn()), 'Completed campaign sync missing timestamp');
        $check($step['result']['new'] === 106 && $step['result']['updated'] === 0 && $step['result']['found'] === 210, 'Aggregated counters diverged');
        $check(count($calls) === 105 && count(array_unique($calls)) === 105, 'Restart repeated committed sources');
        $check((int)$pdo->query('SELECT COUNT(*) FROM mcp_contact_sync_batches')->fetchColumn() === 105, 'Checkpoint missing');
        $check((int)$pdo->query('SELECT COUNT(*) FROM mcp_contact_sync_seen')->fetchColumn() === 0, 'Finished identities were retained');
        McpContactSyncTools::processOne($p['approval_id'], $read);
        $check(count($calls) === 105, 'Completed replay performed reads');
        $stale = $batchTools->prepare(10, 500, null, 'batch-sync-stale-0001');
        app(McpApprovals::class)->decide($stale['approval_id'], 1, true);
        $batchTools->execute(10, 500, null, $stale['snapshot'], $stale['approval_id']);
        $staleRead = static fn (string $connection, string $jid): array => ['communityId' => $jid,'operation' => ['stale' => true],'members' => []];
        $staleState = McpContactSyncTools::processOne($stale['approval_id'], $staleRead);
        $check($staleState['status'] === 'queued' && $staleState['result'] === null, 'Stale payload persisted');
        $pdo->exec("UPDATE campaign_community_instances SET community_name='Changed' WHERE id=5001");
        $staleState = McpContactSyncTools::processOne($stale['approval_id'], $read);
        $check($staleState['status'] === 'rejected' && count($calls) === 105, 'Changed approved snapshot synchronized');
        $next = $batchTools->prepare(10, 500, null, 'batch-sync-revoke-0001');
        app(McpApprovals::class)->decide($next['approval_id'], 1, true);
        $batchTools->execute(10, 500, null, $next['snapshot'], $next['approval_id']);
        $partial = McpContactSyncTools::processOne($next['approval_id'], $read);
        $check($partial['result']['completed_communities'] === 5, 'Second run did not checkpoint');
        $before = count($calls);
        $repo->revoke($batchGrant, 1);
        $stopped = McpContactSyncTools::processOne($next['approval_id'], $read);
        $check(count($calls) === $before && $stopped['result']['completed_communities'] === 5, 'Revocation did not stop remaining batches');
        // Original: MCP large contact sync: bounded checkpoints, rollback, dedup, resume, status and revocation OK

        // As conferências acima lançam exceção se o comportamento do original não se mantiver.
        $this->addToAssertionCount(1);
    }
}
