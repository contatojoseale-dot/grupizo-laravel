<?php

declare(strict_types=1);

namespace Tests\Feature\Campaigns;

use App\Domain\Campaigns\CampaignRepository;
use App\Domain\Campaigns\CampaignWhatsAppAccountRepository;
use App\Domain\Campaigns\Support\CampaignDb;
use LogicException;
use PDO;
use RuntimeException;
use Tests\Support\CampaignFixtures;
use Tests\Support\TruncatesDatabase;
use Tests\TestCase;

/**
 * Porte de tests/campaign_multi_number_smoke.php do original.
 */
final class CampaignMultiNumberTest extends TestCase
{
    use CampaignFixtures;
    use TruncatesDatabase;

    public function testOriginalScenario(): void
    {

        $expectLogicException = static function (callable $callback, string $message): void {
            try {
                $callback();
            } catch (LogicException) {
                return;
            }
            self::assertTrue(false, $message);
        };

        try {
            $pdo = CampaignDb::connection();
            $pdo->exec("INSERT INTO users (id,email,password_hash,email_verified_at) VALUES (1,'owner@example.test','x',CURRENT_TIMESTAMP),(2,'other@example.test','x',CURRENT_TIMESTAMP)");
            $pdo->exec("INSERT INTO clients (id,user_id,name) VALUES (10,1,'Cliente A'),(20,2,'Cliente B')");
            $this->legacyOrganizations();
            $pdo->exec("INSERT INTO whatsapp_accounts (id,client_id,connection_id,display_name,phone_number,connection_status) VALUES
                (100,10,'conn-primary','Principal','5511999999900','connected'),
                (101,10,'conn-secondary','Secundário','5511999999901','connected'),
                (102,10,'conn-third','Terceiro','5511999999902','connected'),
                (103,10,'conn-offline','Desconectado','5511999999903','disconnected'),
                (104,10,'conn-candidate','Candidato','5511999999904','connected'),
                (200,20,'conn-other','Outro cliente','5511999999999','connected')");
            $pdo->exec("INSERT INTO campaigns (id,client_id,whatsapp_account_id,name,message_text,status,structure_type) VALUES (300,10,100,'Distribuição','Mensagem','active','community')");
            $pdo->exec("INSERT INTO campaign_community_instances (id,campaign_id,community_jid,community_sequence,community_name,invite_url,status) VALUES (400,300,'120000000001@g.us',1,'Comunidade Alpha','https://chat.whatsapp.com/CommunityInvite123','active')");
            $pdo->exec("INSERT INTO whatsapp_group_catalog (whatsapp_account_id,group_jid,entity_type,group_name,invite_url) VALUES
                (100,'120000000001@g.us','community','Comunidade Alpha','https://chat.whatsapp.com/CommunityInvite123'),
                (200,'120000000001@g.us','community','Comunidade externa','https://chat.whatsapp.com/ExternalInvite123')");
            $pdo->exec("INSERT INTO campaign_group_instances (id,campaign_id,group_jid,invite_url,group_sequence,status) VALUES (500,300,'120000000002@g.us','https://chat.whatsapp.com/GroupInvite12345',1,'active')");
            $pdo->exec("INSERT INTO campaign_whatsapp_accounts (campaign_id,whatsapp_account_id,execution_weight,is_primary,provisioning_status) VALUES (300,100,75,true,'active'),(300,101,25,false,'active')");
            $secondaryReads = 0;
            $confirmedSecondary = app(CampaignWhatsAppAccountRepository::class)->secondaryProvisioningStatusForTarget(
                300,
                'conn-primary',
                'community',
                '120000000001@g.us',
                static function (
                    string $administrator,
                    string $participant,
                    string $phone,
                    string $type,
                    string $id
                ) use (&$secondaryReads): array {
                    $secondaryReads++;
                    if ([$administrator, $participant, $phone, $type, $id] !== [
                        'conn-primary', 'conn-secondary', '5511999999901', 'community', '120000000001@g.us']) {
                        throw new RuntimeException('Consulta usou uma conexão ou um destino diferente.');
                    }
                    return ['confirmed' => true];
                }
            );
            self::assertTrue(
                $confirmedSecondary === ['target_count' => 1, 'confirmed' => 1, 'unknown' => 0,
                'results' => [['account_id' => 101, 'status' => 'confirmed']]] && $secondaryReads === 1,
                'Consulta de secundários não preservou identidade e estado de leitura.'
            );
            $skippedProvision = app(CampaignWhatsAppAccountRepository::class)->provisionActiveSecondariesForTarget(
                300,
                'conn-primary',
                'group',
                '120000000002@g.us'
            );
            self::assertTrue(
                $skippedProvision === ['target_count' => 0, 'confirmed' => 0, 'failed' => 0, 'results' => []],
                'O provisionamento ignorado não retornou um estado explícito.'
            );

            $target = [[
                'id' => 400,
                'community_jid' => '120000000001@g.us',
                'community_name' => 'Comunidade Alpha',
                'community_sequence' => 1,
            ]];
            $newBroadcast = static function () use ($target): int {
                return app(CampaignRepository::class)->createBroadcast(300, 1, 'Teste', null, 'now', 'sending', null, $target);
            };

            $firstBroadcast = $newBroadcast();
            $first = app(CampaignWhatsAppAccountRepository::class)->assignBroadcastAccount($firstBroadcast, 300, 1);
            $retry = app(CampaignWhatsAppAccountRepository::class)->assignBroadcastAccount($firstBroadcast, 300, 1);
            self::assertTrue($first['id'] === 100 && $retry['id'] === 100, 'O retry não preservou o remetente original.');

            $sequence = [$first['id']];
            for ($index = 0; $index < 3; $index++) {
                $sequence[] = app(CampaignWhatsAppAccountRepository::class)->assignBroadcastAccount($newBroadcast(), 300, 1)['id'];
            }
            self::assertTrue($sequence === [100, 100, 100, 101], 'A sequência 75/25 não executou três ações no principal e uma no secundário.');

            app(CampaignWhatsAppAccountRepository::class)->updateWeights(300, 1, [100 => 50, 101 => 50]);
            $halfSequence = [
                app(CampaignWhatsAppAccountRepository::class)->assignBroadcastAccount($newBroadcast(), 300, 1)['id'],
                app(CampaignWhatsAppAccountRepository::class)->assignBroadcastAccount($newBroadcast(), 300, 1)['id'],
            ];
            self::assertTrue($halfSequence === [100, 101], 'A sequência 50/50 não alternou os remetentes.');

            $cursorBeforeSameWeights = (int) $pdo->query('SELECT next_slot FROM campaign_whatsapp_routing_state WHERE campaign_id=300')->fetchColumn();
            app(CampaignWhatsAppAccountRepository::class)->updateWeights(300, 1, [100 => 50, 101 => 50]);
            $cursorAfterSameWeights = (int) $pdo->query('SELECT next_slot FROM campaign_whatsapp_routing_state WHERE campaign_id=300')->fetchColumn();
            self::assertTrue($cursorAfterSameWeights === $cursorBeforeSameWeights, 'Salvar os mesmos percentuais reiniciou indevidamente a distribuição.');

            $pdo->exec("INSERT INTO campaign_community_instances (id,campaign_id,community_jid,community_sequence,community_name,status) VALUES
                (401,300,'120000000003@g.us',2,'Comunidade Beta','active'),
                (402,300,'120000000004@g.us',3,'Comunidade Gama','active'),
                (403,300,'120000000005@g.us',4,'Comunidade Delta','active')");
            $multiTargets = [
                ['id' => 400, 'community_jid' => '120000000001@g.us', 'community_name' => 'Alpha', 'community_sequence' => 1],
                ['id' => 401, 'community_jid' => '120000000003@g.us', 'community_name' => 'Beta', 'community_sequence' => 2],
                ['id' => 402, 'community_jid' => '120000000004@g.us', 'community_name' => 'Gama', 'community_sequence' => 3],
                ['id' => 403, 'community_jid' => '120000000005@g.us', 'community_name' => 'Delta', 'community_sequence' => 4],
            ];
            $multiBroadcast = app(CampaignRepository::class)->createBroadcast(300, 1, 'Teste distribuído', null, 'now', 'sending', null, $multiTargets);
            $multiAssignment = app(CampaignWhatsAppAccountRepository::class)->assignBroadcastTargets($multiBroadcast, 300, 1);
            $multiRetry = app(CampaignWhatsAppAccountRepository::class)->assignBroadcastTargets($multiBroadcast, 300, 1);
            self::assertTrue(
                array_column($multiAssignment['routes'], 'whatsappAccountId') === [100, 101, 100, 101],
                'O mesmo disparo 50/50 não foi distribuído entre os dois números.',
            );
            self::assertTrue(
                array_column($multiAssignment['routes'], 'fallbackConnectionIds') === [
                    ['conn-secondary'],
                    ['conn-primary'],
                    ['conn-secondary'],
                    ['conn-primary'],
                ],
                'As rotas não preservaram o outro número como fallback por destino.',
            );
            self::assertTrue($multiRetry['routes'] === $multiAssignment['routes'], 'O retry alterou os remetentes persistidos dos destinos.');

            $callbackBroadcast = app(CampaignRepository::class)->createBroadcast(300, 1, 'Teste de fallback', null, 'now', 'sending', null, $multiTargets);
            $callbackAssignment = app(CampaignWhatsAppAccountRepository::class)->assignBroadcastTargets($callbackBroadcast, 300, 1);
            $callbackJobId = '11111111-2222-4333-8444-555555555555';
            $associateJob = $pdo->prepare("UPDATE campaign_broadcasts SET status = 'scheduled', connector_job_id = :job_id WHERE id = :broadcast_id");
            $associateJob->execute(['job_id' => $callbackJobId, 'broadcast_id' => $callbackBroadcast]);
            $callbackResults = array_map(static fn (array $route, int $index): array => [
                'communityId' => $route['communityId'],
                'connectionId' => 'conn-primary',
                'destinationId' => '12009999999' . $index . '@g.us',
                'status' => 'confirmed',
                'messageId' => 'fallback-message-' . $index,
            ], $callbackAssignment['routes'], array_keys($callbackAssignment['routes']));
            self::assertTrue(app(CampaignRepository::class)->synchronizeBroadcastFromConnectorJob('conn-primary', [
                'id' => $callbackJobId,
                'status' => 'completed',
                'attempts' => 1,
                'results' => $callbackResults,
            ]), 'O retorno do conector não atualizou o disparo de fallback.');
            $actualSenders = array_map('intval', $pdo->query(
                'SELECT whatsapp_account_id FROM campaign_broadcast_targets WHERE broadcast_id = ' . $callbackBroadcast . ' ORDER BY id ASC'
            )->fetchAll(PDO::FETCH_COLUMN));
            self::assertTrue($actualSenders === [100, 100, 100, 100], 'O banco não registrou o número que realmente enviou após o fallback.');

            $pdo->exec("UPDATE whatsapp_accounts SET connection_status='disconnected' WHERE id=100");
            $fallback = app(CampaignWhatsAppAccountRepository::class)->assignBroadcastAccount($newBroadcast(), 300, 1);
            self::assertTrue($fallback['id'] === 101, 'O número conectado não assumiu a execução durante a indisponibilidade do principal.');
            $pdo->exec("UPDATE whatsapp_accounts SET connection_status='connected' WHERE id=100");

            $addition = app(CampaignWhatsAppAccountRepository::class)->beginAddition(300, 102, 1);
            self::assertTrue((int) $addition['actor']['id'] === 100, 'O principal conectado não foi escolhido para adicionar o novo administrador.');
            self::assertTrue($addition['targets'] === [
                ['type' => 'community', 'id' => '120000000001@g.us', 'inviteUrl' => 'https://chat.whatsapp.com/CommunityInvite123'],
                ['type' => 'community', 'id' => '120000000003@g.us', 'inviteUrl' => null],
                ['type' => 'community', 'id' => '120000000004@g.us', 'inviteUrl' => null],
                ['type' => 'community', 'id' => '120000000005@g.us', 'inviteUrl' => null],
            ], 'Uma campanha com Comunidades tentou exigir provisionamento no grupo de entrada.');
            app(CampaignWhatsAppAccountRepository::class)->markProvisioned(300, 102, 1);
            $weights = array_column(app(CampaignWhatsAppAccountRepository::class)->allForCampaign(300, 1), 'execution_weight', 'whatsapp_account_id');
            self::assertTrue($weights === [100 => 1, 101 => 1, 102 => 1], 'A inclusão não atribuiu pesos internos iguais.');

            $pdo->exec("INSERT INTO campaigns (id,client_id,whatsapp_account_id,name,message_text,status,structure_type) VALUES (301,10,100,'Somente grupo','Mensagem','active','group')");
            $pdo->exec("INSERT INTO campaign_group_instances (id,campaign_id,group_jid,invite_url,group_sequence,status) VALUES (501,301,'120000000003@g.us','https://chat.whatsapp.com/OnlyGroupInvite1',1,'active')");
            $pdo->exec("INSERT INTO campaign_whatsapp_accounts (campaign_id,whatsapp_account_id,execution_weight,is_primary,provisioning_status) VALUES (301,100,100,true,'active')");
            $groupOnlyAddition = app(CampaignWhatsAppAccountRepository::class)->beginAddition(301, 104, 1);
            self::assertTrue($groupOnlyAddition['targets'] === [
                ['type' => 'group', 'id' => '120000000003@g.us', 'inviteUrl' => 'https://chat.whatsapp.com/OnlyGroupInvite1'],
            ], 'Uma campanha sem Comunidades não preservou o provisionamento do grupo.');
            app(CampaignWhatsAppAccountRepository::class)->markProvisioningFailed(301, 104, 'Teste concluído.');

            $expectLogicException(
                static fn (): array => app(CampaignWhatsAppAccountRepository::class)->beginAddition(300, 103, 1),
                'Foi possível adicionar um número desconectado.',
            );
            $pdo->exec("UPDATE whatsapp_accounts SET connection_status='disconnected' WHERE id IN (100,101,102)");
            $expectLogicException(
                static fn (): array => app(CampaignWhatsAppAccountRepository::class)->beginAddition(300, 104, 1),
                'Foi possível adicionar um número sem administrador conectado na campanha.',
            );
            $pdo->exec("UPDATE whatsapp_accounts SET connection_status='connected' WHERE id IN (100,101,102)");

            $expectLogicException(
                static fn (): array => app(CampaignWhatsAppAccountRepository::class)->beginAddition(300, 200, 1),
                'Foi possível associar um número de outro cliente.',
            );
            $expectLogicException(
                static function (): void {
                    app(CampaignWhatsAppAccountRepository::class)->updateWeights(300, 2, [100 => 34, 101 => 33, 102 => 33]);
                },
                'Outro cliente conseguiu alterar a distribuição.',
            );

            $pdo->exec("INSERT INTO campaigns (id,client_id,whatsapp_account_id,name,message_text,status,structure_type) VALUES (302,10,100,'Remoção','Mensagem','active','community')");
            $pdo->exec("INSERT INTO campaign_whatsapp_accounts (campaign_id,whatsapp_account_id,execution_weight,is_primary,provisioning_status) VALUES (302,100,34,true,'active'),(302,101,33,false,'active'),(302,102,33,false,'active')");
            app(CampaignWhatsAppAccountRepository::class)->removeFromCampaign(302, 101, 1);
            $removalWeights = array_column(app(CampaignWhatsAppAccountRepository::class)->allForCampaign(302, 1), 'execution_weight', 'whatsapp_account_id');
            self::assertTrue($removalWeights === [100 => 1, 102 => 1], 'A remoção não reequilibrou os números restantes.');
            self::assertTrue((int) $pdo->query('SELECT whatsapp_account_id FROM campaigns WHERE id=302')->fetchColumn() === 100, 'Remover um secundário alterou o principal.');

            app(CampaignWhatsAppAccountRepository::class)->removeFromCampaign(302, 100, 1);
            $remainingAssociation = $pdo->query('SELECT whatsapp_account_id, execution_weight, is_primary FROM campaign_whatsapp_accounts WHERE campaign_id=302')->fetch();
            self::assertTrue((int) $pdo->query('SELECT whatsapp_account_id FROM campaigns WHERE id=302')->fetchColumn() === 102, 'O principal removido não foi substituído na campanha.');
            self::assertTrue(
                (int) ($remainingAssociation['whatsapp_account_id'] ?? 0) === 102
                && (int) ($remainingAssociation['execution_weight'] ?? 0) === 1
                && (bool) ($remainingAssociation['is_primary'] ?? false),
                'O último número restante não foi promovido e reequilibrado.',
            );
            $expectLogicException(
                static fn (): array => app(CampaignWhatsAppAccountRepository::class)->removeFromCampaign(302, 102, 1),
                'Foi possível remover o último número ativo da campanha.',
            );
            $expectLogicException(
                static fn (): array => app(CampaignWhatsAppAccountRepository::class)->removeFromCampaign(302, 102, 2),
                'Outro cliente conseguiu remover um número da campanha.',
            );
            $secondaryStatus = app(CampaignWhatsAppAccountRepository::class)->secondaryProvisioningStatusForTarget(
                302,
                'conn-third',
                'community',
                '120000000001@g.us'
            );
            self::assertTrue(
                $secondaryStatus === ['target_count' => 0, 'confirmed' => 0, 'unknown' => 0, 'results' => []],
                'Consulta sem secundários não retornou estado vazio sem contatar o WhatsApp.'
            );

            $refreshedInvite = 'https://chat.whatsapp.com/RefreshedInvite123';
            self::assertTrue(
                app(CampaignRepository::class)->updateCommunityInstanceInviteForUser(400, 300, 1, $refreshedInvite),
                'O novo convite da Comunidade não foi persistido.',
            );
            self::assertTrue(
                $pdo->query('SELECT invite_url FROM campaign_community_instances WHERE id=400')->fetchColumn() === $refreshedInvite,
                'A instância da Comunidade não recebeu o novo convite.',
            );
            self::assertTrue(
                $pdo->query('SELECT invite_url FROM whatsapp_group_catalog WHERE whatsapp_account_id=100 AND group_jid=\'120000000001@g.us\'')->fetchColumn() === $refreshedInvite,
                'O catálogo do cliente não recebeu o novo convite.',
            );
            self::assertTrue(
                $pdo->query('SELECT invite_url FROM whatsapp_group_catalog WHERE whatsapp_account_id=200 AND group_jid=\'120000000001@g.us\'')->fetchColumn() === 'https://chat.whatsapp.com/ExternalInvite123',
                'A atualização do convite alterou o catálogo de outro cliente.',
            );
            self::assertTrue(
                !app(CampaignRepository::class)->updateCommunityInstanceInviteForUser(400, 300, 2, 'https://chat.whatsapp.com/ForbiddenInvite123'),
                'Outro cliente conseguiu atualizar o convite da Comunidade.',
            );
            $expectLogicException(
                static fn (): bool => app(CampaignRepository::class)->updateCommunityInstanceInviteForUser(400, 300, 1, 'https://example.test/invalid'),
                'Um convite inválido foi aceito.',
            );

        } finally {
        }
    }
}
