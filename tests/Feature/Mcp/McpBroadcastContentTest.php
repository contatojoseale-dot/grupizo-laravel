<?php

declare(strict_types=1);

namespace Tests\Feature\Mcp;

use App\Domain\Mcp\McpApprovals;
use App\Domain\Mcp\McpAuthorizationRepository;
use App\Domain\Mcp\McpCampaignBroadcastTools;
use App\Domain\Mcp\McpScheduleCancellation;
use App\Domain\Mcp\McpScopes;
use App\Domain\Mcp\McpTokenContext;
use App\Support\LegacyDb;
use DomainException;
use InvalidArgumentException;
use LogicException;
use PDOException;
use RuntimeException;
use Tests\Support\CampaignFixtures;
use Tests\Support\TruncatesDatabase;
use Tests\TestCase;

/**
 * Porte de tests/mcp_broadcast_content_smoke.php do original.
 */
final class McpBroadcastContentTest extends TestCase
{
    use CampaignFixtures;
    use TruncatesDatabase;

    public function testOriginalScenario(): void
    {
        config(['grupizo.legacy_env.MCP_WRITE_BROADCAST_SEND_ENABLED' => '1']);
        config(['grupizo.legacy_env.MCP_WRITE_APPROVALS_ENABLED' => '1']);


        $pdo = LegacyDb::connection();
        $pdo->exec("INSERT INTO users (id,email,password_hash,email_verified_at,plan_code) VALUES (1,'broadcast@example.test','x',CURRENT_TIMESTAMP,'plus')");
        $pdo->exec("INSERT INTO clients (id,user_id,name) VALUES (10,1,'Permitido'),(20,1,'Restrito')");
        $this->legacyOrganizations();
        $pdo->exec("INSERT INTO whatsapp_accounts (id,client_id,connection_id,display_name,phone_number,connection_status) VALUES (100,10,'test-a','Emissor A','5511999999999','connected'),(200,20,'test-b','Emissor B','5511888888888','connected')");
        $pdo->exec("INSERT INTO campaigns (id,client_id,whatsapp_account_id,name,message_text,status) VALUES (300,10,100,'Permitida','','active'),(400,20,200,'Restrita','','active')");
        $pdo->exec("INSERT INTO campaign_whatsapp_accounts (campaign_id,whatsapp_account_id,execution_weight,is_primary,provisioning_status) VALUES (300,100,100,true,'active'),(400,200,100,true,'active')");
        $pdo->exec("INSERT INTO campaign_community_instances (id,campaign_id,community_jid,community_sequence,community_name,status) VALUES (500,300,'test-500@g.us',1,'Comunidade permitida','active'),(600,400,'test-600@g.us',1,'Comunidade restrita','active')");

        $check = static function (bool $condition, string $message): void {
            if (!$condition) {
                throw new RuntimeException($message);
            }
        };
        $denied = static function (callable $action, string $message): void {
            try {
                $action();
            } catch (DomainException|InvalidArgumentException|LogicException) {
                return;
            }
            throw new RuntimeException($message);
        };
        $repo = new McpAuthorizationRepository($pdo);
        $old = $repo->create(1, 'https://test.example/read-broadcast', 'Leitura', [10], [McpScopes::READ_CAMPAIGNS]);
        $oldTools = new McpCampaignBroadcastTools(new McpTokenContext(1, $old, $repo, [McpScopes::READ_CAMPAIGNS]));
        $denied(
            fn () => $oldTools->prepare(10, 300, 'Teste', [500], false, 'read-broadcast-1'),
            'Integração de leitura preparou disparo.'
        );
        $grant = $repo->create(1, 'https://test.example/send-broadcast', 'Envio', [10], [McpScopes::SEND_BROADCASTS]);
        $calls = [];
        $remote = null;
        $jobId = '11111111-1111-4111-8111-111111111111';
        $tools = new McpCampaignBroadcastTools(
            new McpTokenContext(1, $grant, $repo, [McpScopes::SEND_BROADCASTS]),
            $queue = static function (
                string $connectionId,
                array $communities,
                string $message,
                bool $disableReplies,
                array $routes,
                string $operationId
            ) use (&$calls, &$remote, $jobId): ?array {
                $calls[] = compact('connectionId', 'communities', 'message', 'disableReplies', 'routes', 'operationId');
                $remote = ['jobId' => count($calls) === 1 ? $jobId : '33333333-3333-4333-8333-333333333333'];
                return $remote;
            },
            $observe = static function (string $connectionId, string $operationId) use (&$remote): ?array {
                return $remote;
            },
            $connected = static fn (string $connectionId): ?array => ['status' => 'connected']
        );
        $server = \Mcp\Server::builder()->setServerInfo('Broadcast Test', '0.1.0')
            ->addTool([$tools, 'prepare'], name: 'grupizo_campaign_send_prepare')
            ->addTool([$tools, 'execute'], name: 'grupizo_campaign_send_execute')
            ->addTool([$tools, 'status'], name: 'grupizo_campaign_send_status')->build();
        $check($server instanceof \Mcp\Server, 'SDK rejeitou ferramentas de disparo.');
        $denied(
            fn () => $tools->prepare(20, 400, 'Teste', [600], false, 'cross-broadcast-1'),
            'Cliente não autorizado preparou disparo.'
        );
        $denied(
            fn () => $tools->prepare(10, 300, 'Teste', [600], false, 'cross-target-broadcast-1'),
            'Comunidade de outro cliente foi aceita.'
        );
        $prepared = $tools->prepare(10, 300, ' Mensagem de teste ', [500], false, 'broadcast-send-1');
        $check(
            $calls === [] && (int) $pdo->query('SELECT COUNT(*) FROM campaign_broadcasts')->fetchColumn() === 0,
            'Preparação criou job ou registro de disparo.'
        );
        $denied(
            fn () => $tools->execute(10, 300, 'Mensagem de teste', [500], false, $prepared['approval_id']),
            'Execução sem aprovação foi aceita.'
        );
        app(McpApprovals::class)->decide($prepared['approval_id'], 1, true);
        $denied(
            fn () => $tools->execute(10, 300, 'Mensagem alterada', [500], false, $prepared['approval_id']),
            'Aprovação aceitou mensagem divergente.'
        );
        $result = $tools->execute(10, 300, 'Mensagem de teste', [500], false, $prepared['approval_id']);
        $check($result['status'] === 'pending_routing' && $calls === [], 'MCP request dispatched externally');
        $result = McpCampaignBroadcastTools::processOne($prepared['approval_id'], $queue, $observe, $connected);
        $check($result['status'] === 'queued' && $result['broadcast_status'] === 'scheduled'
            && count($calls) === 1 && $calls[0]['communities'] === ['test-500@g.us']
            && $calls[0]['operationId'] === $result['operation_id'], 'Disparo não enfileirou com identidade estável.');
        $check(
            $tools->status(10, $prepared['approval_id']) === $result && count($calls) === 1,
            'Consulta de status iniciou envio.'
        );
        $check(
            $tools->execute(10, 300, 'Mensagem de teste', [500], false, $prepared['approval_id']) === $result
            && count($calls) === 1 && (int) $pdo->query('SELECT COUNT(*) FROM campaign_broadcasts')->fetchColumn() === 1,
            'Repetição criou segundo disparo.'
        );
        $paused = $tools->prepare(10, 300, 'Mensagem pausada', [500], false, 'broadcast-paused-1');
        app(McpApprovals::class)->decide($paused['approval_id'], 1, true);
        config(['grupizo.legacy_env.MCP_WRITE_BROADCAST_SEND_ENABLED' => '0']);
        $denied(
            fn () => $tools->execute(10, 300, 'Mensagem pausada', [500], false, $paused['approval_id']),
            'Flag desligada aceitou novo disparo.'
        );
        $check(count($calls) === 1, 'Flag desligada iniciou envio.');
        config(['grupizo.legacy_env.MCP_WRITE_BROADCAST_SEND_ENABLED' => '1']);
        $resumed = $tools->execute(10, 300, 'Mensagem pausada', [500], false, $paused['approval_id']);
        $check(count($calls) === 1, 'Request bypassed worker');
        $resumed = McpCampaignBroadcastTools::processOne($paused['approval_id'], $queue, $observe, $connected);
        $check(
            $resumed['status'] === 'queued' && count($calls) === 2,
            'Disparo não retomou com a mesma identidade após reativação.'
        );
        $revokedBeforeGrant = $repo->create(
            1,
            'https://test.example/revoked-before-broadcast',
            'Revogado',
            [10],
            [McpScopes::SEND_BROADCASTS]
        );
        $revokedBeforeTools = new McpCampaignBroadcastTools(
            new McpTokenContext(
                1,
                $revokedBeforeGrant,
                $repo,
                [McpScopes::SEND_BROADCASTS]
            ),
            static function () use (&$calls): ?array {
                $calls[] = ['unexpected' => true];
                return null;
            },
            static fn (): ?array => null,
            static fn (): array => ['status' => 'connected']
        );
        $revokedBefore = $revokedBeforeTools->prepare(10, 300, 'Não enviar', [500], false, 'broadcast-revoked-before');
        app(McpApprovals::class)->decide($revokedBefore['approval_id'], 1, true);
        $check($repo->revoke($revokedBeforeGrant, 1), 'Revogação anterior ao disparo falhou.');
        $denied(fn () => $revokedBeforeTools->execute(
            10,
            300,
            'Não enviar',
            [500],
            false,
            $revokedBefore['approval_id']
        ), 'Concessão revogada antes da execução permitiu disparo.');
        $check(count($calls) === 2, 'Revogação anterior à execução iniciou envio.');
        $queuedGrant = $repo->create(1, 'https://test.example/revoked-worker', 'Revoked worker', [10], [McpScopes::SEND_BROADCASTS]);
        $queuedTools = new McpCampaignBroadcastTools(new McpTokenContext(1, $queuedGrant, $repo, [McpScopes::SEND_BROADCASTS]));
        $queuedApproval = $queuedTools->prepare(10, 300, 'Revogar antes do worker', [500], false, 'broadcast-worker-revoke');
        app(McpApprovals::class)->decide($queuedApproval['approval_id'], 1, true);
        $queuedTools->execute(10, 300, 'Revogar antes do worker', [500], false, $queuedApproval['approval_id']);
        $repo->revoke($queuedGrant, 1);
        $denied(fn () => McpCampaignBroadcastTools::processOne($queuedApproval['approval_id'], $queue, $observe, $connected), 'Revoked worker dispatched');
        $check(count($calls) === 2, 'Revoked queued intention reached transport');
        $check(
            app(McpScheduleCancellation::class)->dispatchAllowed('broadcast', 'test-a', $jobId, $result['operation_id']),
            'Guard bloqueou disparo validado e habilitado.'
        );
        config(['grupizo.legacy_env.MCP_WRITE_BROADCAST_SEND_ENABLED' => '0']);
        $check(
            !app(McpScheduleCancellation::class)->dispatchAllowed('broadcast', 'test-a', $jobId, $result['operation_id']),
            'Flag desligada permitiu novo início pelo worker.'
        );
        config(['grupizo.legacy_env.MCP_WRITE_BROADCAST_SEND_ENABLED' => '1']);
        $check($repo->revoke($grant, 1), 'Revogação falhou.');
        $check(
            !app(McpScheduleCancellation::class)->dispatchAllowed('broadcast', 'test-a', $jobId, $result['operation_id']),
            'Revogação permitiu início pelo worker.'
        );
        $denied(fn () => $tools->status(10, $prepared['approval_id']), 'Revogação permitiu consulta protegida.');

        $uncertainGrant = $repo->create(1, 'https://test.example/uncertain-broadcast', 'Incerto', [10], [McpScopes::SEND_BROADCASTS]);
        $uncertainCalls = 0;
        $uncertainRemote = null;
        $uncertainTools = new McpCampaignBroadcastTools(
            new McpTokenContext(1, $uncertainGrant, $repo, [McpScopes::SEND_BROADCASTS]),
            $uncertainQueue = static function (...$args) use (&$uncertainCalls): ?array {
                $uncertainCalls++;
                return null;
            },
            $uncertainObserve = static function (string $connectionId, string $operationId) use (&$uncertainRemote): ?array {
                return $uncertainRemote;
            },
            static fn (string $connectionId): ?array => ['status' => 'connected']
        );
        $uncertain = $uncertainTools->prepare(10, 300, 'Mensagem incerta', [500], false, 'broadcast-uncertain-1');
        app(McpApprovals::class)->decide($uncertain['approval_id'], 1, true);
        $pending = $uncertainTools->execute(10, 300, 'Mensagem incerta', [500], false, $uncertain['approval_id']);
        $check($uncertainCalls === 0, 'Uncertain request dispatched');
        $pending = McpCampaignBroadcastTools::processOne($uncertain['approval_id'], $uncertainQueue, $uncertainObserve, $connected);
        $check(
            $pending['status'] === 'pending_confirmation' && $uncertainCalls === 1,
            'Resposta incerta não foi preservada.'
        );
        $uncertainTools->status(10, $uncertain['approval_id']);
        $uncertainTools->execute(10, 300, 'Mensagem incerta', [500], false, $uncertain['approval_id']);
        $check($uncertainCalls === 1, 'Consulta ou repetição reenviou operação incerta.');
        $reconnectedTools = new McpCampaignBroadcastTools(
            new McpTokenContext(
                1,
                $uncertainGrant,
                $repo,
                [McpScopes::SEND_BROADCASTS]
            ),
            static function (...$args) use (&$uncertainCalls): ?array {
                $uncertainCalls++;
                return null;
            },
            static function (string $connectionId, string $operationId) use (&$uncertainRemote): ?array {
                return $uncertainRemote;
            },
            static fn (string $connectionId): ?array => ['status' => 'connected']
        );
        $reconnectedTools->status(10, $uncertain['approval_id']);
        $reconnectedTools->execute(10, 300, 'Mensagem incerta', [500], false, $uncertain['approval_id']);
        $check($uncertainCalls === 1, 'Reconexão do cliente MCP repetiu disparo de resultado incerto.');
        $uncertainRemote = ['jobId' => '22222222-2222-4222-8222-222222222222'];
        $resolved = $reconnectedTools->status(10, $uncertain['approval_id']);
        $check($resolved['status'] === 'queued' && $uncertainCalls === 1, 'GET não reconciliou job incerto.');

        // Original: MCP campaign broadcast: aprovação, isolamento, envio único, flag, revogação e reconciliação OK

        config(['grupizo.legacy_env.MCP_WRITE_BROADCAST_SEND_ENABLED' => '1']);
        $grant = $repo->create(1, 'https://test.example/rich-broadcast', 'Rich broadcast', [10], [McpScopes::SEND_BROADCASTS]);
        $files = [];
        $sends = 0;
        $receipt = null;
        $observe = static function () use (&$receipt): ?array {
            return $receipt;
        };
        $connected = static fn (): array => ['status' => 'connected'];
        $never = static function (): never {
            throw new RuntimeException('Request dispatched');
        };
        $tools = new McpCampaignBroadcastTools(new McpTokenContext(1, $grant, $repo, [McpScopes::SEND_BROADCASTS]), $never, $observe, $connected);
        try {
            foreach (['image','audio','poll'] as $type) {
                $content = $type === 'poll' ? ['type' => 'poll','question' => 'Teste?','options' => ['A','B'],'selectable_count' => 1] : ['type' => $type,'text' => $type === 'audio' ? '' : 'Imagem','disable_replies' => false];
                $path = null;
                if ($type !== 'poll') {
                    $dir = config('grupizo.media.storage_root') . '/'.($type === 'image' ? 'campaign-message-uploads' : 'campaign-voice-note-uploads');
                    if (!is_dir($dir)) {
                        mkdir($dir, 0700, true);
                    }
                    $path = $dir.'/broadcast-'.bin2hex(random_bytes(8)).($type === 'image' ? '.png' : '.ogg');
                    $files[] = $path;
                    file_put_contents($path, $type === 'image' ? base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAusB9Wl0WgAAAABJRU5ErkJggg==') : 'OggS-controlled');
                    $path = realpath($path);
                    $hash = hash_file('sha256', $path);
                    $pdo->prepare("INSERT INTO mcp_content_assets(authorization_id,user_id,client_id,kind,purpose,mime_type,content_sha256,storage_path,byte_size) VALUES (?,1,10,?,'message',?,?,?,?)")
                        ->execute([$grant,$type,$type === 'image' ? 'image/png' : 'audio/ogg',$hash,$path,filesize($path)]);
                    $content['asset_id'] = (int)$pdo->lastInsertId();
                    $content['asset_sha256'] = $hash;
                }
                $message = $type === 'poll' ? $content['question'] : $content['text'];
                $receipt = null;
                $p = $tools->prepare(10, 300, $message, [500], false, 'rich-broadcast-'.$type, $content);
                app(McpApprovals::class)->decide($p['approval_id'], 1, true);
                $bad = $content;
                if ($type === 'poll') {
                    $bad['options'] = ['A','C'];
                } else {
                    $bad['asset_sha256'] = str_repeat('0', 64);
                }
                $denied(fn () => $tools->execute(10, 300, $message, [500], false, $p['approval_id'], $bad), 'Divergent approved content accepted');
                $r = $tools->execute(10, 300, $message, [500], false, $p['approval_id'], $content);
                $before = $sends;
                $check($r['status'] === 'pending_routing', 'Request dispatched rich broadcast');
                $queue = static function ($connection, $ids, $text, $replies, $routes, $operation, $actual, $asset) use (&$sends, &$receipt, $content, $path, $check): never {
                    $check($actual === $content && $asset === $path, 'Worker changed approved content');
                    $sends++;
                    $receipt = ['jobId' => '44444444-4444-4444-8444-'.str_pad((string)$sends, 12, '0', STR_PAD_LEFT)];
                    throw new RuntimeException('Controlled lost response');
                };
                // Inject a SQL failure after the external job exists; recovery must only GET.
                $this->failingTrigger('broadcast_receipt_fault', 'UPDATE', 'mcp_broadcast_sends', "NEW.status='queued'", 'controlled receipt fault');
                try {
                    McpCampaignBroadcastTools::processOne($p['approval_id'], $queue, $observe, $connected);
                    throw new LogicException('Missing SQL fault');
                } catch (PDOException) {
                }
                $this->dropFailingTrigger('broadcast_receipt_fault', 'mcp_broadcast_sends');
                if ($type === 'poll') {
                    $check($repo->revoke($grant, 1), 'Revocation after external effect failed');
                }
                config(['grupizo.legacy_env.MCP_WRITE_BROADCAST_SEND_ENABLED' => '0']);
                $done = McpCampaignBroadcastTools::processOne($p['approval_id'], $queue, $observe, $connected);
                $check($done['status'] === 'queued' && $sends === $before + 1, 'Disabled worker repeated transport');
                config(['grupizo.legacy_env.MCP_WRITE_BROADCAST_SEND_ENABLED' => '1']);
                if ($type === 'poll') {
                    $denied(fn () => $tools->execute(10, 300, $message, [500], false, $p['approval_id'], $content), 'Revoked replay accepted');
                    $denied(fn () => $tools->status(10, $p['approval_id']), 'Revoked status accepted');
                } else {
                    $check($tools->execute(10, 300, $message, [500], false, $p['approval_id'], $content)['status'] === 'queued', 'Rich replay failed');
                    $tools->status(10, $p['approval_id']);
                }
                $check($sends === $before + 1, 'Replay/status repeated rich transport');
                if ($path !== null) {
                    $p = $tools->prepare(10, 300, $message, [500], false, 'rich-mutated-'.$type, $content);
                    app(McpApprovals::class)->decide($p['approval_id'], 1, true);
                    $tools->execute(10, 300, $message, [500], false, $p['approval_id'], $content);
                    $bytes = file_get_contents($path);
                    file_put_contents($path, $bytes.'tampered');
                    $receipt = null;
                    McpCampaignBroadcastTools::processOne($p['approval_id'], $queue, $observe, $connected);
                    $check($sends === $before + 1, 'Changed bytes reached transport');
                    file_put_contents($path, $bytes);
                }
            }
            $denied(fn () => $tools->prepare(10, 300, 'File', [500], false, 'unsupported-document', ['type' => 'document','text' => 'File','asset_id' => 1,'asset_sha256' => str_repeat('0', 64)]), 'Non-native document broadcast invented');
            $denied(fn () => $tools->prepare(10, 300, 'Model', [500], false, 'unsupported-model', ['type' => 'model','name' => 'Model','description' => '','general_chat_enabled' => false]), 'Native model conflated with broadcast');
            // Original: Rich broadcast: canonical image/audio/poll, private hashes, request without transport, lost receipt, SQL failure, flag off and idempotent GET-only recovery OK
        } finally {
            foreach ($files as $file) {
                unlink($file);
            }
        }

        // As conferências acima lançam exceção se o comportamento do original não se mantiver.
        $this->addToAssertionCount(1);
    }
}
