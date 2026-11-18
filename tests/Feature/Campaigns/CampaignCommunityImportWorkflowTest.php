<?php

declare(strict_types=1);

namespace Tests\Feature\Campaigns;

use App\Domain\Campaigns\CampaignCommunityImportService;
use App\Domain\Campaigns\CampaignCommunityImportWorkflow;
use App\Domain\Campaigns\CampaignRepository;
use App\Domain\Campaigns\Support\CampaignDb;
use DomainException;
use PDOException;
use RuntimeException;
use Tests\Support\CampaignFixtures;
use Tests\Support\TruncatesDatabase;
use Tests\TestCase;

/**
 * Porte de tests/campaign_community_import_workflow_smoke.php do original.
 */
final class CampaignCommunityImportWorkflowTest extends TestCase
{
    use CampaignFixtures;
    use TruncatesDatabase;

    public function testOriginalScenario(): void
    {



        $pdo = CampaignDb::connection();
        $pdo->exec("INSERT INTO users (id,email,password_hash,email_verified_at) VALUES (1,'owner@example.test','x',CURRENT_TIMESTAMP)");
        $pdo->exec("INSERT INTO clients (id,user_id,name) VALUES (10,1,'Permitido')");
        $this->legacyOrganizations();
        $pdo->exec("INSERT INTO whatsapp_accounts (id,client_id,connection_id,display_name,phone_number,connection_status) "
            . "VALUES (100,10,'allowed','Principal','5511999999999','connected')");
        $pdo->exec("INSERT INTO campaigns (id,client_id,whatsapp_account_id,name,message_text,status,structure_type,community_name,community_jid) "
            . "VALUES (300,10,100,'Teste','Mensagem','active','community','Modelo','87654321@g.us')");
        $pdo->exec("INSERT INTO campaign_community_instances (campaign_id,community_jid,community_sequence,community_name,status) "
            . "VALUES (300,'87654321@g.us',1,'Principal','active')");
        $reserved = app(CampaignRepository::class)->reserveExistingCommunity(300, 1, '11223344@g.us');
        $updates = 0;
        $statusReads = 0;
        $provisionCalls = 0;
        $welcomeCalls = 0;
        $remote = new CampaignCommunityImportService(
            static function () use (&$updates): array {
                $updates++;
                return ['status' => 'completed', 'communityId' => '11223344@g.us', 'warnings' => []];
            },
            static fn (): array => ['inviteUrl' => 'https://chat.whatsapp.com/Importabc123'],
            static function () use (&$statusReads): array {
                $statusReads++;
                return ['status' => 'completed', 'communityId' => '11223344@g.us', 'warnings' => []];
            },
        );
        $workflow = new CampaignCommunityImportWorkflow(
            $remote,
            static function (array $row, int $campaignId, int $userId, string $invite): void {
                app(CampaignRepository::class)->activateReservedCommunity(
                    (int) $row['instance_id'],
                    $campaignId,
                    $userId,
                    (string) $row['community_id'],
                    $invite
                );
            },
            static function () use (&$provisionCalls): array {
                $provisionCalls++;
                return ['target_count' => 0, 'confirmed' => 0, 'failed' => 0, 'results' => []];
            },
            static fn (): array => ['target_count' => 0, 'confirmed' => 0, 'unknown' => 0, 'results' => []],
            static function () use (&$welcomeCalls): void {
                $welcomeCalls++;
            }
        );

        try {
            $workflow->execute([...$reserved, 'community_image_path' => 'C:\\obsolete\\storage\\campaign-community-uploads\\missing-' . bin2hex(random_bytes(8)) . '.jpg'], 300, 1);
            throw new RuntimeException('Imagem ausente foi aceita na importação.');
        } catch (DomainException) {
        }
        if ($updates !== 0 || (string) $pdo->query('SELECT import_progress FROM campaign_community_instances WHERE id = '
            . (int) $reserved['instance_id'])->fetchColumn() !== 'reserved') {
            throw new RuntimeException('Validação de mídia da importação ocorreu depois do início remoto.');
        }
        $this->failingTrigger('reject_import_link', 'UPDATE', 'campaign_community_instances', "NEW.status = 'active' AND NEW.community_jid = '11223344@g.us'", 'simulated link failure');
        try {
            $workflow->execute($reserved, 300, 1);
            throw new RuntimeException('Falha do vínculo foi ignorada.');
        } catch (PDOException) {
        }
        if ($workflow->status($reserved, 300, 1)['status'] !== 'pending_confirmation'
            || $updates !== 1 || $provisionCalls !== 0 || $welcomeCalls !== 0) {
            throw new RuntimeException('Falha parcial iniciou etapa seguinte ou perdeu estado.');
        }
        $this->dropFailingTrigger('reject_import_link', 'campaign_community_instances');
        $repeated = app(CampaignRepository::class)->reserveExistingCommunity(300, 1, '11223344@g.us');
        if ($repeated['creation_key'] !== $reserved['creation_key']) {
            throw new RuntimeException('Retomada após falha do banco criou outra identidade.');
        }
        $done = $workflow->execute($repeated, 300, 1);
        if ($done['status'] !== 'completed' || $updates !== 1 || $provisionCalls !== 0 || $welcomeCalls !== 1
            || (string) $pdo->query('SELECT status FROM campaign_community_instances WHERE id = '
                . (int) $reserved['instance_id'])->fetchColumn() !== 'active') {
            throw new RuntimeException('Importação não concluiu após retomada sem repetir WhatsApp.');
        }
        $workflow->execute($repeated, 300, 1);
        if ($updates !== 1 || $welcomeCalls !== 1 || $statusReads !== 0) {
            throw new RuntimeException('Repetição concluída iniciou nova operação externa.');
        }
        $second = app(CampaignRepository::class)->reserveExistingCommunity(300, 1, '22334455@g.us');
        $secondUpdates = 0;
        $secondStatus = 'uncertain';
        $secondRemote = new CampaignCommunityImportService(
            static function () use (&$secondUpdates): ?array {
                $secondUpdates++;
                return null;
            },
            static fn (): array => ['inviteUrl' => 'https://chat.whatsapp.com/Secondabc123'],
            static function () use (&$secondStatus): array {
                return ['status' => $secondStatus, 'communityId' => '22334455@g.us', 'warnings' => []];
            },
        );
        $secondWorkflow = new CampaignCommunityImportWorkflow(
            $secondRemote,
            static function (array $row, int $campaignId, int $userId, string $invite): void {
                app(CampaignRepository::class)->activateReservedCommunity(
                    (int) $row['instance_id'],
                    $campaignId,
                    $userId,
                    (string) $row['community_id'],
                    $invite
                );
            },
            static fn (): array => ['target_count' => 0, 'confirmed' => 0, 'failed' => 0],
            static fn (): array => ['target_count' => 0, 'confirmed' => 0, 'unknown' => 0],
            static fn (): null => null
        );
        if ($secondWorkflow->execute($second, 300, 1)['status'] !== 'pending_confirmation'
            || $secondUpdates !== 1
            || $secondWorkflow->status($second, 300, 1)['status'] !== 'pending_confirmation') {
            throw new RuntimeException('Resultado remoto incerto não foi preservado.');
        }
        $secondStatus = 'completed';
        if ($secondWorkflow->execute($second, 300, 1)['status'] !== 'completed' || $secondUpdates !== 1) {
            throw new RuntimeException('Reconciliação da importação repetiu a atualização WhatsApp.');
        }
        $third = app(CampaignRepository::class)->reserveExistingCommunity(300, 1, '33445566@g.us');
        $thirdProvisionCalls = 0;
        $secondaryConfirmed = false;
        $thirdWorkflow = new CampaignCommunityImportWorkflow(
            new CampaignCommunityImportService(
                static fn (): array => ['status' => 'completed', 'communityId' => '33445566@g.us', 'warnings' => []],
                static fn (): array => ['inviteUrl' => 'https://chat.whatsapp.com/Thirdabc123'],
                static fn (): array => ['status' => 'completed', 'communityId' => '33445566@g.us', 'warnings' => []],
            ),
            static function (array $row, int $campaignId, int $userId, string $invite): void {
                app(CampaignRepository::class)->activateReservedCommunity(
                    (int) $row['instance_id'],
                    $campaignId,
                    $userId,
                    (string) $row['community_id'],
                    $invite
                );
            },
            static function () use (&$thirdProvisionCalls): array {
                $thirdProvisionCalls++;
                return ['target_count' => 1, 'confirmed' => 0, 'failed' => 1];
            },
            static function () use (&$secondaryConfirmed): array {
                return ['target_count' => 1, 'confirmed' => $secondaryConfirmed ? 1 : 0,
                    'unknown' => $secondaryConfirmed ? 0 : 1];
            },
            static fn (): null => null
        );
        if ($thirdWorkflow->execute($third, 300, 1)['status'] !== 'pending_confirmation'
            || $thirdProvisionCalls !== 1
            || $thirdWorkflow->execute($third, 300, 1)['status'] !== 'pending_confirmation'
            || $thirdProvisionCalls !== 1) {
            throw new RuntimeException('Provisionamento incerto foi executado novamente.');
        }
        $secondaryConfirmed = true;
        if ($thirdWorkflow->execute($third, 300, 1)['status'] !== 'completed' || $thirdProvisionCalls !== 1) {
            throw new RuntimeException('Provisionamento não reconciliou por consulta sem repetir POST.');
        }
        $fourth = app(CampaignRepository::class)->reserveExistingCommunity(300, 1, '44556677@g.us');
        $welcomePutCalls = 0;
        $welcomeStored = false;
        $fourthWorkflow = new CampaignCommunityImportWorkflow(
            new CampaignCommunityImportService(
                static fn (): array => ['status' => 'completed', 'communityId' => '44556677@g.us', 'warnings' => []],
                static fn (): array => ['inviteUrl' => 'https://chat.whatsapp.com/Fourthabc123'],
                static fn (): array => ['status' => 'completed', 'communityId' => '44556677@g.us', 'warnings' => []],
            ),
            static function (array $row, int $campaignId, int $userId, string $invite): void {
                app(CampaignRepository::class)->activateReservedCommunity(
                    (int) $row['instance_id'],
                    $campaignId,
                    $userId,
                    (string) $row['community_id'],
                    $invite
                );
            },
            static fn (): array => ['target_count' => 0, 'confirmed' => 0, 'failed' => 0],
            static fn (): array => ['target_count' => 0, 'confirmed' => 0, 'unknown' => 0],
            static function () use (&$welcomePutCalls, &$welcomeStored): never {
                $welcomePutCalls++;
                $welcomeStored = true;
                throw new RuntimeException('Resposta PUT perdida');
            },
            static function () use (&$welcomeStored): bool {
                return $welcomeStored;
            }
        );
        if ($fourthWorkflow->execute($fourth, 300, 1)['status'] !== 'pending_confirmation'
            || $welcomePutCalls !== 1
            || $fourthWorkflow->status($fourth, 300, 1)['status'] !== 'pending_confirmation'
            || $fourthWorkflow->execute($fourth, 300, 1)['status'] !== 'completed'
            || $welcomePutCalls !== 1) {
            throw new RuntimeException('Resposta incerta de boas-vindas repetiu a configuração externa.');
        }
        // Rate-limit pause rejected the POST before the connector ledger saw the key: status is 404.
        $fifth = app(CampaignRepository::class)->reserveExistingCommunity(300, 1, '55667788@g.us');
        $fifthPosts = 0;
        $fifthLedger = null;
        $fifthNotFound = false;
        $fifthWorkflow = new CampaignCommunityImportWorkflow(
            new CampaignCommunityImportService(
                static function () use (&$fifthPosts, &$fifthLedger): ?array {
                    $fifthPosts++;
                    if ($fifthPosts === 1) {
                        return null;
                    } // rejected by the safety pause; nothing recorded
                    return $fifthLedger = ['status' => 'completed', 'communityId' => '55667788@g.us', 'warnings' => []];
                },
                static fn (): array => ['inviteUrl' => 'https://chat.whatsapp.com/Fifthabc1234'],
                static function () use (&$fifthLedger, &$fifthNotFound): ?array {
                    $fifthNotFound = $fifthLedger === null;
                    return $fifthLedger;
                },
                static function () use (&$fifthNotFound): bool {
                    return $fifthNotFound;
                },
            ),
            static function (array $row, int $campaignId, int $userId, string $invite): void {
                app(CampaignRepository::class)->activateReservedCommunity(
                    (int) $row['instance_id'],
                    $campaignId,
                    $userId,
                    (string) $row['community_id'],
                    $invite
                );
            },
            static fn (): array => ['target_count' => 0, 'confirmed' => 0, 'failed' => 0],
            static fn (): array => ['target_count' => 0, 'confirmed' => 0, 'unknown' => 0],
            static fn (): null => null
        );
        if ($fifthWorkflow->execute($fifth, 300, 1)['status'] !== 'pending_confirmation' || $fifthPosts !== 1
            || CampaignCommunityImportWorkflow::pendingForCampaign(300, 1) === []) {
            throw new RuntimeException('Importação rejeitada antes do conector não ficou pendente para retomada.');
        }
        if ($fifthWorkflow->execute($fifth, 300, 1)['status'] !== 'completed' || $fifthPosts !== 2) {
            throw new RuntimeException('Importação nunca iniciada não foi reenviada uma única vez com a mesma chave.');
        }
        if ($fifthWorkflow->execute($fifth, 300, 1)['status'] !== 'completed' || $fifthPosts !== 2) {
            throw new RuntimeException('Importação concluída foi reenviada.');
        }
        // Original: Importação durável: falha entre WhatsApp e banco, retomada e status sem envio OK

        // As conferências acima lançam RuntimeException se o comportamento do original não se mantiver.
        $this->addToAssertionCount(1);
    }
}
