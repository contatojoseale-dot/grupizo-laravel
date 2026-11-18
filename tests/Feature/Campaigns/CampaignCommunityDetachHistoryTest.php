<?php

declare(strict_types=1);

namespace Tests\Feature\Campaigns;

use App\Domain\Campaigns\CampaignRepository;
use App\Domain\Campaigns\Support\CampaignDb;
use LogicException;
use RuntimeException;
use Tests\Support\CampaignFixtures;
use Tests\Support\TruncatesDatabase;
use Tests\TestCase;

/**
 * Porte de tests/campaign_community_detach_history_smoke.php do original.
 */
final class CampaignCommunityDetachHistoryTest extends TestCase
{
    use CampaignFixtures;
    use TruncatesDatabase;

    public function testOriginalScenario(): void
    {

        $pdo = CampaignDb::connection();
        $pdo->exec("INSERT INTO users (id,email,password_hash,email_verified_at) VALUES (1,'owner@example.test','x',CURRENT_TIMESTAMP),(2,'other@example.test','x',CURRENT_TIMESTAMP)");
        $pdo->exec("INSERT INTO clients (id,user_id,name) VALUES (10,1,'Cliente permitido'),(20,2,'Cliente alheio')");
        $this->legacyOrganizations();
        $pdo->exec("INSERT INTO whatsapp_accounts (id,client_id,connection_id,display_name,phone_number,connection_status) VALUES (100,10,'allowed','Número','5511999999999','connected')");
        $pdo->exec("INSERT INTO campaigns (id,client_id,whatsapp_account_id,name,message_text,status,structure_type,community_jid,community_name) VALUES (300,10,100,'Original','Mensagem','active','community',NULL,'Original'),(301,10,100,'Nova','Mensagem','active','community','120000000099@g.us','Nova')");
        $pdo->exec("INSERT INTO campaign_community_instances (id,campaign_id,community_jid,community_sequence,community_name,status) VALUES (400,300,'120000000001@g.us',1,'Original','active')");
        $pdo->exec("INSERT INTO campaign_broadcasts (id,campaign_id,whatsapp_account_id,message_text,delivery_mode,status) VALUES (500,300,100,'Mensagem','now','completed')");
        $pdo->exec("INSERT INTO campaign_broadcast_targets (id,broadcast_id,community_instance_id,community_jid,status) VALUES (600,500,400,'120000000001@g.us','sent')");
        $pdo->exec("INSERT INTO campaign_contact_monitors (campaign_id,community_instance_id) VALUES (300,400)");
        $pdo->exec("INSERT INTO campaign_community_member_events (campaign_id,community_instance_id,community_jid,group_jid,participant_hash,event_type,event_key,occurred_at) VALUES (300,400,'120000000001@g.us','120000000001@g.us','hash','remove','event-1',CURRENT_TIMESTAMP)");

        self::assertTrue(!app(CampaignRepository::class)->removeCommunityFromCampaign(400, 300, 2), 'Outro usuário não pode desvincular.');
        self::assertTrue(app(CampaignRepository::class)->removeCommunityFromCampaign(400, 300, 1), 'O proprietário deve conseguir desvincular.');
        $row = $pdo->query('SELECT status, community_jid, detached_community_jid, detached_at FROM campaign_community_instances WHERE id = 400')->fetch();
        self::assertTrue($row['status'] === 'detached' && $row['community_jid'] === null && $row['detached_community_jid'] === '120000000001@g.us' && $row['detached_at'] !== null, 'Identidade e estado históricos devem permanecer.');
        self::assertTrue((int) $pdo->query('SELECT COUNT(*) FROM campaign_broadcast_targets WHERE community_instance_id = 400')->fetchColumn() === 1, 'Destinos de disparos históricos não podem ser excluídos.');
        self::assertTrue((int) $pdo->query('SELECT COUNT(*) FROM campaign_community_member_events WHERE community_instance_id = 400')->fetchColumn() === 1, 'Eventos históricos não podem ser excluídos.');
        self::assertTrue((int) $pdo->query('SELECT COUNT(*) FROM campaign_contact_monitors WHERE community_instance_id = 400')->fetchColumn() === 0, 'Monitor ativo deve parar.');
        self::assertTrue(app(CampaignRepository::class)->communityInstanceForUser(400, 300, 1) === false, 'Comunidade desvinculada não pode aparecer para edição.');
        self::assertTrue(app(CampaignRepository::class)->communityInstancesForUser(300, 1) === [], 'Comunidade desvinculada não pode aparecer na lista ativa.');
        self::assertTrue(!app(CampaignRepository::class)->removeCommunityFromCampaign(400, 300, 1), 'Desvinculação repetida não altera o histórico.');
        try {
            app(CampaignRepository::class)->createBroadcast(
                300,
                1,
                'Mensagem',
                null,
                'now',
                'sending',
                null,
                [['id' => 400, 'community_jid' => '120000000001@g.us', 'community_name' => 'Original', 'community_sequence' => 1]]
            );
            throw new RuntimeException('Um destino desvinculado foi aceito após a seleção.');
        } catch (LogicException) {
            // A seleção antiga deve ser revalidada sob o mesmo bloqueio da campanha.
        }
        $reserved = app(CampaignRepository::class)->reserveExistingCommunity(301, 1, '120000000001@g.us');
        self::assertTrue($reserved['community_id'] === '120000000001@g.us' && $reserved['sequence'] === 2, 'Fluxo real de importação deve aceitar a comunidade desvinculada.');
        self::assertTrue((int) $pdo->query('SELECT COUNT(*) FROM campaign_community_instances')->fetchColumn() === 2, 'Reimportação deve preservar a associação anterior.');

        $pdo->exec("INSERT INTO campaign_community_instances (id,campaign_id,community_jid,community_sequence,community_name,status) VALUES (402,300,'120000000002@g.us',2,'Pendente','active')");
        $pdo->exec("INSERT INTO campaign_broadcasts (id,campaign_id,whatsapp_account_id,message_text,delivery_mode,status) VALUES (501,300,100,'Pendente','scheduled','scheduled')");
        $pdo->exec("INSERT INTO campaign_broadcast_targets (id,broadcast_id,community_instance_id,community_jid,status) VALUES (601,501,402,'120000000002@g.us','scheduled')");
        self::assertTrue(!app(CampaignRepository::class)->removeCommunityFromCampaign(402, 300, 1), 'Disparo pendente deve impedir desvinculação.');
        self::assertTrue((string) $pdo->query('SELECT status FROM campaign_community_instances WHERE id = 402')->fetchColumn() === 'active', 'Falha deve manter associação ativa.');
        $pdo->exec("UPDATE campaigns SET community_jid = '120000000002@g.us' WHERE id = 300");
        $pdo->exec("UPDATE campaign_broadcasts SET status = 'completed' WHERE id = 501");
        self::assertTrue(!app(CampaignRepository::class)->removeCommunityFromCampaign(402, 300, 1), 'Comunidade principal exige fluxo próprio de reatribuição.');
        $pdo->exec("INSERT INTO campaign_community_instances (id,campaign_id,community_jid,community_sequence,community_name,status) VALUES (403,300,'120000000003@g.us',3,'Substituta','active')");
        self::assertTrue(!app(CampaignRepository::class)->removeCommunityFromCampaign(402, 300, 1, 401), 'Substituta de outra campanha deve ser recusada.');
        $pdo->exec("INSERT INTO campaign_group_instances (id,campaign_id,group_jid,group_sequence,status) VALUES (700,300,'120000000004@g.us',1,'active')");
        self::assertTrue(!app(CampaignRepository::class)->removeCommunityFromCampaign(402, 300, 1, 403), 'Grupos sem referência ao pai impedem a troca da Comunidade principal.');
        $pdo->exec('DELETE FROM campaign_group_instances WHERE id = 700');
        $pdo->exec("INSERT INTO campaign_community_model_updates (id,campaign_id,model_name,model_description,status) VALUES (800,300,'Modelo','Descrição','scheduled')");
        self::assertTrue(!app(CampaignRepository::class)->removeCommunityFromCampaign(402, 300, 1, 403), 'Atualização pendente do modelo impede a troca da Comunidade principal.');
        $pdo->exec("UPDATE campaign_community_model_updates SET status = 'completed' WHERE id = 800");
        self::assertTrue(app(CampaignRepository::class)->removeCommunityFromCampaign(402, 300, 1, 403), 'Substituição principal segura deve ser possível.');
        self::assertTrue((string) $pdo->query('SELECT community_jid FROM campaigns WHERE id = 300')->fetchColumn() === '120000000003@g.us', 'Campanha deve apontar para a nova Comunidade principal.');
        self::assertTrue((string) $pdo->query('SELECT detached_community_jid FROM campaign_community_instances WHERE id = 402')->fetchColumn() === '120000000002@g.us', 'A Comunidade principal anterior deve preservar sua identidade histórica.');
        self::assertTrue((int) $pdo->query('SELECT COUNT(*) FROM campaign_broadcast_targets WHERE community_instance_id = 402')->fetchColumn() === 1, 'Troca da principal não pode excluir destinos históricos.');

        // Original: Comunidades: desvinculação preserva histórico, isolamento, reimportação e bloqueio de envio pendente OK
    }
}
