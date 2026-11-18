<?php

declare(strict_types=1);

namespace Tests\Feature\Campaigns;

use App\Domain\Campaigns\CampaignRepository;
use App\Domain\Campaigns\Support\CampaignDb;
use LogicException;
use PDO;
use RuntimeException;
use Tests\Support\CampaignFixtures;
use Tests\Support\TruncatesDatabase;
use Tests\TestCase;

/**
 * Porte de tests/campaign_broadcast_retry_smoke.php do original.
 */
final class CampaignBroadcastRetryTest extends TestCase
{
    use CampaignFixtures;
    use TruncatesDatabase;

    public function testOriginalScenario(): void
    {
        // Retry of a finished broadcast: only failed targets go back to the queue, the original job can no longer
        // overwrite them, and the retry job's outcome is merged with the Communities that had already received it.

        $pdo = CampaignDb::connection();
        $pdo->exec("INSERT INTO users (id,email,password_hash,email_verified_at) VALUES (1,'owner@example.test','x',CURRENT_TIMESTAMP)");
        $pdo->exec("INSERT INTO clients (id,user_id,name) VALUES (10,1,'Permitido')");
        $this->legacyOrganizations();
        $pdo->exec("INSERT INTO whatsapp_accounts (id,client_id,connection_id,display_name,phone_number,connection_status) VALUES (100,10,'test-a','A','5511999999999','connected')");
        $pdo->exec("INSERT INTO campaigns (id,client_id,whatsapp_account_id,name,message_text,status) VALUES (300,10,100,'Campanha','','active')");
        $pdo->exec("INSERT INTO campaign_community_instances (id,campaign_id,community_jid,community_sequence,community_name,status) VALUES (501,300,'11111111@g.us',1,'Um','active'),(502,300,'22222222@g.us',2,'Dois','active')");
        $pdo->exec("INSERT INTO campaign_broadcasts (id,campaign_id,whatsapp_account_id,message_text,delivery_mode,status,target_count) VALUES (700,300,100,'Teste','now','scheduled',2)");
        $pdo->exec("INSERT INTO campaign_broadcast_targets (broadcast_id,community_instance_id,community_jid,status) VALUES (700,501,'11111111@g.us','pending'),(700,502,'22222222@g.us','pending')");
        $check = static function (bool $condition, string $message): void {
            if (!$condition) {
                throw new RuntimeException($message);
            }
        };
        $status = static fn (): string => (string) $pdo->query('SELECT status FROM campaign_broadcasts WHERE id = 700')->fetchColumn();
        $targets = static fn (): array => $pdo->query('SELECT community_jid, status FROM campaign_broadcast_targets WHERE broadcast_id = 700 ORDER BY id')->fetchAll(PDO::FETCH_KEY_PAIR);

        $original = ['id' => '11111111-1111-4111-8111-111111111111', 'operationId' => 'campaign-broadcast-700', 'status' => 'partially_sent', 'attempts' => 1,
            'results' => [['communityId' => '11111111@g.us', 'destinationId' => '11111111@g.us', 'connectionId' => 'test-a', 'status' => 'confirmed', 'messageId' => 'MSGAAAAAAAA1'],
                ['communityId' => '22222222@g.us', 'connectionId' => 'test-a', 'status' => 'failed', 'error' => 'rate-overlimit']]];
        $check(app(CampaignRepository::class)->synchronizeBroadcastFromConnectorJob('test-a', $original), 'Original job not synchronized.');
        $check($status() === 'partially_sent', 'Original outcome not stored.');

        $broadcast = app(CampaignRepository::class)->broadcastDetailForUser(700, 300, 1);
        $check(is_array($broadcast) && count(app(CampaignRepository::class)->retryableBroadcastTargets($broadcast)) === 1, 'Only the failed target must be retryable.');
        $resend = app(CampaignRepository::class)->beginBroadcastRetry(700, 300, 1, 'campaign-broadcast-700-retry-1');
        $check($resend === ['22222222@g.us'], 'Retry must resend only the failed Community.');
        $check($targets() === ['11111111@g.us' => 'sent', '22222222@g.us' => 'pending'], 'Delivered target must stay sent.');
        $check($status() === 'sending', 'Retry must mark the broadcast as sending.');
        try {
            app(CampaignRepository::class)->beginBroadcastRetry(700, 300, 1, 'campaign-broadcast-700-retry-2');
            $check(false, 'A running retry was retried again.');
        } catch (LogicException) {
        }

        // A late re-sync of the original job must not put the resent Community back to failed.
        $check(!app(CampaignRepository::class)->synchronizeBroadcastFromConnectorJob('test-a', $original), 'Original job overwrote the retry.');
        $check($targets()['22222222@g.us'] === 'pending', 'Original job changed a resent target.');

        $retry = ['id' => '22222222-2222-4222-8222-222222222222', 'operationId' => 'campaign-broadcast-700-retry-1', 'status' => 'completed', 'attempts' => 1,
            'results' => [['communityId' => '22222222@g.us', 'destinationId' => '22222222@g.us', 'connectionId' => 'test-a', 'status' => 'confirmed', 'messageId' => 'MSGBBBBBBBB2']]];
        $check(app(CampaignRepository::class)->synchronizeBroadcastFromConnectorJob('test-a', $retry), 'Retry job not matched before its id was recorded.');
        $check($targets() === ['11111111@g.us' => 'sent', '22222222@g.us' => 'sent'], 'Retry did not deliver the failed Community.');
        $check($status() === 'completed', 'Overall status must count every target.');

        // A retry that fails again keeps the history partially sent, not failed.
        $pdo->exec("UPDATE campaign_broadcast_targets SET status = 'failed' WHERE community_jid = '22222222@g.us'");
        $pdo->exec("UPDATE campaign_broadcasts SET status = 'partially_sent' WHERE id = 700");
        app(CampaignRepository::class)->beginBroadcastRetry(700, 300, 1, 'campaign-broadcast-700-retry-3');
        $again = ['id' => '33333333-3333-4333-8333-333333333333', 'operationId' => 'campaign-broadcast-700-retry-3', 'status' => 'failed', 'attempts' => 1,
            'results' => [['communityId' => '22222222@g.us', 'connectionId' => 'test-a', 'status' => 'failed', 'error' => 'rate-overlimit']]];
        $check(app(CampaignRepository::class)->synchronizeBroadcastFromConnectorJob('test-a', $again), 'Second retry not matched.');
        $check($status() === 'partially_sent', 'A failed retry must keep the broadcast partially sent.');

        // Original: Campanha: reenvio só das comunidades com falha, isolamento do job original e status consolidado OK

        // As conferências acima lançam RuntimeException se o comportamento do original não se mantiver.
        $this->addToAssertionCount(1);
    }
}
