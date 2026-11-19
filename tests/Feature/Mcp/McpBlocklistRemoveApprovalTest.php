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
 * Porte de tests/mcp_blocklist_remove_approval_smoke.php do original.
 */
final class McpBlocklistRemoveApprovalTest extends TestCase
{
    use CampaignFixtures;
    use TruncatesDatabase;

    public function testOriginalScenario(): void
    {
        config(['grupizo.legacy_env.MCP_WRITE_BLOCKLIST_REMOVE_ENABLED' => '1']);
        config(['grupizo.legacy_env.MCP_WRITE_BLOCKLIST_EDIT_ENABLED' => '1']);
        config(['grupizo.legacy_env.MCP_WRITE_APPROVALS_ENABLED' => '1']);


        $pdo = LegacyDb::connection();
        $pdo->exec("INSERT INTO users (id,email,password_hash,email_verified_at) VALUES (1,'owner@example.test','x',CURRENT_TIMESTAMP)");
        $pdo->exec("INSERT INTO clients (id,user_id,name) VALUES (10,1,'Primeiro'),(20,1,'Segundo')");
        $this->legacyOrganizations();
        $first = app(BlacklistRepository::class)->add(1, '5511999999999', 'Ana', 'Teste');
        $second = app(BlacklistRepository::class)->add(1, '5511888888888', 'Bia', 'Outro teste');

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
        $denied(fn () => $oldTools->removePrepare($first['id'], 'blocklist-read-0001'), 'Concessão antiga preparou remoção.');
        $partialGrant = $repo->create(1, 'https://test.example/partial', 'Parcial', [10], [McpScopes::REMOVE_BLOCKLIST]);
        $partialTools = new McpBlacklistTools(new McpTokenContext(1, $partialGrant, $repo, [McpScopes::REMOVE_BLOCKLIST]));
        $denied(fn () => $partialTools->removePrepare($first['id'], 'blocklist-partial-0001'), 'Integração de cliente único alterou lista global.');
        $grant = $repo->create(1, 'https://test.example/global', 'Global', [10, 20], [McpScopes::REMOVE_BLOCKLIST]);
        $tools = new McpBlacklistTools(new McpTokenContext(1, $grant, $repo, [McpScopes::REMOVE_BLOCKLIST]));
        $server = \Mcp\Server::builder()->setServerInfo('Blocklist Test', '0.1.0')
            ->addTool([$tools, 'removePrepare'], name: 'grupizo_blocklist_remove_prepare')
            ->addTool([$tools, 'remove'], name: 'grupizo_blocklist_remove')
            ->addTool([$tools, 'updateDetails'], name: 'grupizo_blocklist_update_details')->build();
        $check($server instanceof \Mcp\Server, 'SDK rejeitou esquema de bloqueio global.');
        $prepared = $tools->removePrepare($first['id'], 'blocklist-remove-0001');
        $check($prepared['account_client_ids'] === [10, 20], 'Aprovação não vinculou todos os clientes.');
        $denied(fn () => $tools->remove($first['id'], $prepared['expected_phone'], $prepared['expected_name'], $prepared['expected_reason'], [10, 20], $prepared['approval_id']), 'Remoção sem aprovação foi aceita.');
        $denied(fn () => app(McpApprovals::class)->decide($prepared['approval_id'], 999, true), 'Outro usuário aprovou.');
        app(McpApprovals::class)->decide($prepared['approval_id'], 1, true);
        $denied(fn () => $tools->remove($first['id'], $prepared['expected_phone'], $prepared['expected_name'], $prepared['expected_reason'], [10], $prepared['approval_id']), 'Cliente parcial executou remoção.');
        $check($tools->remove($first['id'], $prepared['expected_phone'], $prepared['expected_name'], $prepared['expected_reason'], [10, 20], $prepared['approval_id'])['removed'], 'Bloqueio aprovado permaneceu.');
        $check(app(BlacklistRepository::class)->findForUser(1, $first['id']) === false && app(BlacklistRepository::class)->findForUser(1, $second['id']) !== false, 'Entrada incorreta foi removida.');
        $denied(fn () => $tools->remove($first['id'], $prepared['expected_phone'], $prepared['expected_name'], $prepared['expected_reason'], [10, 20], $prepared['approval_id']), 'Aprovação foi reutilizada.');
        $stale = $tools->removePrepare($second['id'], 'blocklist-remove-0002');
        app(McpApprovals::class)->decide($stale['approval_id'], 1, true);
        app(BlacklistRepository::class)->add(1, '5511888888888', 'Bia alterada', 'Outro teste');
        $denied(fn () => $tools->remove($second['id'], $stale['expected_phone'], $stale['expected_name'], $stale['expected_reason'], [10, 20], $stale['approval_id']), 'Mudança posterior foi ignorada.');
        $check(app(BlacklistRepository::class)->findForUser(1, $second['id']) !== false, 'Bloqueio alterado foi removido.');
        $editPartialGrant = $repo->create(1, 'https://test.example/edit-partial', 'Edição parcial', [10], [McpScopes::EDIT_BLOCKLIST]);
        $editPartial = new McpBlacklistTools(new McpTokenContext(1, $editPartialGrant, $repo, [McpScopes::EDIT_BLOCKLIST]));
        $denied(fn () => $editPartial->updateDetails($second['id'], $second['phone'], 'Bia alterada', 'Outro teste', 'Bia', 'Novo motivo'), 'Edição parcial alterou proteção global.');
        $editGrant = $repo->create(1, 'https://test.example/edit-global', 'Edição global', [10, 20], [McpScopes::EDIT_BLOCKLIST]);
        $edit = new McpBlacklistTools(new McpTokenContext(1, $editGrant, $repo, [McpScopes::EDIT_BLOCKLIST]));
        $denied(fn () => $edit->updateDetails($second['id'], $second['phone'], 'Bia', 'Outro teste', 'Bia', 'Novo motivo'), 'Edição com snapshot antigo foi aceita.');
        $edited = $edit->updateDetails($second['id'], $second['phone'], 'Bia alterada', 'Outro teste', 'Bia', 'Novo motivo');
        $check($edited['name'] === 'Bia' && $edited['reason'] === 'Novo motivo' && $edited['phone'] === $second['phone'], 'Edição mudou identidade telefônica ou falhou.');
        $denied(fn () => $edit->updateDetails($second['id'], $second['phone'], 'Bia alterada', 'Outro teste', 'Bia', 'Outro'), 'Edição repetida ignorou concorrência.');
        $check($repo->revoke($editGrant, 1), 'Revogação da edição falhou.');
        $denied(fn () => $edit->updateDetails($second['id'], $second['phone'], 'Bia', 'Novo motivo', 'Bia 2', 'Novo motivo'), 'Revogação não bloqueou edição.');
        $rollback = $tools->removePrepare($second['id'], 'blocklist-remove-0003');
        app(McpApprovals::class)->decide($rollback['approval_id'], 1, true);
        $this->failingTrigger('audit_unavailable', 'INSERT', 'security_audit_log', null, 'auditoria indisponível');
        $auditEditGrant = $repo->create(1, 'https://test.example/edit-audit', 'Falha de auditoria', [10, 20], [McpScopes::EDIT_BLOCKLIST]);
        $auditEdit = new McpBlacklistTools(new McpTokenContext(1, $auditEditGrant, $repo, [McpScopes::EDIT_BLOCKLIST]));
        try {
            $auditEdit->updateDetails($second['id'], $second['phone'], 'Bia', 'Novo motivo', 'Sem auditoria', 'Outro');
            throw new RuntimeException('Edição sem auditoria foi aceita.');
        } catch (PDOException) {
            $check((string) app(BlacklistRepository::class)->findForUser(1, $second['id'])['name'] === 'Bia', 'Falha de auditoria não reverteu edição.');
        }
        try {
            $tools->remove($second['id'], $rollback['expected_phone'], $rollback['expected_name'], $rollback['expected_reason'], [10, 20], $rollback['approval_id']);
            throw new RuntimeException('Remoção sem auditoria foi aceita.');
        } catch (PDOException) {
            $check(app(BlacklistRepository::class)->findForUser(1, $second['id']) !== false, 'Falha de auditoria não reverteu remoção.');
        }
        $check($repo->revoke($grant, 1), 'Revogação falhou.');
        $denied(fn () => $tools->remove($second['id'], $rollback['expected_phone'], $rollback['expected_name'], $rollback['expected_reason'], [10, 20], $rollback['approval_id']), 'Revogação não bloqueou remoção.');
        // Original: MCP: edição e remoção globais exigem proprietário, todos os clientes, concorrência, auditoria, revogação e aprovação para remoção OK

        // As conferências acima lançam exceção se o comportamento do original não se mantiver.
        $this->addToAssertionCount(1);
    }
}
