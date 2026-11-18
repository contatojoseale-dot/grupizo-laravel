<?php

declare(strict_types=1);

namespace Tests\Feature\Campaigns;

use App\Domain\Campaigns\CampaignRepository;
use App\Domain\Campaigns\Support\CampaignDb;
use Tests\Support\CampaignFixtures;
use Tests\Support\TruncatesDatabase;
use Tests\TestCase;

/**
 * Porte de tests/campaign_poll_results_smoke.php do original.
 */
final class CampaignPollResultsTest extends TestCase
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
            $pdo->exec("INSERT INTO whatsapp_accounts (id,client_id,connection_id,display_name,phone_number,connection_status) VALUES
                (100,10,'conn-poll','Principal','5511999999999','connected'),
                (101,10,'conn-poll-secondary','Secundário','5511999999998','connected')");
            $pdo->exec("INSERT INTO campaigns (id,client_id,whatsapp_account_id,name,message_text,status,structure_type) VALUES (300,10,100,'Pesquisa','Mensagem','active','community')");
            $pdo->exec("INSERT INTO campaign_community_instances (id,campaign_id,community_jid,community_sequence,community_name,status) VALUES (400,300,'120000000001@g.us',1,'Comunidade Alpha','active')");

            $pollId = app(CampaignRepository::class)->createPollBroadcast(300, 1, 'Qual plano você prefere?', ['Básico', 'Plus', 'Premium'], 1, 'now', 'sending', null, [[
                'id' => 400,
                'community_jid' => '120000000001@g.us',
                'community_name' => 'Comunidade Alpha',
                'community_sequence' => 1,
            ]]);
            $pdo->prepare("UPDATE campaign_broadcasts SET status='completed',completed_at=CURRENT_TIMESTAMP WHERE id=:id")->execute(['id' => $pollId]);
            $pdo->prepare("UPDATE campaign_broadcast_targets SET whatsapp_account_id=101,destination_jid='120000000002@g.us',status='sent',provider_message_id='poll-message-1',sent_at=CURRENT_TIMESTAMP WHERE broadcast_id=:id")->execute(['id' => $pollId]);

            $baseResponse = [
                'messageId' => 'poll-message-1',
                'destinationJid' => '120000000002@g.us',
                'participantJid' => '5511987654321@s.whatsapp.net',
                'participantPhone' => '5511987654321',
                'participantName' => 'Maria',
                'selectedOptions' => ['Plus'],
                'votedAt' => gmdate(DATE_ATOM),
            ];
            self::assertTrue(app(CampaignRepository::class)->synchronizePollResponse('conn-poll-secondary', $baseResponse), 'O voto recebido pelo remetente secundário não foi salvo.');
            self::assertTrue(!app(CampaignRepository::class)->synchronizePollResponse('conn-poll', $baseResponse), 'O remetente incorreto conseguiu vincular o voto da enquete.');
            $detail = app(CampaignRepository::class)->pollDetailsForUser($pollId, 300, 1);
            self::assertTrue(is_array($detail) && $detail['response_count'] === 1, 'A resposta não entrou no total.');
            $plus = array_values(array_filter($detail['options'], static fn (array $option): bool => $option['name'] === 'Plus'))[0] ?? null;
            self::assertTrue(is_array($plus) && $plus['votes'] === 1 && $plus['percentage'] === 100.0, 'O percentual da opção está incorreto.');

            $changed = $baseResponse;
            $changed['selectedOptions'] = ['Premium'];
            self::assertTrue(app(CampaignRepository::class)->synchronizePollResponse('conn-poll-secondary', $changed), 'A alteração do voto não foi salva.');
            $detail = app(CampaignRepository::class)->pollDetailsForUser($pollId, 300, 1);
            $premium = array_values(array_filter($detail['options'], static fn (array $option): bool => $option['name'] === 'Premium'))[0] ?? null;
            self::assertTrue(is_array($premium) && $premium['votes'] === 1 && $detail['response_count'] === 1, 'A troca de voto duplicou a pessoa.');

            $export = app(CampaignRepository::class)->pollResponsesForExport($pollId, 300, 1);
            self::assertTrue(is_array($export) && count($export) === 1 && $export[0]['selected_options'] === ['Premium'], 'A exportação não refletiu o voto atual.');
            self::assertTrue(app(CampaignRepository::class)->pollDetailsForUser($pollId, 300, 2) === false, 'Outro cliente conseguiu consultar a enquete.');

            for ($index = 2; $index <= 7; $index++) {
                $insert = $pdo->prepare("INSERT INTO campaign_broadcasts (campaign_id,message_text,poll_options_json,poll_selectable_count,delivery_mode,status,target_count,completed_at) VALUES (300,:question,'[\"Sim\",\"Não\"]',1,'now','completed',1,CURRENT_TIMESTAMP)");
                $insert->execute(['question' => 'Enquete ' . $index]);
            }
            $firstPage = app(CampaignRepository::class)->pollsForUser(300, 1, 1, 5);
            $secondPage = app(CampaignRepository::class)->pollsForUser(300, 1, 2, 5);
            self::assertTrue($firstPage['total'] === 7 && count($firstPage['items']) === 5 && count($secondPage['items']) === 2 && $secondPage['pages'] === 2, 'A paginação não respeitou cinco enquetes por página.');

            $removed = $changed;
            $removed['selectedOptions'] = [];
            self::assertTrue(app(CampaignRepository::class)->synchronizePollResponse('conn-poll-secondary', $removed), 'A remoção do voto não foi processada.');
            $detail = app(CampaignRepository::class)->pollDetailsForUser($pollId, 300, 1);
            self::assertTrue(is_array($detail) && $detail['response_count'] === 0, 'O voto removido ainda aparece nos resultados.');

        } finally {
        }
    }
}
