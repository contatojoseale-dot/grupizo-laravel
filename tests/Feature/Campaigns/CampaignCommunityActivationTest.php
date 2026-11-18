<?php

declare(strict_types=1);

namespace Tests\Feature\Campaigns;

use App\Domain\Campaigns\CampaignCommunityImportService;
use App\Domain\Campaigns\CampaignRepository;
use App\Domain\Campaigns\Support\CampaignDb;
use LogicException;
use PDOException;
use RuntimeException;
use Tests\Support\CampaignFixtures;
use Tests\Support\TruncatesDatabase;
use Tests\TestCase;

/**
 * Porte de tests/campaign_community_activation_atomic_smoke.php do original.
 */
final class CampaignCommunityActivationTest extends TestCase
{
    use CampaignFixtures;
    use TruncatesDatabase;

    public function testOriginalScenario(): void
    {


        $pdo = CampaignDb::connection();
        $pdo->exec("INSERT INTO users (id,email,password_hash,email_verified_at) VALUES (1,'owner@example.test','x',CURRENT_TIMESTAMP)");
        $pdo->exec("INSERT INTO clients (id,user_id,name) VALUES (10,1,'Cliente permitido')");
        $this->legacyOrganizations();
        $pdo->exec("INSERT INTO whatsapp_accounts (id,client_id,connection_id,display_name,phone_number,connection_status) VALUES (100,10,'allowed','Número','5511999999999','connected')");
        $pdo->exec("INSERT INTO campaigns (id,client_id,whatsapp_account_id,name,message_text,status,structure_type,community_name) VALUES (300,10,100,'Teste','Mensagem','creating','community','Modelo')");
        $pdo->exec("INSERT INTO campaigns (id,client_id,whatsapp_account_id,name,message_text,status,structure_type,community_name) VALUES (301,10,100,'Outra','Mensagem','draft','community','Modelo')");
        $begin = app(CampaignRepository::class)->beginCommunityCreation(301, 1, 'Modelo', 'Descrição');
        $again = app(CampaignRepository::class)->beginCommunityCreation(301, 1, 'Alteração ignorada', 'Outra descrição');
        if ($begin !== $again || (string) $pdo->query('SELECT community_name FROM campaigns WHERE id = 301')->fetchColumn() !== 'Modelo') {
            throw new RuntimeException('Retomada da criação inicial perdeu a identidade ou alterou o modelo.');
        }
        $pdo->exec("UPDATE whatsapp_accounts SET connection_id = 'changed' WHERE id = 100");
        try {
            app(CampaignRepository::class)->beginCommunityCreation(301, 1, 'Modelo', 'Descrição');
            throw new RuntimeException('Retomada permitiu outra conexão WhatsApp.');
        } catch (LogicException $error) {
            if ($error->getMessage() === 'Retomada permitiu outra conexão WhatsApp.') {
                throw $error;
            }
        }
        $pdo->exec("UPDATE whatsapp_accounts SET connection_id = 'allowed' WHERE id = 100");

        $this->failingTrigger('reject_community_instance', 'INSERT', 'campaign_community_instances', null, 'simulated persistence failure');
        try {
            app(CampaignRepository::class)->activateCommunity(300, 1, '12345678@g.us');
            throw new RuntimeException('Falha de persistência simulada foi ignorada.');
        } catch (PDOException) {
        }
        if ($pdo->inTransaction()
            || (string) $pdo->query('SELECT status FROM campaigns WHERE id = 300')->fetchColumn() !== 'creating'
            || $pdo->query('SELECT community_jid FROM campaigns WHERE id = 300')->fetchColumn() !== null) {
            throw new RuntimeException('Ativação parcial da campanha não foi revertida.');
        }

        $this->dropFailingTrigger('reject_community_instance', 'campaign_community_instances');
        app(CampaignRepository::class)->activateCommunity(300, 1, '12345678@g.us', 'https://chat.whatsapp.com/Abcdefgh123');
        if ((string) $pdo->query('SELECT status FROM campaigns WHERE id = 300')->fetchColumn() !== 'active'
            || (int) $pdo->query('SELECT COUNT(*) FROM campaign_community_instances WHERE campaign_id = 300 AND community_jid = \'12345678@g.us\'')->fetchColumn() !== 1) {
            throw new RuntimeException('Ativação não persistiu campanha e instância juntas.');
        }
        if ((string) $pdo->query('SELECT invite_url FROM campaign_community_instances WHERE campaign_id = 300 AND community_sequence = 1')->fetchColumn()
            !== 'https://chat.whatsapp.com/Abcdefgh123') {
            throw new RuntimeException('Convite não foi persistido atomicamente com o vínculo.');
        }
        $pdo->exec("INSERT INTO campaign_community_instances (id,campaign_id,community_sequence,community_name,status) VALUES (401,300,2,'Segunda','creating')");
        app(CampaignRepository::class)->activateReservedCommunity(401, 300, 1, '87654321@g.us', 'https://chat.whatsapp.com/Zyxwvuts987');
        if ((string) $pdo->query('SELECT status FROM campaign_community_instances WHERE id = 401')->fetchColumn() !== 'active'
            || (string) $pdo->query('SELECT community_jid FROM campaign_community_instances WHERE id = 401')->fetchColumn() !== '87654321@g.us'
            || (string) $pdo->query('SELECT invite_url FROM campaign_community_instances WHERE id = 401')->fetchColumn() !== 'https://chat.whatsapp.com/Zyxwvuts987') {
            throw new RuntimeException('A reserva adicional não foi ativada no SQLite/PostgreSQL.');
        }
        $pending = app(CampaignRepository::class)->reserveExistingCommunity(300, 1, '11223344@g.us');
        if ($pending['community_id'] !== '11223344@g.us'
            || preg_match('/^[a-f0-9]{32}$/D', (string) ($pending['creation_key'] ?? '')) !== 1) {
            throw new RuntimeException('Reserva de importação falhou.');
        }
        $repeated = app(CampaignRepository::class)->reserveExistingCommunity(300, 1, '11223344@g.us');
        if ($repeated['instance_id'] !== $pending['instance_id']
            || $repeated['creation_key'] !== $pending['creation_key']
            || (int) $pdo->query("SELECT COUNT(*) FROM campaign_community_instances WHERE community_jid = '11223344@g.us'")->fetchColumn() !== 1) {
            throw new RuntimeException('Repetição da importação não preservou sua identidade persistente.');
        }
        $remoteCalls = 0;
        $remoteUpdates = [];
        $import = new CampaignCommunityImportService(
            static function (array $reserved) use (&$remoteCalls, &$remoteUpdates): array {
                $remoteCalls++;
                $remoteUpdates[$reserved['creation_key']] = true;
                return ['status' => 'completed', 'communityId' => '11223344@g.us', 'warnings' => []];
            },
            static fn (): array => ['inviteUrl' => 'https://chat.whatsapp.com/Importabc123'],
            static fn (): array => ['status' => 'completed', 'communityId' => '11223344@g.us', 'warnings' => []],
        );
        $confirmed = $import->confirmRemoteSteps($pending);
        $this->failingTrigger('reject_import_activation', 'UPDATE', 'campaign_community_instances', "NEW.community_jid = '11223344@g.us' AND NEW.status = 'active'", 'simulated activation persistence failure');
        try {
            app(CampaignRepository::class)->activateReservedCommunity(
                (int) $pending['instance_id'],
                300,
                1,
                '11223344@g.us',
                $confirmed['inviteUrl']
            );
            throw new RuntimeException('Falha de ativação simulada foi ignorada.');
        } catch (PDOException) {
        }
        $this->dropFailingTrigger('reject_import_activation', 'campaign_community_instances');
        if ((string) $pdo->query('SELECT status FROM campaign_community_instances WHERE id = ' . (int) $pending['instance_id'])->fetchColumn()
            !== 'creating') {
            throw new RuntimeException('Falha de ativação descartou a reserva de importação.');
        }
        $retried = app(CampaignRepository::class)->reserveExistingCommunity(300, 1, '11223344@g.us');
        if ($retried['instance_id'] !== $pending['instance_id'] || $retried['creation_key'] !== $pending['creation_key']) {
            throw new RuntimeException('Importação parcial perdeu a identidade após falha do banco.');
        }
        $confirmed = $import->confirmRemoteSteps($retried);
        app(CampaignRepository::class)->activateReservedCommunity(
            (int) $retried['instance_id'],
            300,
            1,
            '11223344@g.us',
            $confirmed['inviteUrl']
        );
        if ((string) $pdo->query('SELECT status FROM campaign_community_instances WHERE id = ' . (int) $pending['instance_id'])->fetchColumn()
            !== 'active' || $remoteCalls !== 2 || count($remoteUpdates) !== 1) {
            throw new RuntimeException('Retomada de importação não ativou a mesma reserva.');
        }
        $next = app(CampaignRepository::class)->reserveNextCommunity(300, 1);
        $nextRetry = app(CampaignRepository::class)->reserveNextCommunity(300, 1);
        if ($nextRetry['instance_id'] !== $next['instance_id']
            || $nextRetry['creation_key'] !== $next['creation_key']
            || $nextRetry['community_name'] !== $next['community_name']
            || (int) $pdo->query("SELECT COUNT(*) FROM campaign_community_instances WHERE status = 'creating'")->fetchColumn() !== 1) {
            throw new RuntimeException('Criação adicional pendente não retomou a mesma identidade.');
        }
        $pdo->exec("UPDATE whatsapp_accounts SET connection_id = 'other-connection' WHERE id = 100");
        try {
            app(CampaignRepository::class)->reserveNextCommunity(300, 1);
            throw new RuntimeException('Reserva anterior foi retomada em outra conexão.');
        } catch (LogicException $error) {
            if ($error->getMessage() === 'Reserva anterior foi retomada em outra conexão.') {
                throw $error;
            }
        }
        $pdo->exec("UPDATE whatsapp_accounts SET connection_id = 'allowed' WHERE id = 100");
        // Original: Comunidade: ativação atômica e rollback de falha parcial OK

        // As conferências acima lançam RuntimeException se o comportamento do original não se mantiver.
        $this->addToAssertionCount(1);
    }
}
