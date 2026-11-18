<?php

declare(strict_types=1);

namespace Tests\Feature\Campaigns;

use App\Domain\Campaigns\CampaignRepository;
use App\Domain\Campaigns\Support\CampaignDb;
use RuntimeException;
use Tests\Support\CampaignFixtures;
use Tests\Support\TruncatesDatabase;
use Tests\TestCase;

/**
 * Porte de tests/campaign_broadcast_operation_reconciliation_smoke.php do original.
 */
final class CampaignBroadcastReconciliationTest extends TestCase
{
    use CampaignFixtures;
    use TruncatesDatabase;

    public function testOriginalScenario(): void
    {
        $pdo = CampaignDb::connection();
        $pdo->exec("INSERT INTO users (id,email,password_hash,email_verified_at) VALUES (1,'owner@example.test','x',CURRENT_TIMESTAMP)");
        $pdo->exec("INSERT INTO clients (id,user_id,name) VALUES (10,1,'Permitido'),(20,1,'Outro')");
        $this->legacyOrganizations();
        $pdo->exec("INSERT INTO whatsapp_accounts (id,client_id,connection_id,display_name,phone_number,connection_status) VALUES (100,10,'test-a','A','5511999999999','connected'),(200,20,'test-b','B','5511888888888','connected')");
        $pdo->exec("INSERT INTO campaigns (id,client_id,whatsapp_account_id,name,message_text,status) VALUES (300,10,100,'Permitida','','active'),(400,20,200,'Outra','','active')");
        $pdo->exec("INSERT INTO campaign_community_instances (id,campaign_id,community_jid,community_sequence,community_name,status) VALUES (500,300,'12345678@g.us',1,'Comunidade','active'),(600,400,'87654321@g.us',1,'Outra','active')");
        $pdo->exec("INSERT INTO campaign_broadcasts (id,campaign_id,whatsapp_account_id,message_text,delivery_mode,status,target_count) VALUES (700,300,100,'Teste','now','scheduled',1),(800,400,200,'Outro','now','scheduled',1)");
        $pdo->exec("INSERT INTO campaign_broadcast_targets (broadcast_id,community_instance_id,community_jid,status) VALUES (700,500,'12345678@g.us','pending'),(800,600,'87654321@g.us','pending')");
        $check = static function (bool $condition, string $message): void {
            if (!$condition) {
                throw new RuntimeException($message);
            }
        };
        $jobId = '11111111-1111-4111-8111-111111111111';
        $job = ['id' => $jobId, 'operationId' => 'campaign-broadcast-700', 'status' => 'completed', 'attempts' => 1,
            'results' => [['communityId' => '12345678@g.us', 'destinationId' => '12345678@g.us',
                'connectionId' => 'test-a', 'status' => 'confirmed', 'messageId' => 'provider-message-1']]];
        $check(!app(CampaignRepository::class)->synchronizeBroadcastFromConnectorJob('test-b', $job), 'Callback de outro número alterou campanha.');
        $check(app(CampaignRepository::class)->synchronizeBroadcastFromConnectorJob('test-a', $job), 'Callback não reconciliou resposta HTTP perdida.');
        $row = $pdo->query('SELECT connector_job_id,status FROM campaign_broadcasts WHERE id = 700')->fetch();
        $check($row['connector_job_id'] === $jobId && $row['status'] === 'completed', 'Job ou estado não foi preservado.');
        $check(app(CampaignRepository::class)->markBroadcastScheduled(700, 300, 1, $jobId), 'Resposta atrasada não foi aceita.');
        $check($pdo->query('SELECT status FROM campaign_broadcasts WHERE id = 700')->fetchColumn() === 'completed', 'Resposta atrasada rebaixou estado terminal.');
        $check($pdo->query('SELECT provider_message_id FROM campaign_broadcast_targets WHERE broadcast_id = 700')->fetchColumn() === 'provider-message-1', 'ID do provedor não foi registrado.');
        $check(!app(CampaignRepository::class)->markBroadcastScheduled(700, 300, 1, '22222222-2222-4222-8222-222222222222'), 'Outro job sobrescreveu vínculo.');
        $check(app(CampaignRepository::class)->markBroadcastUnknown(800, 400, 1), 'Timeout não foi marcado como incerto.');
        $check($pdo->query('SELECT status FROM campaign_broadcasts WHERE id = 800')->fetchColumn() === 'unconfirmed', 'Estado incerto foi perdido.');
        // Original: Campanha: reconciliação por operação, isolamento, ID do provedor e resposta atrasada OK

        // As conferências acima lançam RuntimeException se o comportamento do original não se mantiver.
        $this->addToAssertionCount(1);
    }
}
