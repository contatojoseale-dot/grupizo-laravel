<?php

declare(strict_types=1);

namespace Tests\Feature\Mcp;

use App\Domain\Blacklist\BlacklistRepository;
use App\Domain\Mcp\McpApprovals;
use App\Domain\Mcp\McpAuthorizationRepository;
use App\Domain\Mcp\McpBlacklistTools;
use App\Domain\Mcp\McpScopes;
use App\Domain\Mcp\McpTokenContext;
use App\Support\LegacyDb;
use DomainException;
use InvalidArgumentException;
use PDOException;
use RuntimeException;
use Tests\Support\CampaignFixtures;
use Tests\Support\TruncatesDatabase;
use Tests\TestCase;

/**
 * Porte de tests/mcp_blocklist_add_approval_smoke.php do original.
 */
final class McpBlocklistAddApprovalTest extends TestCase
{
    use CampaignFixtures;
    use TruncatesDatabase;

    public function testOriginalScenario(): void
    {
        config(['grupizo.legacy_env.MCP_WRITE_BLOCKLIST_ADD_ENABLED' => '1']);
        config(['grupizo.legacy_env.MCP_WRITE_APPROVALS_ENABLED' => '1']);


        $pdo = LegacyDb::connection();
        $pdo->exec("INSERT INTO users (id,email,password_hash,email_verified_at) VALUES (1,'owner@example.test','x',CURRENT_TIMESTAMP)");
        $pdo->exec("INSERT INTO clients (id,user_id,name) VALUES (10,1,'Primeiro'),(20,1,'Segundo')");
        $this->legacyOrganizations();
        $pdo->exec("INSERT INTO whatsapp_accounts (client_id,connection_id,connection_status) VALUES (10,'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa','connected')");
        $check = static function (bool $condition, string $message): void {
            if (!$condition) {
                throw new RuntimeException($message);
            }
        };
        $denied = static function (callable $action, string $message): void {
            try {
                $action();
            } catch (DomainException|InvalidArgumentException) {
                return;
            }
            throw new RuntimeException($message);
        };
        $repo = new McpAuthorizationRepository($pdo);
        $oldGrant = $repo->create(1, 'https://test.example/read', 'Leitura', [10, 20], [McpScopes::READ_BLOCKLIST]);
        $oldTools = new McpBlacklistTools(new McpTokenContext(1, $oldGrant, $repo, [McpScopes::READ_BLOCKLIST]));
        $denied(fn () => $oldTools->addPrepare('5511999999999', 'Ana', 'Teste', 'blocklist-add-read-0001'), 'Concessão somente de leitura preparou inclusão.');
        $partialGrant = $repo->create(1, 'https://test.example/partial', 'Parcial', [10], [McpScopes::ADD_BLOCKLIST]);
        $partialTools = new McpBlacklistTools(new McpTokenContext(1, $partialGrant, $repo, [McpScopes::ADD_BLOCKLIST]));
        $denied(fn () => $partialTools->addPrepare('5511999999999', 'Ana', 'Teste', 'blocklist-add-partial-0001'), 'Concessão parcial preparou bloqueio global.');
        $grant = $repo->create(1, 'https://test.example/global', 'Global', [10, 20], [McpScopes::ADD_BLOCKLIST]);
        $calls = 0;
        $queue = static function (array $connections, string $jid, string $operationId) use (&$calls): ?array {
            $calls++;
            if ($connections !== ['aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa'] || $jid !== '5511999999999@s.whatsapp.net') {
                throw new RuntimeException('Conector recebeu outro destino.');
            }
            return ['id' => $operationId, 'status' => 'queued'];
        };
        $tools = new McpBlacklistTools(new McpTokenContext(1, $grant, $repo, [McpScopes::ADD_BLOCKLIST]));
        $server = \Mcp\Server::builder()->setServerInfo('Blocklist Add Test', '0.1.0')
            ->addTool([$tools, 'addPrepare'], name: 'grupizo_blocklist_add_prepare')
            ->addTool([$tools, 'add'], name: 'grupizo_blocklist_add')->build();
        $check($server instanceof \Mcp\Server, 'SDK rejeitou esquema de inclusão global.');
        $prepared = $tools->addPrepare('5511999999999', 'Ana', 'Teste', 'blocklist-add-0001');
        $check($prepared['account_client_ids'] === [10, 20] && count($prepared['connection_ids']) === 1, 'Aprovação não vinculou a abrangência global.');
        $check(app(BlacklistRepository::class)->findPhoneForUser(1, '5511999999999') === false, 'Preparação alterou a lista.');
        $denied(fn () => $tools->add($prepared['phone_normalized'], 'Ana', 'Teste', [10, 20], $prepared['connection_ids'], $prepared['approval_id']), 'Inclusão sem aprovação foi aceita.');
        $denied(fn () => app(McpApprovals::class)->decide($prepared['approval_id'], 999, true), 'Outro usuário aprovou.');
        app(McpApprovals::class)->decide($prepared['approval_id'], 1, true);
        $denied(fn () => $tools->add($prepared['phone_normalized'], 'Ana', 'Alterado', [10, 20], $prepared['connection_ids'], $prepared['approval_id']), 'Parâmetros alterados foram aceitos.');
        $result = $tools->add($prepared['phone_normalized'], 'Ana', 'Teste', [10, 20], $prepared['connection_ids'], $prepared['approval_id']);
        $check($result['enforcement_status'] === 'pending' && $calls === 0, 'Request dispatched enforcement');
        $check($tools->addStatus($prepared['approval_id'])['enforcement_status'] === 'pending' && $calls === 0, 'Status dispatched enforcement');
        $result = McpBlacklistTools::processOne($prepared['approval_id'], $queue, static fn (): ?array => null);
        $check($result['block_rule'] === 'active' && $result['enforcement_status'] === 'queued' && $calls === 1, 'Inclusão ou enfileiramento falhou.');
        $again = $tools->add($prepared['phone_normalized'], 'Ana', 'Teste', [10, 20], $prepared['connection_ids'], $prepared['approval_id']);
        $check($again === $result && $calls === 1, 'Repetição criou outro enfileiramento.');
        $denied(fn () => $tools->addPrepare('5511999999999', 'Outra', 'Outro', 'blocklist-add-0002'), 'Número duplicado foi aceito.');
        $check((int) $pdo->query('SELECT COUNT(*) FROM user_blacklist')->fetchColumn() === 1, 'Inclusão duplicou a regra.');
        $pending = $tools->addPrepare('5511888888888', 'Bia', 'Outro', 'blocklist-add-0003');
        app(McpApprovals::class)->decide($pending['approval_id'], 1, true);
        $pdo->exec("UPDATE whatsapp_accounts SET connection_status = 'disconnected'");
        $denied(fn () => $tools->add($pending['phone_normalized'], 'Bia', 'Outro', [10, 20], $pending['connection_ids'], $pending['approval_id']), 'Conexões alteradas foram ignoradas.');
        $check(app(BlacklistRepository::class)->findPhoneForUser(1, '5511888888888') === false, 'Falha de concorrência criou regra.');
        $pdo->exec("UPDATE whatsapp_accounts SET connection_status = 'connected'");
        $unknownCalls = 0;
        $unknownQueue = static function (array $connections, string $jid) use (&$unknownCalls): ?array {
            $unknownCalls++;
            return null;
        };
        $unknownTools = new McpBlacklistTools(new McpTokenContext(1, $grant, $repo, [McpScopes::ADD_BLOCKLIST]));
        $unknown = $unknownTools->addPrepare('5511777777777', '', '', 'blocklist-add-0004');
        app(McpApprovals::class)->decide($unknown['approval_id'], 1, true);
        $uncertain = $unknownTools->add($unknown['phone_normalized'], '', '', [10, 20], $unknown['connection_ids'], $unknown['approval_id']);
        $uncertain = McpBlacklistTools::processOne($unknown['approval_id'], $unknownQueue, static fn (): ?array => null);
        $check($uncertain['block_rule'] === 'active' && $uncertain['enforcement_status'] === 'uncertain', 'Timeout foi apresentado como remoção concluída.');
        $unknownTools->add($unknown['phone_normalized'], '', '', [10, 20], $unknown['connection_ids'], $unknown['approval_id']);
        McpBlacklistTools::processOne($unknown['approval_id'], $unknownQueue, static fn (): ?array => null);
        $check($unknownCalls === 1, 'Resultado incerto foi reenfileirado.');
        $failure = $tools->addPrepare('5511222222222', 'Falha controlada', '', 'blocklist-add-effect-failure');
        app(McpApprovals::class)->decide($failure['approval_id'], 1, true);
        $tools->add($failure['phone_normalized'], $failure['name'], $failure['reason'], [10,20], $failure['connection_ids'], $failure['approval_id']);
        $effectCalls = 0;
        $effectQueue = static function (array $connections, string $jid, string $id) use (&$effectCalls, $pdo): array {
            if ($pdo->inTransaction()) {
                throw new RuntimeException('Enforcement transport inside transaction');
            }
            $effectCalls++;
            return ['id' => $id,'status' => 'queued'];
        };
        $this->failingTrigger('fail_enforcement_receipt', 'UPDATE', 'mcp_blocklist_adds', "new.enforcement_status='queued'", 'controlled receipt failure');
        try {
            McpBlacklistTools::processOne($failure['approval_id'], $effectQueue, static fn (): ?array => null);
            throw new RuntimeException('Receipt failure was not injected');
        } catch (PDOException) {
            $check($effectCalls === 1, 'Failed receipt repeated external queue');
        }
        $this->dropFailingTrigger('fail_enforcement_receipt', 'mcp_blocklist_adds');
        config(['grupizo.legacy_env.MCP_WRITE_BLOCKLIST_ADD_ENABLED' => '0']);
        $recovered = McpBlacklistTools::processOne($failure['approval_id'], $effectQueue, static fn (string $id): array => ['id' => $id,'status' => 'completed','removedGroups' => 1]);
        $check($effectCalls === 1 && $recovered['enforcement_status'] === 'completed', 'Flag-off GET recovery repeated queue or failed');
        config(['grupizo.legacy_env.MCP_WRITE_BLOCKLIST_ADD_ENABLED' => '1']);
        $queuedRevoked = $tools->addPrepare('5511333333333', 'Revogação', '', 'blocklist-queued-revoke');
        app(McpApprovals::class)->decide($queuedRevoked['approval_id'], 1, true);
        $tools->add($queuedRevoked['phone_normalized'], $queuedRevoked['name'], $queuedRevoked['reason'], [10,20], $queuedRevoked['connection_ids'], $queuedRevoked['approval_id']);
        $pdo->exec("UPDATE whatsapp_accounts SET connection_status = 'disconnected'");
        $emptyRevoked = $tools->addPrepare('5511444444444', 'Sem conexão', '', 'blocklist-empty-revoke');
        app(McpApprovals::class)->decide($emptyRevoked['approval_id'], 1, true);
        $tools->add($emptyRevoked['phone_normalized'], $emptyRevoked['name'], $emptyRevoked['reason'], [10,20], [], $emptyRevoked['approval_id']);
        // Normally this is not_required. Exercise a legacy/invalid pending empty snapshot
        // to prove the worker never relies on per-connection checks as its sole authorization.
        $pdo->prepare("UPDATE mcp_blocklist_adds SET enforcement_status='pending' WHERE approval_id=?")->execute([$emptyRevoked['approval_id']]);
        $pdo->exec("UPDATE whatsapp_accounts SET connection_status = 'connected'");
        $rollback = $tools->addPrepare('5511666666666', 'Sem auditoria', '', 'blocklist-add-0005');
        app(McpApprovals::class)->decide($rollback['approval_id'], 1, true);
        $this->failingTrigger('audit_unavailable', 'INSERT', 'security_audit_log', null, 'auditoria indisponível');
        try {
            $tools->add($rollback['phone_normalized'], 'Sem auditoria', '', [10, 20], $rollback['connection_ids'], $rollback['approval_id']);
            throw new RuntimeException('Inclusão sem auditoria foi aceita.');
        } catch (PDOException) {
            $check(app(BlacklistRepository::class)->findPhoneForUser(1, '5511666666666') === false, 'Falha de auditoria não reverteu a regra.');
            $check($calls === 1, 'Falha de auditoria chamou o conector.');
        }
        $check($repo->revoke($grant, 1), 'Revogação falhou.');
        $check(
            McpBlacklistTools::processOne($queuedRevoked['approval_id'], $effectQueue, static fn (): ?array => null)['enforcement_status'] === 'pending' && $effectCalls === 1,
            'Revoked queued operation dispatched'
        );
        $check(
            McpBlacklistTools::processOne($emptyRevoked['approval_id'], $effectQueue, static fn (): ?array => null)['enforcement_status'] === 'pending' && $effectCalls === 1,
            'Revoked operation with no connections dispatched an empty job'
        );
        $denied(fn () => $unknownTools->addPrepare('5511555555555', '', '', 'blocklist-add-0006'), 'Concessão revogada preparou bloqueio.');
        // Original: MCP: inclusão global exige escopo, proprietário, todos os clientes e aprovação; repetição e timeout não duplicam remoção OK

        // As conferências acima lançam exceção se o comportamento do original não se mantiver.
        $this->addToAssertionCount(1);
    }
}
