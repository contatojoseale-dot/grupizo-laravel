<?php

declare(strict_types=1);

namespace Tests\Feature\Mcp;

use App\Domain\Mcp\McpApprovals;
use App\Domain\Mcp\McpAuthorizationRepository;
use App\Domain\Mcp\McpGroupPhotoTools;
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
 * Porte de tests/mcp_photo_recovery_smoke.php do original.
 */
final class McpPhotoRecoveryTest extends TestCase
{
    use CampaignFixtures;
    use TruncatesDatabase;

    public function testOriginalScenario(): void
    {
        config(['grupizo.legacy_env.MCP_WRITE_APPROVALS_ENABLED' => '1']);
        config(['grupizo.legacy_env.MCP_WRITE_GROUP_PHOTO_ENABLED' => '1']);


        $pdo = LegacyDb::connection();
        $pdo->exec("INSERT INTO users (id,email,password_hash,email_verified_at) VALUES (1,'photo@example.test','x',CURRENT_TIMESTAMP)");
        $pdo->exec("INSERT INTO clients (id,user_id,name) VALUES (10,1,'Permitido'),(20,1,'Restrito')");
        $this->legacyOrganizations();
        $pdo->exec("INSERT INTO whatsapp_accounts (id,client_id,connection_id,display_name,phone_number,connection_status) VALUES (100,10,'test-a','A','5511999999999','connected'),(200,20,'test-b','B','5511888888888','connected')");
        $pdo->exec("INSERT INTO whatsapp_group_catalog (id,whatsapp_account_id,group_jid,entity_type,group_name,group_description,availability_status) VALUES (1,100,'10000000@g.us','group','Grupo','Descrição','active'),(2,100,'20000000@g.us','community','Comunidade','Descrição','active'),(3,200,'30000000@g.us','group','Restrito','Outro','active')");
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
        $readGrant = $repo->create(1, 'https://test.example/read-photo', 'Leitura', [10], [McpScopes::READ_GROUPS]);
        $grant = $repo->create(1, 'https://test.example/photo', 'Fotos', [10], [McpScopes::EDIT_GROUP_PHOTO]);
        $image = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+XlZkAAAAASUVORK5CYII=';
        $remote = ['10000000@g.us' => null, '20000000@g.us' => null];
        $posts = 0;
        $entities = static function (string $connection) use (&$remote): array {
            return ['groups' => [['groupId' => '10000000@g.us', 'name' => 'Grupo', 'description' => 'Descrição',
                    'pictureUrl' => $remote['10000000@g.us']]],
                'communities' => [['communityId' => '20000000@g.us', 'name' => 'Comunidade', 'description' => 'Descrição',
                    'pictureUrl' => $remote['20000000@g.us']]]];
        };
        $upload = static function (array $row) use (&$remote, &$posts): array {
            if (!McpGroupPhotoTools::dispatchAllowed((string) $row['connection_id'], (string) $row['approval_id'])) {
                throw new RuntimeException('Guard rejected valid dispatch');
            }
            $posts++;
            if (!is_file((string) $row['image_path'])) {
                throw new RuntimeException('Imagem privada ausente.');
            }
            $remote[$row['entity_jid']] = 'https://mmg.whatsapp.net/new-' . $posts;
            return ['status' => 'completed', 'entityId' => $row['entity_jid'], 'entityType' => $row['entity_type'],
                'operationKey' => $row['approval_id'], 'imageSha256' => $row['image_sha256']];
        };
        $tools = new McpGroupPhotoTools(
            new McpTokenContext(1, $grant, $repo, [McpScopes::EDIT_GROUP_PHOTO]),
            $entities,
            $upload,
            $upload,
            static fn (): ?array => null
        );
        $read = new McpGroupPhotoTools(
            new McpTokenContext(1, $readGrant, $repo, [McpScopes::READ_GROUPS]),
            $entities,
            $upload,
            $upload,
            static fn (): ?array => null
        );
        $server = \Mcp\Server::builder()->setServerInfo('Photo Test', '0.1.0')
            ->addTool([$tools, 'prepare'], name: 'grupizo_group_photo_prepare')
            ->addTool([$tools, 'update'], name: 'grupizo_group_photo_update')
            ->addTool([$tools, 'status'], name: 'grupizo_group_photo_status')->build();
        $check($server instanceof \Mcp\Server, 'SDK rejeitou o esquema das fotos.');
        $denied(fn () => $read->prepare(10, 1, $image, 'photo-read-0001'));
        $denied(fn () => $tools->prepare(20, 3, $image, 'photo-other-0001'));
        $denied(fn () => $tools->prepare(10, 1, base64_encode('not an image'), 'photo-invalid-0001'));
        $prepared = $tools->prepare(10, 1, $image, 'photo-group-0001');
        $check($posts === 0 && !McpGroupPhotoTools::hasBlockingIntent(1), 'Preparação enviou ou reservou foto.');
        $denied(fn () => $tools->update(10, 1, $prepared['expected_state'], $image, $prepared['approval_id']));
        app(McpApprovals::class)->decide($prepared['approval_id'], 1, true);
        $wrong = $prepared['expected_state'];
        $wrong['name'] = 'Outro';
        $denied(fn () => $tools->update(10, 1, $wrong, $image, $prepared['approval_id']));
        $queued = $tools->update(10, 1, $prepared['expected_state'], $image, $prepared['approval_id']);
        $check(
            $queued['status'] === 'queued' && $posts === 0 && McpGroupPhotoTools::hasBlockingIntent(1)
            && $tools->status(10, $prepared['approval_id'])['status'] === 'queued',
            'Intenção ou consulta disparou upload.'
        );
        $check(!McpGroupPhotoTools::dispatchAllowed('test-a', $prepared['approval_id']), 'Guard autorizou intenção ainda não iniciada.');
        $check(
            $tools->update(10, 1, $prepared['expected_state'], $image, $prepared['approval_id']) === $queued,
            'Repetição não reutilizou intenção.'
        );
        $done = McpGroupPhotoTools::processOne($prepared['approval_id'], $entities, $upload, $upload);
        $check($done['status'] === 'completed' && $posts === 1 && !McpGroupPhotoTools::hasBlockingIntent(1)
            && (string) $pdo->query('SELECT picture_url FROM whatsapp_group_catalog WHERE id = 1')->fetchColumn()
                === $remote['10000000@g.us'], 'Foto do grupo não foi confirmada uma única vez.');
        $check(McpGroupPhotoTools::processOne($prepared['approval_id'], $entities, $upload, $upload)['status'] === 'completed'
            && $posts === 1, 'Repetição do worker reenviou foto.');

        $community = $tools->prepare(10, 2, $image, 'photo-community-0001');
        app(McpApprovals::class)->decide($community['approval_id'], 1, true);
        $tools->update(10, 2, $community['expected_state'], $image, $community['approval_id']);
        $uncertainPosts = 0;
        $uncertainUpload = static function (array $row) use (&$uncertainPosts, &$remote): ?array {
            $uncertainPosts++;
            $remote[$row['entity_jid']] = 'https://mmg.whatsapp.net/possibly-updated';
            throw new RuntimeException('Resposta perdida após upload');
        };
        config(['grupizo.legacy_env.MCP_WRITE_GROUP_PHOTO_ENABLED' => '0']);
        $check(McpGroupPhotoTools::processOne($community['approval_id'], $entities, $uncertainUpload, $uncertainUpload)['status']
            === 'queued' && $uncertainPosts === 0, 'Flag desligada iniciou upload.');
        config(['grupizo.legacy_env.MCP_WRITE_GROUP_PHOTO_ENABLED' => '1']);
        $pending = McpGroupPhotoTools::processOne(
            $community['approval_id'],
            $entities,
            $uncertainUpload,
            $uncertainUpload,
            static fn (): ?array => null
        );
        $check(
            $pending['status'] === 'uncertain' && $uncertainPosts === 1
            && $tools->status(10, $community['approval_id'])['status'] === 'uncertain'
            && McpGroupPhotoTools::processOne(
                $community['approval_id'],
                $entities,
                $uncertainUpload,
                $uncertainUpload,
                static fn (): ?array => null
            )['status'] === 'uncertain' && $uncertainPosts === 1,
            'Resposta incerta foi confirmada sem prova ou upload foi repetido.'
        );
        config(['grupizo.legacy_env.MCP_WRITE_GROUP_PHOTO_ENABLED' => '0']);
        $check(
            McpGroupPhotoTools::processOne(
                $community['approval_id'],
                $entities,
                $uncertainUpload,
                $uncertainUpload,
                static fn (): ?array => null
            )['status'] === 'uncertain' && $uncertainPosts === 1,
            'Flag desligada impediu reconciliação ou repetiu upload.'
        );
        $check(!McpGroupPhotoTools::dispatchAllowed('test-a', $community['approval_id']), 'Guard ignorou flag desligada.');
        $stale = static fn (array $row): array => ['status' => 'completed', 'entityId' => $row['entity_jid'],
            'entityType' => $row['entity_type'], 'operationKey' => str_repeat('a', 48), 'imageSha256' => $row['image_sha256']];
        $check(McpGroupPhotoTools::processOne(
            $community['approval_id'],
            $entities,
            $uncertainUpload,
            $uncertainUpload,
            $stale
        )['status'] === 'uncertain', 'Resposta de outra identidade confirmou operação.');
        $acknowledged = static fn (array $row): array => ['status' => 'completed', 'entityId' => $row['entity_jid'],
            'entityType' => $row['entity_type'], 'operationKey' => $row['approval_id'], 'imageSha256' => $row['image_sha256']];
        $check(
            McpGroupPhotoTools::processOne(
                $community['approval_id'],
                $entities,
                $uncertainUpload,
                $uncertainUpload,
                $acknowledged
            )['status'] === 'completed' && $uncertainPosts === 1,
            'Consulta do ledger após resposta perdida não reconciliou com flag desligada.'
        );
        config(['grupizo.legacy_env.MCP_WRITE_GROUP_PHOTO_ENABLED' => '1']);
        $recovery = $tools->prepare(10, 1, $image, 'photo-recovery-0001');
        app(McpApprovals::class)->decide($recovery['approval_id'], 1, true);
        $tools->update(10, 1, $recovery['expected_state'], $image, $recovery['approval_id']);
        $this->failingTrigger('photo_audit_failure', 'INSERT', 'security_audit_log', "NEW.event_name = 'mcp_group_photo_updated'", 'controlled persistence failure');
        $failed = McpGroupPhotoTools::processOne($recovery['approval_id'], $entities, $upload, $upload);
        $check($failed['status'] === 'uncertain' && $posts === 2, 'Falha de persistência perdeu o resultado externo.');
        $this->dropFailingTrigger('photo_audit_failure', 'security_audit_log');
        $pdo->exec("UPDATE whatsapp_group_catalog SET group_name = 'Nome novo no painel' WHERE id = 1");
        config(['grupizo.legacy_env.MCP_WRITE_GROUP_PHOTO_ENABLED' => '0']);
        $recovered = McpGroupPhotoTools::processOne($recovery['approval_id'], $entities, $upload, $upload);
        $check(
            $recovered['status'] === 'completed' && $posts === 2
            && $pdo->query('SELECT group_name FROM whatsapp_group_catalog WHERE id = 1')->fetchColumn() === 'Nome novo no painel',
            'Reconciliação após falha reenviou upload ou sobrescreveu nome concorrente.'
        );
        config(['grupizo.legacy_env.MCP_WRITE_GROUP_PHOTO_ENABLED' => '1']);
        $check($repo->revoke($grant, 1), 'Revogação falhou.');
        $denied(fn () => $tools->status(10, $prepared['approval_id']));
        $check(
            (int) $pdo->query("SELECT COUNT(*) FROM security_audit_log WHERE event_name = 'mcp_group_photo_requested'")->fetchColumn() === 3
            && (int) $pdo->query("SELECT COUNT(*) FROM security_audit_log WHERE event_name = 'mcp_group_photo_updated'")->fetchColumn() === 3,
            'Auditoria da foto ausente.'
        );
        // Original: MCP photo: aprovação, escopo, isolamento, worker, idempotência e resultado incerto OK

        $grant = $repo->create(1, 'https://test.example/photo-recovery', 'Recovery', [10], [McpScopes::EDIT_GROUP_PHOTO]);
        $pdo->prepare('UPDATE whatsapp_group_catalog SET group_name=?,picture_url=? WHERE id=1')->execute(['Grupo',$remote['10000000@g.us']]);
        $receipt = static fn (array $r): array => ['status' => 'uncertain','entityId' => $r['entity_jid'],'entityType' => $r['entity_type'],'operationKey' => $r['approval_id'],'imageSha256' => $r['image_sha256']];
        $context = new McpTokenContext(1, $grant, $repo, [McpScopes::EDIT_GROUP_PHOTO]);
        $tools = new McpGroupPhotoTools($context, $entities, $upload, $upload, $receipt);
        $p = $tools->prepare(10, 1, $image, 'photo-recovery-original-01');
        app(McpApprovals::class)->decide($p['approval_id'], 1, true);
        $tools->update(10, 1, $p['expected_state'], $image, $p['approval_id']);
        $pdo->prepare("UPDATE mcp_group_photo_edits SET status='uncertain' WHERE approval_id=?")->execute([$p['approval_id']]);
        $r = $tools->recoveryPrepare(10, $p['approval_id'], 'photo-recovery-accept-01');
        $before = $posts;
        $denied(fn () => $tools->recover(10, $p['approval_id'], $r['snapshot'], $r['approval_id']));
        app(McpApprovals::class)->decide($r['approval_id'], 1, true);
        $done = $tools->recover(10, $p['approval_id'], $r['snapshot'], $r['approval_id']);
        $check($done['external_actions'] === 0 && $posts === $before, 'Recovery uploaded a photo');
        $check($tools->recover(10, $p['approval_id'], $r['snapshot'], $r['approval_id']) === $done, 'Recovery replay changed result');
        $q = $pdo->prepare('SELECT status,active_catalog_id FROM mcp_group_photo_edits WHERE approval_id=?');
        $q->execute([$p['approval_id']]);
        $row = $q->fetch();
        $check($row['status'] === 'uncertain' && $row['active_catalog_id'] === null, 'Recovery erased uncertain evidence');
        $check(!in_array($p['approval_id'], McpGroupPhotoTools::pending(), true), 'Retired recovery still scheduled');
        $check($repo->revoke($grant, 1), 'Revocation failed');
        $denied(fn () => $tools->recover(10, $p['approval_id'], $r['snapshot'], $r['approval_id']));
        // Original: Photo recovery: authenticated acceptance, unchanged baseline, no upload, replay, revocation and preserved uncertainty OK

        // As conferências acima lançam exceção se o comportamento do original não se mantiver.
        $this->addToAssertionCount(1);
    }
}
