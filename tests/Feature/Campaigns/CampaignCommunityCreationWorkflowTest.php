<?php

declare(strict_types=1);

namespace Tests\Feature\Campaigns;

use App\Domain\Campaigns\CampaignCommunityCreationService;
use App\Domain\Campaigns\CampaignCommunityCreationWorkflow;
use App\Domain\Campaigns\CampaignRepository;
use App\Domain\Campaigns\Support\CampaignDb;
use App\Domain\Media\ManagedMedia;
use DomainException;
use LogicException;
use PDOException;
use RuntimeException;
use Tests\Support\CampaignFixtures;
use Tests\Support\TruncatesDatabase;
use Tests\TestCase;

/**
 * Porte de tests/campaign_community_creation_workflow_smoke.php do original.
 */
final class CampaignCommunityCreationWorkflowTest extends TestCase
{
    use CampaignFixtures;
    use TruncatesDatabase;

    public function testOriginalScenario(): void
    {



        $pdo = CampaignDb::connection();
        $pdo->exec("INSERT INTO users (id,email,password_hash,email_verified_at,plan_code) VALUES (1,'owner@example.test','x',CURRENT_TIMESTAMP,'plus')");
        $pdo->exec("INSERT INTO clients (id,user_id,name) VALUES (10,1,'Permitido')");
        $this->legacyOrganizations();
        $pdo->exec("INSERT INTO whatsapp_accounts (id,client_id,connection_id,display_name,phone_number,connection_status) "
            . "VALUES (100,10,'allowed','Principal','5511999999999','connected')");
        $pdo->exec("INSERT INTO campaigns (id,client_id,whatsapp_account_id,name,message_text,status,structure_type,community_name) "
            . "VALUES (300,10,100,'Teste','Mensagem','draft','community','Modelo')");
        $initial = app(CampaignRepository::class)->beginCommunityCreation(300, 1, 'Modelo', 'Descrição');
        $posts = 0;
        $gets = 0;
        $welcome = 0;
        $remote = new CampaignCommunityCreationService(
            static function () use (&$posts): array {
                $posts++;
                return ['status' => 'created', 'communityId' => '12345678@g.us'];
            },
            static function () use (&$gets): array {
                $gets++;
                return ['status' => 'created', 'communityId' => '12345678@g.us'];
            },
        );
        $workflow = new CampaignCommunityCreationWorkflow(
            $remote,
            static fn (): array => ['inviteUrl' => 'https://chat.whatsapp.com/Initialabc123'],
            static function (array $row, int $userId): void {
                $campaignId = (int) $row['campaign_id'];
                if ($row['operation_kind'] === 'initial') {
                    $status = CampaignDb::connection()->query('SELECT status FROM campaigns WHERE id = 300')->fetchColumn();
                    if ($status === 'active') {
                        return;
                    }
                    app(CampaignRepository::class)->activateCommunity(
                        $campaignId,
                        $userId,
                        (string) $row['external_community_jid'],
                        (string) $row['invite_url']
                    );
                } else {
                    app(CampaignRepository::class)->activateReservedCommunity(
                        (int) $row['instance_id'],
                        $campaignId,
                        $userId,
                        (string) $row['external_community_jid'],
                        (string) $row['invite_url']
                    );
                }
            },
            static fn (): array => ['target_count' => 0, 'confirmed' => 0, 'failed' => 0],
            static fn (): array => ['target_count' => 0, 'confirmed' => 0, 'unknown' => 0],
            static function () use (&$welcome): void {
                $welcome++;
            },
            static fn (): bool => false
        );
        $payload = ['communityName' => 'Modelo #1', 'communityDescription' => 'Descrição', 'picturePath' => null,
            'generalChatEnabled' => false, 'settings' => ['locked' => true]];
        try {
            $workflow->begin(300, 1, 'initial', $initial, [...$payload,
                'picturePath' => 'C:\\obsolete\\storage\\campaign-community-uploads\\missing-' . bin2hex(random_bytes(8)) . '.jpg']);
            throw new RuntimeException('Imagem ausente foi aceita.');
        } catch (DomainException) {
        }
        if ((int) $pdo->query('SELECT COUNT(*) FROM campaign_community_creation_operations')->fetchColumn() !== 0
            || $posts !== 0) {
            throw new RuntimeException('Validação da mídia ocorreu depois da intenção/transporte.');
        }
        $picture = app(ManagedMedia::class)->stageImageBytes(base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+jrZkAAAAASUVORK5CYII=', true), 'campaign-community-uploads');
        $payload['picturePath'] = 'C:\\obsolete\\storage\\campaign-community-uploads\\' . basename($picture);
        $id = $workflow->begin(300, 1, 'initial', $initial, $payload);
        if (json_decode((string) $pdo->query('SELECT payload_json FROM campaign_community_creation_operations WHERE id = ' . $id)->fetchColumn(), true)['picturePath'] !== realpath($picture)) {
            throw new RuntimeException('Caminho legado não foi resolvido antes de persistir a intenção.');
        }
        if ($workflow->begin(300, 1, 'initial', $initial, $payload) !== $id) {
            throw new RuntimeException('Identidade inicial não foi preservada.');
        }
        $canonicalPayload = (string) $pdo->query('SELECT payload_json FROM campaign_community_creation_operations WHERE id = ' . $id)->fetchColumn();
        $legacyPayload = [...$payload, 'creationKey' => $initial['creation_key']];
        $pdo->prepare('UPDATE campaign_community_creation_operations SET payload_json = ? WHERE id = ?')
            ->execute([json_encode($legacyPayload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE), $id]);
        unlink($picture);
        if ($workflow->begin(300, 1, 'initial', $initial, $payload) !== $id || $posts !== 0) {
            throw new RuntimeException('Replay histórico tentou resolver mídia ausente ou substituiu a intenção.');
        }
        $pdo->prepare('UPDATE campaign_community_creation_operations SET payload_json = ? WHERE id = ?')->execute([$canonicalPayload, $id]);
        $payload = json_decode($canonicalPayload, true, 32, JSON_THROW_ON_ERROR);
        if ($workflow->begin(300, 1, 'initial', $initial, $payload) !== $id || $posts !== 0) {
            throw new RuntimeException('Replay canônico dependeu da disponibilidade da mídia.');
        }
        try {
            $workflow->begin(300, 1, 'initial', $initial, [...$payload, 'communityName' => 'Divergente']);
            throw new RuntimeException('Replay divergente foi aceito.');
        } catch (DomainException) {
        }
        $this->failingTrigger('reject_creation_link', 'INSERT', 'campaign_community_instances', null, 'simulated link failure');
        try {
            $workflow->execute($id, 300, 1);
            throw new RuntimeException('Falha de vínculo foi ignorada.');
        } catch (PDOException) {
        }
        if ($posts !== 1 || $workflow->status($id, 300, 1)['status'] !== 'pending_confirmation'
            || (string) $pdo->query('SELECT status FROM campaigns WHERE id = 300')->fetchColumn() !== 'creating') {
            throw new RuntimeException('Falha parcial perdeu a identidade ou confirmou campanha prematuramente.');
        }
        if ((int) (CampaignCommunityCreationWorkflow::pendingForCampaign(300, 1)[0]['id'] ?? 0) !== $id
            || CampaignCommunityCreationWorkflow::pendingForCampaign(300, 999) !== [] || $posts !== 1) {
            throw new RuntimeException('Lista de reconciliação não isolou o usuário ou iniciou novo POST.');
        }
        $this->dropFailingTrigger('reject_creation_link', 'campaign_community_instances');
        if ($workflow->execute($id, 300, 1)['status'] !== 'completed' || $posts !== 1 || $gets !== 0 || $welcome !== 1) {
            throw new RuntimeException('Retomada da criação repetiu POST ou não concluiu as etapas internas.');
        }
        $workflow->execute($id, 300, 1);
        if ($posts !== 1 || $welcome !== 1) {
            throw new RuntimeException('Criação concluída repetiu efeitos externos.');
        }
        $pdo->prepare("UPDATE campaign_community_creation_operations SET progress = 'linked' WHERE id = ?")->execute([$id]);
        foreach (['create', 'import'] as $action) {
            try {
                if ($action === 'create') {
                    app(CampaignRepository::class)->reserveNextCommunity(300, 1);
                } else {
                    app(CampaignRepository::class)->reserveExistingCommunity(300, 1, '44556677@g.us');
                }
                throw new RuntimeException('Nova operação iniciou com criação principal incompleta.');
            } catch (LogicException $error) {
                if ($error->getMessage() === 'Nova operação iniciou com criação principal incompleta.') {
                    throw $error;
                }
            }
        }
        $pdo->prepare("UPDATE campaign_community_creation_operations SET progress = 'completed' WHERE id = ?")->execute([$id]);

        $additional = app(CampaignRepository::class)->reserveNextCommunity(300, 1);
        $additionalPosts = 0;
        $additionalGets = 0;
        $additionalRemote = new CampaignCommunityCreationService(
            static function () use (&$additionalPosts): ?array {
                $additionalPosts++;
                return null;
            },
            static function () use (&$additionalGets): array {
                $additionalGets++;
                return ['status' => 'created', 'communityId' => '87654321@g.us'];
            }
        );
        $nextWorkflow = new CampaignCommunityCreationWorkflow(
            $additionalRemote,
            static fn (): array => ['inviteUrl' => 'https://chat.whatsapp.com/Secondabc123'],
            static function (array $row, int $userId): void {
                app(CampaignRepository::class)->activateReservedCommunity(
                    (int) $row['instance_id'],
                    (int) $row['campaign_id'],
                    $userId,
                    (string) $row['external_community_jid'],
                    (string) $row['invite_url']
                );
            },
            static fn (): array => ['target_count' => 0, 'confirmed' => 0, 'failed' => 0],
            static fn (): array => ['target_count' => 0, 'confirmed' => 0, 'unknown' => 0],
            static function () use (&$welcome): void {
                $welcome++;
            },
            static fn (): bool => false
        );
        $nextPayload = ['communityName' => $additional['community_name'], 'communityDescription' => '',
            'picturePath' => null, 'generalChatEnabled' => false, 'settings' => []];
        $nextId = $nextWorkflow->begin(300, 1, 'additional', $additional, $nextPayload);
        if ($nextWorkflow->execute($nextId, 300, 1)['status'] !== 'completed'
            || $additionalPosts !== 1 || $additionalGets !== 1 || $welcome !== 2
            || $nextWorkflow->status($nextId, 300, 1)['status'] !== 'completed') {
            throw new RuntimeException('Criação adicional não concluiu a operação durável.');
        }
        $pdo->prepare("UPDATE campaign_community_creation_operations SET progress = 'linked' WHERE id = ?")->execute([$nextId]);
        if (app(CampaignRepository::class)->activeCommunityInstancesForBroadcast(300, 1, [(int) $additional['instance_id']]) !== []
            || app(CampaignRepository::class)->removeCommunityFromCampaign((int) $additional['instance_id'], 300, 1)) {
            throw new RuntimeException('Comunidade com provisionamento pendente foi enviada ou desvinculada.');
        }
        $pdo->prepare("UPDATE campaign_community_creation_operations SET progress = 'completed' WHERE id = ?")->execute([$nextId]);
        $uncertain = app(CampaignRepository::class)->reserveNextCommunity(300, 1);
        $uncertainPosts = 0;
        $uncertainGets = 0;
        $remoteConfirmed = false;
        $uncertainRemote = new CampaignCommunityCreationService(
            static function () use (&$uncertainPosts): ?array {
                $uncertainPosts++;
                return null;
            },
            static function () use (&$uncertainGets, &$remoteConfirmed): array {
                $uncertainGets++;
                return $remoteConfirmed
                    ? ['status' => 'created', 'communityId' => '99887766@g.us']
                    : ['status' => 'uncertain', 'communityId' => null];
            }
        );
        $uncertainWorkflow = new CampaignCommunityCreationWorkflow(
            $uncertainRemote,
            static fn (): array => ['inviteUrl' => 'https://chat.whatsapp.com/Thirdabc123'],
            static function (array $row, int $userId): void {
                app(CampaignRepository::class)->activateReservedCommunity(
                    (int) $row['instance_id'],
                    (int) $row['campaign_id'],
                    $userId,
                    (string) $row['external_community_jid'],
                    (string) $row['invite_url']
                );
            },
            static fn (): array => ['target_count' => 0, 'confirmed' => 0, 'failed' => 0],
            static fn (): array => ['target_count' => 0, 'confirmed' => 0, 'unknown' => 0],
            static function () use (&$welcome): void {
                $welcome++;
            },
            static fn (): bool => false
        );
        $uncertainPayload = ['communityName' => $uncertain['community_name'], 'communityDescription' => '',
            'picturePath' => null, 'generalChatEnabled' => false, 'settings' => []];
        $uncertainId = $uncertainWorkflow->begin(300, 1, 'additional', $uncertain, $uncertainPayload);
        if ($uncertainWorkflow->execute($uncertainId, 300, 1)['status'] !== 'pending_confirmation'
            || $uncertainWorkflow->status($uncertainId, 300, 1)['status'] !== 'pending_confirmation'
            || $uncertainPosts !== 1) {
            throw new RuntimeException('Resposta incerta foi repetida ou consulta iniciou criação.');
        }
        $remoteConfirmed = true;
        if ($uncertainWorkflow->execute($uncertainId, 300, 1)['status'] !== 'completed'
            || $uncertainPosts !== 1 || $welcome !== 3 || $uncertainGets < 2) {
            throw new RuntimeException('Reconciliação após resposta incerta repetiu o POST de criação.');
        }
        // A coluna deleted_at e a tabela mcp_community_provision_requests já existem no esquema consolidado.
        $retiredReservation = app(CampaignRepository::class)->reserveNextCommunity(300, 1);
        $retiredPayload = [...$uncertainPayload,'communityName' => $retiredReservation['community_name']];
        $remoteConfirmed = false;
        $retiredId = $uncertainWorkflow->begin(300, 1, 'additional', $retiredReservation, $retiredPayload);
        $uncertainWorkflow->execute($retiredId, 300, 1);
        $beforePosts = $uncertainPosts;
        $saved = $pdo->query('SELECT * FROM campaign_community_creation_operations WHERE id='.$retiredId)->fetch();
        $payloadHash = hash('sha256', $saved['payload_json']);
        $this->failingTrigger('reject_retirement_audit', 'INSERT', 'security_audit_log', "NEW.event_name = 'campaign_community_creation_retired_uncertain'", 'simulated audit failure');
        try {
            CampaignCommunityCreationWorkflow::retireUncertain($retiredId, 300, 1, $retiredReservation['creation_key'], $payloadHash, 'owner-test-decision');
            throw new RuntimeException('Falha de auditoria foi ignorada.');
        } catch (PDOException) {
        }
        if ($pdo->query('SELECT progress FROM campaign_community_creation_operations WHERE id='.$retiredId)->fetchColumn() !== 'external_in_flight') {
            throw new RuntimeException('Falha de auditoria liberou a reserva.');
        }
        $this->dropFailingTrigger('reject_retirement_audit', 'security_audit_log');
        $closed = CampaignCommunityCreationWorkflow::retireUncertain($retiredId, 300, 1, $retiredReservation['creation_key'], $payloadHash, 'owner-test-decision');
        if ($closed['original_result'] !== 'uncertain' || $closed['external_actions'] !== 0) {
            throw new RuntimeException('Encerramento apresentou resultado externo falso.');
        }
        $uncertainWorkflow->execute($retiredId, 300, 1);
        $uncertainWorkflow->reconcileExternalOnly($retiredId, 300, 1);
        CampaignCommunityCreationWorkflow::retireUncertain($retiredId, 300, 1, $retiredReservation['creation_key'], $payloadHash, 'owner-test-decision');
        if ($uncertainPosts !== $beforePosts || $uncertainWorkflow->status($retiredId, 300, 1)['status'] !== 'administratively_closed') {
            throw new RuntimeException('Encerramento ou replay repetiu criação.');
        }
        $nextReservation = app(CampaignRepository::class)->reserveNextCommunity(300, 1);
        if ($nextReservation['creation_key'] === $retiredReservation['creation_key'] || (int)$nextReservation['sequence'] <= (int)$retiredReservation['sequence']) {
            throw new RuntimeException('Nova criação reutilizou a identidade aposentada.');
        }
        try {
            CampaignCommunityCreationWorkflow::retireUncertain($retiredId, 300, 1, $retiredReservation['creation_key'], str_repeat('0', 64), 'owner-test-decision');
            throw new RuntimeException('Snapshot divergente aceito.');
        } catch (DomainException) {
        }
        // Original: Criação durável: mídia, retomada, encerramento administrativo e identidade antiga sem retry OK

        // As conferências acima lançam RuntimeException se o comportamento do original não se mantiver.
        $this->addToAssertionCount(1);
    }
}
