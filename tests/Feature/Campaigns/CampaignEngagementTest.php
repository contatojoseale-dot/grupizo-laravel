<?php

declare(strict_types=1);

namespace Tests\Feature\Campaigns;

use App\Domain\Campaigns\CampaignEngagementRepository;
use App\Domain\Campaigns\Support\CampaignDb;
use Tests\Support\CampaignFixtures;
use Tests\Support\TruncatesDatabase;
use Tests\TestCase;

/**
 * Porte de tests/campaign_engagement_smoke.php do original.
 */
final class CampaignEngagementTest extends TestCase
{
    use CampaignFixtures;
    use TruncatesDatabase;

    public function testOriginalScenario(): void
    {


        try {
            $pdo = CampaignDb::connection();
            $pdo->exec("INSERT INTO users (id,email,password_hash,email_verified_at) VALUES (1,'owner@example.test','x',CURRENT_TIMESTAMP),(2,'other@example.test','x',CURRENT_TIMESTAMP)");
            $pdo->exec("INSERT INTO clients (id,user_id,name) VALUES (10,1,'Cliente A'),(20,2,'Cliente B')");
            $this->legacyOrganizations();
            $pdo->exec("INSERT INTO whatsapp_accounts (id,client_id,connection_id,display_name,phone_number,connection_status) VALUES (100,10,'conn-engagement','Principal','5516999990000','connected')");
            $pdo->exec("INSERT INTO campaigns (id,client_id,whatsapp_account_id,name,message_text,status,structure_type) VALUES (300,10,100,'Engajamento','Mensagem','active','community')");
            $pdo->exec("INSERT INTO campaign_community_instances (id,campaign_id,community_jid,community_sequence,community_name,status) VALUES (400,300,'120000000001@g.us',1,'Comunidade Alpha','active')");
            $pdo->exec("INSERT INTO campaign_broadcasts (id,campaign_id,message_text,delivery_mode,status,target_count) VALUES (500,300,'Mensagem','now','completed',1)");
            $pdo->exec("INSERT INTO campaign_broadcasts (id,campaign_id,message_text,poll_options_json,poll_selectable_count,delivery_mode,status,target_count) VALUES (501,300,'Enquete','[\"A\",\"B\"]',1,'now','completed',1)");
            $pdo->exec("INSERT INTO campaign_broadcast_targets (id,broadcast_id,whatsapp_account_id,community_instance_id,community_jid,destination_jid,status,provider_message_id) VALUES
                (600,500,100,400,'120000000001@g.us','120000000002@g.us','sent','message-1'),
                (601,501,100,400,'120000000001@g.us','120000000002@g.us','sent','message-2')");

            $participants = [
                ['jid' => '5516991234567@s.whatsapp.net', 'phone' => '5516991234567', 'name' => 'Alice'],
                ['jid' => '5516998765432@s.whatsapp.net', 'phone' => '5516998765432', 'name' => 'Bruno'],
            ];
            foreach (['message-1', 'message-2'] as $messageId) {
                self::assertTrue(app(CampaignEngagementRepository::class)->synchronizeEvent('conn-engagement', [
                    'type' => 'snapshot', 'messageId' => $messageId, 'destinationJid' => '120000000002@g.us',
                    'participants' => $participants, 'occurredAt' => gmdate(DATE_ATOM),
                ]), 'A fotografia de participantes não foi registrada.');
            }
            $alice = [$participants[0]];
            $bruno = [$participants[1]];
            self::assertTrue(app(CampaignEngagementRepository::class)->synchronizeEvent('conn-engagement', ['type' => 'read', 'messageId' => 'message-1', 'destinationJid' => '120000000002@g.us', 'participants' => $alice]), 'Leitura não registrada.');
            self::assertTrue(app(CampaignEngagementRepository::class)->synchronizeEvent('conn-engagement', ['type' => 'read', 'messageId' => 'message-1', 'destinationJid' => '120000000099@g.us', 'participants' => $alice]), 'A variação de JID do comprovante não foi resolvida pelo messageId único.');
            self::assertTrue(app(CampaignEngagementRepository::class)->synchronizeEvent('conn-engagement', ['type' => 'reaction', 'messageId' => 'message-1', 'destinationJid' => '120000000002@g.us', 'participants' => $alice, 'active' => true]), 'Reação não registrada.');
            foreach (['message-1', 'message-2'] as $messageId) {
                self::assertTrue(app(CampaignEngagementRepository::class)->synchronizeEvent('conn-engagement', ['type' => 'read', 'messageId' => $messageId, 'destinationJid' => '120000000002@g.us', 'participants' => $bruno]), 'Leitura de Bruno não registrada.');
            }
            app(CampaignEngagementRepository::class)->recordPollResponseForTarget(601, $participants[1]['jid'], $participants[1]['phone'], 'Bruno', true, gmdate('Y-m-d H:i:s'));
            // Callback repetido precisa ser idempotente.
            app(CampaignEngagementRepository::class)->recordPollResponseForTarget(601, $participants[1]['jid'], $participants[1]['phone'], 'Bruno', true, gmdate('Y-m-d H:i:s'));

            $result = app(CampaignEngagementRepository::class)->forUser(300, 1, null, null, 1, 25);
            self::assertTrue(is_array($result) && $result['total'] === 2, 'O total de participantes está incorreto.');
            $scores = array_column($result['items'], 'engagement_score', 'participant_name');
            $classifications = array_column($result['items'], 'engagement_classification', 'participant_name');
            self::assertTrue(abs((float) $scores['Alice'] - 50.0) < 0.01, 'A normalização de Alice está incorreta.');
            self::assertTrue(abs((float) $scores['Bruno'] - 75.0) < 0.01, 'A normalização de Bruno está incorreta.');
            self::assertTrue($classifications['Alice'] === 'medium' && $classifications['Bruno'] === 'high', 'Os limites centralizados de classificação estão incorretos.');
            self::assertTrue(abs((float) $result['summary']['average_score'] - 62.5) < 0.01, 'A média da Comunidade não usa a pontuação dos membros.');
            self::assertTrue($result['summary']['reaction_count'] === 1 && $result['summary']['poll_response_count'] === 1, 'Callbacks duplicaram interações.');
            $reactionOpportunities = array_column($result['items'], 'reaction_opportunities', 'participant_name');
            self::assertTrue($reactionOpportunities['Alice'] === 1 && $reactionOpportunities['Bruno'] === 1, 'A mensagem com reação não foi considerada para todos os participantes.');

            self::assertTrue(app(CampaignEngagementRepository::class)->synchronizeEvent('conn-engagement', ['type' => 'reaction', 'messageId' => 'message-1', 'destinationJid' => '120000000002@g.us', 'participants' => $alice, 'active' => false]), 'Remoção de reação não registrada.');
            $withoutReaction = app(CampaignEngagementRepository::class)->forUser(300, 1, null, null, 1, 25);
            $withoutReactionItems = array_column($withoutReaction['items'], null, 'participant_name');
            self::assertTrue($withoutReactionItems['Alice']['reaction_opportunities'] === 0 && $withoutReactionItems['Bruno']['reaction_opportunities'] === 0, 'Mensagem sem nenhuma reação continuou afetando o engajamento.');
            self::assertTrue(abs((float) $withoutReactionItems['Alice']['engagement_score'] - 33.33) < 0.01, 'A mensagem sem reação ainda penalizou Alice.');
            self::assertTrue(abs((float) $withoutReactionItems['Bruno']['engagement_score'] - 100.0) < 0.01, 'A mensagem sem reação ainda penalizou Bruno.');
            self::assertTrue(app(CampaignEngagementRepository::class)->synchronizeEvent('conn-engagement', ['type' => 'reaction', 'messageId' => 'message-1', 'destinationJid' => '120000000002@g.us', 'participants' => $alice, 'active' => true]), 'Restauração de reação não registrada.');
            self::assertTrue(app(CampaignEngagementRepository::class)->forUser(300, 2, null, null) === false, 'Outro cliente acessou o engajamento.');

            $pdo->exec("INSERT INTO contact_tags (id,client_id,name) VALUES (700,10,'Lead quente')");
            $brunoAggregate = (int) array_values(array_filter($result['items'], static fn (array $item): bool => $item['participant_name'] === 'Bruno'))[0]['id'];
            $tagged = app(CampaignEngagementRepository::class)->applyTag(300, 1, [$brunoAggregate], 700);
            self::assertTrue($tagged === 1 && (int) $pdo->query('SELECT COUNT(*) FROM contact_tag_assignments')->fetchColumn() === 1, 'A tag existente não foi aplicada.');
            self::assertTrue((int) $pdo->query('SELECT COUNT(*) FROM contact_tags')->fetchColumn() === 1, 'A ação criou uma tag automaticamente.');

            // Apenas o remetente deste destino deve ser ignorado. Outro número da
            // campanha continua sendo um membro elegível quando interage com a mensagem.
            $pdo->exec("INSERT INTO whatsapp_accounts (id,client_id,connection_id,display_name,phone_number,connection_status) VALUES (101,10,'conn-secondary','Secundário','5516999990001','connected')");
            $pdo->exec("INSERT INTO campaign_whatsapp_accounts (campaign_id,whatsapp_account_id,execution_weight,is_primary,provisioning_status) VALUES (300,101,50,false,'active')");
            $pdo->exec("INSERT INTO campaign_broadcasts (id,campaign_id,message_text,delivery_mode,status,target_count) VALUES (502,300,'Mensagem adicional','now','completed',1)");
            $pdo->exec("INSERT INTO campaign_broadcast_targets (id,broadcast_id,whatsapp_account_id,community_instance_id,community_jid,destination_jid,status,provider_message_id) VALUES (602,502,100,400,'120000000001@g.us','120000000002@g.us','sent','message-3')");
            self::assertTrue(app(CampaignEngagementRepository::class)->synchronizeEvent('conn-engagement', [
                'type' => 'snapshot', 'messageId' => 'message-3', 'destinationJid' => '120000000002@g.us',
                'participants' => [['jid' => '5516999990001@s.whatsapp.net', 'phone' => '5516999990001', 'name' => 'Secundário']],
            ]), 'Outro número da campanha foi descartado mesmo sem ser o remetente do destino.');
            self::assertTrue((int) $pdo->query('SELECT COUNT(*) FROM campaign_engagement_opportunities WHERE broadcast_target_id=602')->fetchColumn() === 1, 'A oportunidade do número não remetente não foi materializada.');

        } finally {
        }
    }
}
