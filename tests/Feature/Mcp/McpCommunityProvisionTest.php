<?php

declare(strict_types=1);

namespace Tests\Feature\Mcp;

use App\Domain\Campaigns\CampaignCommunityCreationService;
use App\Domain\Campaigns\CampaignCommunityCreationWorkflow;
use App\Domain\Campaigns\CampaignCommunityImportService;
use App\Domain\Campaigns\CampaignCommunityImportWorkflow;
use App\Domain\Campaigns\CampaignRepository;
use App\Domain\Mcp\McpApprovals;
use App\Domain\Mcp\McpAuthorizationRepository;
use App\Domain\Mcp\McpCommunityProvisionTools;
use App\Domain\Mcp\McpScopes;
use App\Domain\Mcp\McpTokenContext;
use App\Support\LegacyDb;
use DomainException;
use InvalidArgumentException;
use LogicException;
use RuntimeException;
use Tests\Support\CampaignFixtures;
use Tests\Support\TruncatesDatabase;
use Tests\TestCase;

/**
 * Porte de tests/mcp_community_provision_smoke.php do original.
 */
final class McpCommunityProvisionTest extends TestCase
{
    use CampaignFixtures;
    use TruncatesDatabase;

    public function testOriginalScenario(): void
    {
        config(['grupizo.legacy_env.MCP_WRITE_APPROVALS_ENABLED' => '1']);
        config(['grupizo.legacy_env.MCP_WRITE_COMMUNITY_CREATE_ENABLED' => '1']);
        config(['grupizo.legacy_env.MCP_WRITE_COMMUNITY_IMPORT_ENABLED' => '1']);


        $pdo = LegacyDb::connection();
        $pdo->exec("INSERT INTO users (id,email,password_hash,email_verified_at,plan_code) VALUES (1,'community-mcp@example.test','x',CURRENT_TIMESTAMP,'plus')");
        $pdo->exec("INSERT INTO clients (id,user_id,name) VALUES (10,1,'Permitido'),(20,1,'Restrito')");
        $this->legacyOrganizations();
        $pdo->exec("INSERT INTO whatsapp_accounts (id,client_id,connection_id,display_name,phone_number,connection_status) VALUES (100,10,'allowed','Principal','5511999999999','connected'),(200,20,'restricted','Outro','5511888888888','connected')");
        $pdo->exec("INSERT INTO campaigns (id,client_id,whatsapp_account_id,name,message_text,status,structure_type,community_name,community_description) VALUES (300,10,100,'Teste','','draft','community','Modelo','Descrição'),(400,20,200,'Outro','','draft','community','Outro','')");

        $check = static function (bool $condition, string $message): void {
            if (!$condition) {
                throw new RuntimeException($message);
            }
        };
        $denied = static function (callable $action): void {
            try {
                $action();
            } catch (DomainException|InvalidArgumentException|LogicException) {
                return;
            }
            throw new RuntimeException('Operação não autorizada foi aceita.');
        };
        $repo = new McpAuthorizationRepository($pdo);
        $readGrant = $repo->create(1, 'https://test.example/community-read', 'Leitura', [10], [McpScopes::READ_GROUPS]);
        $readTools = new McpCommunityProvisionTools(new McpTokenContext(1, $readGrant, $repo, [McpScopes::READ_GROUPS]));
        $denied(fn () => $readTools->createPrepare(10, 300, 'create-read'));
        $grant = $repo->create(
            1,
            'https://test.example/community-write',
            'Comunidades',
            [10],
            [McpScopes::CREATE_COMMUNITIES, McpScopes::IMPORT_COMMUNITIES]
        );
        $tools = new McpCommunityProvisionTools(
            new McpTokenContext(
                1,
                $grant,
                $repo,
                [McpScopes::CREATE_COMMUNITIES, McpScopes::IMPORT_COMMUNITIES]
            ),
            static fn (): array => [['communityId' => '11223344@g.us']]
        );
        $denied(fn () => $tools->createPrepare(20, 400, 'create-other'));
        $prepared = $tools->createPrepare(10, 300, 'community-create-0001');
        $check(
            $prepared['operation_kind'] === 'initial'
            && (int) $pdo->query('SELECT COUNT(*) FROM mcp_community_provision_requests')->fetchColumn() === 0,
            'Preparação reservou ou criou Comunidade.'
        );
        $denied(fn () => $tools->create(10, 300, $prepared['expected_state'], 'initial', $prepared['approval_id']));
        app(McpApprovals::class)->decide($prepared['approval_id'], 1, true);
        $changed = $prepared['expected_state'];
        $changed['community_name'] = 'Outro modelo';
        $denied(fn () => $tools->create(10, 300, $changed, 'initial', $prepared['approval_id']));
        $queued = $tools->create(10, 300, $prepared['expected_state'], 'initial', $prepared['approval_id']);
        $check(
            $queued['status'] === 'queued' && $tools->status(10, $prepared['approval_id']) === $queued
            && (string) $pdo->query('SELECT status FROM campaigns WHERE id = 300')->fetchColumn() === 'draft',
            'Intenção ou status executou operação externa.'
        );
        $check(
            $tools->create(10, 300, $prepared['expected_state'], 'initial', $prepared['approval_id']) === $queued,
            'Repetição não reutilizou a intenção.'
        );
        $denied(fn () => $tools->create(10, 400, $prepared['expected_state'], 'initial', $prepared['approval_id']));
        $posts = 0;
        $workflow = new CampaignCommunityCreationWorkflow(
            new CampaignCommunityCreationService(
                static function () use (&$posts): array {
                    $posts++;
                    return ['status' => 'created', 'communityId' => '12345678@g.us'];
                },
                static fn (): array => ['status' => 'created', 'communityId' => '12345678@g.us']
            ),
            static fn (): array => ['inviteUrl' => 'https://chat.whatsapp.com/McpInitialabc123'],
            static function (array $row, int $userId): void {
                app(CampaignRepository::class)->activateCommunity(
                    (int) $row['campaign_id'],
                    $userId,
                    (string) $row['external_community_jid'],
                    (string) $row['invite_url']
                );
            },
            static fn (): array => ['target_count' => 0, 'confirmed' => 0, 'failed' => 0],
            static fn (): array => ['target_count' => 0, 'confirmed' => 0, 'unknown' => 0],
            static fn (): null => null,
            static fn (): bool => false
        );
        $done = McpCommunityProvisionTools::processOne($prepared['approval_id'], $workflow);
        $check($done['status'] === 'completed' && $posts === 1
            && $tools->status(10, $prepared['approval_id'])['status'] === 'completed'
            && McpCommunityProvisionTools::processOne($prepared['approval_id'], $workflow)['status'] === 'completed'
            && $posts === 1, 'Worker não concluiu uma única criação pelo fluxo do painel.');
        $importPrepared = $tools->importPrepare(10, 300, '11223344@g.us', 'community-import-0001');
        app(McpApprovals::class)->decide($importPrepared['approval_id'], 1, true);
        $importQueued = $tools->import(
            10,
            300,
            '11223344@g.us',
            $importPrepared['expected_state'],
            $importPrepared['approval_id']
        );
        $check(
            $importQueued['status'] === 'queued' && $tools->status(10, $importPrepared['approval_id'])['status'] === 'queued',
            'Preparação ou consulta da importação modificou o WhatsApp.'
        );
        $updates = 0;
        $importWorkflow = new CampaignCommunityImportWorkflow(
            new CampaignCommunityImportService(
                static function () use (&$updates): array {
                    $updates++;
                    return ['status' => 'completed', 'communityId' => '11223344@g.us', 'warnings' => []];
                },
                static fn (): array => ['inviteUrl' => 'https://chat.whatsapp.com/McpImportabc123'],
                static fn (): array => ['status' => 'completed', 'communityId' => '11223344@g.us', 'warnings' => []]
            ),
            static function (array $reserved, int $campaignId, int $userId, string $invite): void {
                app(CampaignRepository::class)->activateReservedCommunity(
                    (int) $reserved['instance_id'],
                    $campaignId,
                    $userId,
                    (string) $reserved['community_id'],
                    $invite
                );
            },
            static fn (): array => ['target_count' => 0, 'confirmed' => 0, 'failed' => 0],
            static fn (): array => ['target_count' => 0, 'confirmed' => 0, 'unknown' => 0],
            static fn (): null => null,
            static fn (): bool => false
        );
        $importDone = McpCommunityProvisionTools::processOne(
            $importPrepared['approval_id'],
            null,
            $importWorkflow,
            static fn (): array => [['communityId' => '11223344@g.us']]
        );
        $check($importDone['status'] === 'completed' && $updates === 1
            && McpCommunityProvisionTools::processOne($importPrepared['approval_id'], null, $importWorkflow)['status'] === 'completed'
            && $updates === 1, 'Importação MCP repetiu WhatsApp ou não concluiu o vínculo.');
        $uncertainTools = new McpCommunityProvisionTools(
            new McpTokenContext(
                1,
                $grant,
                $repo,
                [McpScopes::CREATE_COMMUNITIES, McpScopes::IMPORT_COMMUNITIES]
            ),
            static fn (): array => [['communityId' => '22334455@g.us']]
        );
        $uncertainPrepared = $uncertainTools->importPrepare(10, 300, '22334455@g.us', 'community-uncertain-0001');
        app(McpApprovals::class)->decide($uncertainPrepared['approval_id'], 1, true);
        $uncertainTools->import(10, 300, '22334455@g.us', $uncertainPrepared['expected_state'], $uncertainPrepared['approval_id']);
        $preReserved = app(CampaignRepository::class)->reserveExistingCommunity(300, 1, '22334455@g.us');
        $uncertainUpdates = 0;
        $remoteConfirmed = false;
        $uncertainWorkflow = new CampaignCommunityImportWorkflow(
            new CampaignCommunityImportService(
                static function () use (&$uncertainUpdates): ?array {
                    $uncertainUpdates++;
                    return null;
                },
                static fn (): array => ['inviteUrl' => 'https://chat.whatsapp.com/McpUncertainabc123'],
                static function () use (&$remoteConfirmed): array {
                    return ['status' => $remoteConfirmed ? 'completed' : 'uncertain',
                        'communityId' => '22334455@g.us', 'warnings' => []];
                }
            ),
            static function (array $reserved, int $campaignId, int $userId, string $invite): void {
                app(CampaignRepository::class)->activateReservedCommunity(
                    (int) $reserved['instance_id'],
                    $campaignId,
                    $userId,
                    (string) $reserved['community_id'],
                    $invite
                );
            },
            static fn (): array => ['target_count' => 0, 'confirmed' => 0, 'failed' => 0],
            static fn (): array => ['target_count' => 0, 'confirmed' => 0, 'unknown' => 0],
            static fn (): null => null,
            static fn (): bool => false
        );
        $pending = McpCommunityProvisionTools::processOne(
            $uncertainPrepared['approval_id'],
            null,
            $uncertainWorkflow,
            static fn (): array => [['communityId' => '22334455@g.us']]
        );
        $check(
            $pending['status'] === 'pending_confirmation' && $uncertainUpdates === 1
            && $uncertainTools->status(10, $uncertainPrepared['approval_id'])['status'] === 'pending_confirmation'
            && McpCommunityProvisionTools::processOne($uncertainPrepared['approval_id'], null, $uncertainWorkflow)['status'] === 'pending_confirmation'
            && $uncertainUpdates === 1
            && $preReserved['creation_key'] === json_decode((string) $pdo->query("SELECT reservation_json FROM mcp_community_provision_requests WHERE approval_id = '" . $uncertainPrepared['approval_id'] . "'")->fetchColumn(), true)['creation_key'],
            'Retomada da importação incerta perdeu reserva, repetiu POST ou status teve efeito externo.'
        );
        $remoteConfirmed = true;
        $pdo->exec("UPDATE campaign_community_instances SET import_progress = 'remote_in_flight' WHERE id = " . (int) $preReserved['instance_id']);
        config(['grupizo.legacy_env.MCP_WRITE_COMMUNITY_IMPORT_ENABLED' => '0']);
        $readOnlyReconcile = McpCommunityProvisionTools::processOne(
            $uncertainPrepared['approval_id'],
            null,
            $uncertainWorkflow
        );
        $check(
            $readOnlyReconcile['status'] === 'pending_confirmation'
            && $readOnlyReconcile['progress'] === 'external_confirmed' && $uncertainUpdates === 1,
            'Flag desligada impediu consulta segura ou iniciou nova importação externa.'
        );
        config(['grupizo.legacy_env.MCP_WRITE_COMMUNITY_IMPORT_ENABLED' => '1']);
        $check(McpCommunityProvisionTools::processOne($uncertainPrepared['approval_id'], null, $uncertainWorkflow)['status'] === 'completed'
            && $uncertainUpdates === 1, 'Reconciliação da importação repetiu atualização externa.');
        $pdo->exec("INSERT INTO campaigns (id,client_id,whatsapp_account_id,name,message_text,status,structure_type,community_name,community_description) VALUES (301,10,100,'Recuperação','','draft','community','Modelo','Descrição')");
        $restart = $tools->createPrepare(10, 301, 'community-restart-0001');
        app(McpApprovals::class)->decide($restart['approval_id'], 1, true);
        $tools->create(10, 301, $restart['expected_state'], 'initial', $restart['approval_id']);
        $key = substr(hash('sha256', $restart['approval_id']), 0, 32);
        app(CampaignRepository::class)->beginCommunityCreation(301, 1, 'Modelo', 'Descrição', $key);
        $restartPosts = 0;
        $restartWorkflow = new CampaignCommunityCreationWorkflow(
            new CampaignCommunityCreationService(
                static function () use (&$restartPosts): array {
                    $restartPosts++;
                    return ['status' => 'created', 'communityId' => '99887766@g.us'];
                },
                static fn (): array => ['status' => 'created', 'communityId' => '99887766@g.us']
            ),
            static fn (): array => ['inviteUrl' => 'https://chat.whatsapp.com/McpRestartabc123'],
            static function (array $row, int $userId): void {
                app(CampaignRepository::class)->activateCommunity(
                    (int) $row['campaign_id'],
                    $userId,
                    (string) $row['external_community_jid'],
                    (string) $row['invite_url']
                );
            },
            static fn (): array => ['target_count' => 0, 'confirmed' => 0, 'failed' => 0],
            static fn (): array => ['target_count' => 0, 'confirmed' => 0, 'unknown' => 0],
            static fn (): null => null,
            static fn (): bool => false
        );
        $recovered = McpCommunityProvisionTools::processOne($restart['approval_id'], $restartWorkflow);
        $check(
            $recovered['status'] === 'completed' && $restartPosts === 1
            && (string) $pdo->query('SELECT creation_key FROM campaigns WHERE id = 301')->fetchColumn() === $key,
            'Reinício entre reserva e persistência da intenção perdeu a identidade da criação.'
        );
        $pdo->exec("INSERT INTO campaigns (id,client_id,whatsapp_account_id,name,message_text,status,structure_type,community_name,community_description) VALUES (303,10,100,'Consulta externa','','draft','community','Modelo','Descrição')");
        $inspectPrepared = $tools->createPrepare(10, 303, 'community-inspect-0001');
        app(McpApprovals::class)->decide($inspectPrepared['approval_id'], 1, true);
        $tools->create(10, 303, $inspectPrepared['expected_state'], 'initial', $inspectPrepared['approval_id']);
        $inspectKey = substr(hash('sha256', $inspectPrepared['approval_id']), 0, 32);
        $inspectReserved = app(CampaignRepository::class)->beginCommunityCreation(303, 1, 'Modelo', 'Descrição', $inspectKey);
        $inspectPosts = 0;
        $inspectGets = 0;
        $inspectWorkflow = new CampaignCommunityCreationWorkflow(
            new CampaignCommunityCreationService(
                static function () use (&$inspectPosts): array {
                    $inspectPosts++;
                    throw new RuntimeException('POST indevido');
                },
                static function () use (&$inspectGets): array {
                    $inspectGets++;
                    return ['status' => 'created', 'communityId' => '88990011@g.us'];
                }
            ),
            static fn (): array => ['inviteUrl' => 'https://chat.whatsapp.com/McpInspectabc123'],
            static fn (): null => null,
            static fn (): array => ['target_count' => 0, 'confirmed' => 0, 'failed' => 0],
            static fn (): array => ['target_count' => 0, 'confirmed' => 0, 'unknown' => 0],
            static fn (): null => null,
            static fn (): bool => false
        );
        $inspectOperation = $inspectWorkflow->begin(
            303,
            1,
            'initial',
            $inspectReserved,
            ['name' => 'Modelo', 'description' => 'Descrição']
        );
        $pdo->exec("UPDATE campaign_community_creation_operations SET progress = 'external_in_flight' WHERE id = " . $inspectOperation);
        $pdo->prepare('UPDATE mcp_community_provision_requests SET workflow_operation_id = :operation_id, reservation_json = :reservation, status = :status WHERE approval_id = :id')
            ->execute(['operation_id' => $inspectOperation, 'reservation' => json_encode($inspectReserved),
                'status' => 'running', 'id' => $inspectPrepared['approval_id']]);
        config(['grupizo.legacy_env.MCP_WRITE_COMMUNITY_CREATE_ENABLED' => '0']);
        $inspected = McpCommunityProvisionTools::processOne($inspectPrepared['approval_id'], $inspectWorkflow);
        $check(
            $inspected['progress'] === 'external_confirmed' && $inspectGets === 1 && $inspectPosts === 0,
            'Flag desligada não reconciliou criação externa ou repetiu POST.'
        );
        config(['grupizo.legacy_env.MCP_WRITE_COMMUNITY_CREATE_ENABLED' => '1']);
        $pdo->exec("INSERT INTO campaigns (id,client_id,whatsapp_account_id,name,message_text,status,structure_type,community_name) VALUES (302,10,100,'Pausada','','draft','community','Modelo')");
        $blocked = $tools->createPrepare(10, 302, 'community-blocked-0001');
        app(McpApprovals::class)->decide($blocked['approval_id'], 1, true);
        $tools->create(10, 302, $blocked['expected_state'], 'initial', $blocked['approval_id']);
        config(['grupizo.legacy_env.MCP_WRITE_COMMUNITY_CREATE_ENABLED' => '0']);
        $check(
            McpCommunityProvisionTools::processOne($blocked['approval_id'])['status'] === 'queued'
            && (string) $pdo->query('SELECT status FROM campaigns WHERE id = 302')->fetchColumn() === 'draft',
            'Flag desligada permitiu criação externa pendente.'
        );
        config(['grupizo.legacy_env.MCP_WRITE_COMMUNITY_CREATE_ENABLED' => '1']);
        $check($repo->revoke($grant, 1), 'Revogação falhou.');
        $check(
            McpCommunityProvisionTools::processOne($blocked['approval_id'])['status'] === 'queued'
            && (string) $pdo->query('SELECT status FROM campaigns WHERE id = 302')->fetchColumn() === 'draft',
            'Revogação antes do worker permitiu reserva ou criação.'
        );
        $denied(fn () => $tools->status(10, $prepared['approval_id']));
        $check(
            (int) $pdo->query("SELECT COUNT(*) FROM security_audit_log WHERE event_name = 'mcp_community_provision_requested'")->fetchColumn() === 6,
            'Auditoria da intenção ausente.'
        );
        // Original: MCP community provisioning: aprovação, intenção durável, isolamento, revogação e GET-only OK

        // As conferências acima lançam exceção se o comportamento do original não se mantiver.
        $this->addToAssertionCount(1);
    }
}
