<?php

declare(strict_types=1);

namespace Tests\Feature\Mcp;

use App\Domain\Mcp\McpApprovals;
use App\Domain\Mcp\McpAuthorizationRepository;
use App\Domain\Mcp\McpScopes;
use App\Domain\Mcp\McpTokenContext;
use App\Domain\Mcp\McpWriteTools;
use App\Support\LegacyDb;
use DomainException;
use InvalidArgumentException;
use PDOException;
use RuntimeException;
use Tests\Support\CampaignFixtures;
use Tests\Support\TruncatesDatabase;
use Tests\TestCase;

/**
 * Porte de tests/mcp_automation_approval_smoke.php do original.
 */
final class McpAutomationApprovalTest extends TestCase
{
    use CampaignFixtures;
    use TruncatesDatabase;

    public function testOriginalScenario(): void
    {
        config(['grupizo.legacy_env.MCP_WRITE_AUTOMATIONS_ENABLED' => '1']);
        config(['grupizo.legacy_env.MCP_WRITE_APPROVALS_ENABLED' => '1']);


        $pdo = LegacyDb::connection();
        $pdo->exec("INSERT INTO users (id,email,password_hash,email_verified_at) VALUES (1,'owner@example.test','x',CURRENT_TIMESTAMP)");
        $pdo->exec("INSERT INTO clients (id,user_id,name) VALUES (10,1,'Permitido'),(20,1,'Não consentido')");
        $this->legacyOrganizations();
        $pdo->exec("INSERT INTO automations (id,client_id,name,status,draft_workflow_json,published_workflow_json,created_by) VALUES (100,10,'Permitida','inactive','{}','{}',1),(200,20,'Restrita','inactive','{}','{}',1),(300,10,'Sem publicação','draft','{}',NULL,1)");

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
        $oldGrant = $repo->create(1, 'https://test.example/read', 'Antigo', [10], [McpScopes::READ_AUTOMATIONS]);
        $oldTools = new McpWriteTools(new McpTokenContext(1, $oldGrant, $repo, [McpScopes::READ_AUTOMATIONS]));
        $denied(fn () => $oldTools->automationActivatePrepare(10, 100, 'inactive', 'automation-prep-0001'), 'Concessão antiga preparou ativação.');
        $grant = $repo->create(1, 'https://test.example/write', 'Escrita', [10], [McpScopes::ACTIVATE_AUTOMATIONS, McpScopes::DEACTIVATE_AUTOMATIONS]);
        $tools = new McpWriteTools(new McpTokenContext(1, $grant, $repo, [McpScopes::ACTIVATE_AUTOMATIONS, McpScopes::DEACTIVATE_AUTOMATIONS]));
        $denied(fn () => $tools->automationActivatePrepare(20, 200, 'inactive', 'automation-cross-0001'), 'Automação de cliente não consentido foi aceita.');
        $denied(fn () => $tools->automationActivatePrepare(10, 300, 'draft', 'automation-draft-0001'), 'Fluxo não publicado foi aceito.');
        $prepared = $tools->automationActivatePrepare(10, 100, 'inactive', 'automation-prep-0001');
        $check($prepared['status'] === 'pending' && str_contains($prepared['approval_url'], $prepared['approval_id']), 'Preparação não retornou URL válida.');
        $check($tools->automationActivatePrepare(10, 100, 'inactive', 'automation-prep-0001') === $prepared, 'Preparação repetida criou outra aprovação.');
        $check($pdo->query('SELECT status FROM automations WHERE id = 100')->fetchColumn() === 'inactive', 'Preparação ativou automação.');
        $denied(fn () => $tools->automationActivate(10, 100, 'inactive', $prepared['expected_name'], $prepared['expected_version'], $prepared['approval_id']), 'Ativação sem aprovação foi aceita.');
        $denied(fn () => app(McpApprovals::class)->decide($prepared['approval_id'], 999, true), 'Outro usuário aprovou a operação.');
        $check(is_array(app(McpApprovals::class)->forUser($prepared['approval_id'], 1)), 'Usuário não encontrou sua solicitação.');
        app(McpApprovals::class)->decide($prepared['approval_id'], 1, true);
        $denied(fn () => $tools->automationActivate(10, 100, 'error', $prepared['expected_name'], $prepared['expected_version'], $prepared['approval_id']), 'Parâmetros divergentes foram aceitos.');
        $check($pdo->query('SELECT status FROM automations WHERE id = 100')->fetchColumn() === 'inactive', 'Tentativa divergente alterou automação.');
        $activated = $tools->automationActivate(10, 100, 'inactive', $prepared['expected_name'], $prepared['expected_version'], $prepared['approval_id']);
        $check($activated['status'] === 'active' && $pdo->query('SELECT status FROM automations WHERE id = 100')->fetchColumn() === 'active', 'Aprovação não ativou automação.');
        $denied(fn () => $tools->automationActivate(10, 100, 'inactive', $prepared['expected_name'], $prepared['expected_version'], $prepared['approval_id']), 'Aprovação foi reutilizada.');
        $check($pdo->query('SELECT status FROM mcp_operation_approvals')->fetchColumn() === 'consumed', 'Aprovação não foi consumida.');
        $check($tools->automationDeactivate(10, 100, 'active', 'Permitida', 0)['status'] === 'inactive', 'Automação não foi desativada.');
        $denied(fn () => $tools->automationDeactivate(10, 100, 'active', 'Permitida', 0), 'Desativação concorrente foi aceita.');
        $check($pdo->query('SELECT status FROM automations WHERE id = 200')->fetchColumn() === 'inactive', 'Cliente não consentido foi alterado.');
        $check((int) $pdo->query("SELECT COUNT(*) FROM security_audit_log WHERE event_name IN ('mcp_operation_prepared','mcp_operation_approved','mcp_automation_activated','mcp_automation_deactivated')")->fetchColumn() === 4, 'Auditoria incompleta ou duplicada.');
        $second = $tools->automationActivatePrepare(10, 100, 'inactive', 'automation-prep-0002');
        app(McpApprovals::class)->decide($second['approval_id'], 1, false);
        $denied(fn () => $tools->automationActivate(10, 100, 'inactive', $second['expected_name'], $second['expected_version'], $second['approval_id']), 'Aprovação recusada foi utilizada.');
        $third = $tools->automationActivatePrepare(10, 100, 'inactive', 'automation-prep-0003');
        $pdo->prepare('UPDATE mcp_operation_approvals SET expires_at_epoch = :expired WHERE id = :id')->execute(['expired' => time() - 1, 'id' => $third['approval_id']]);
        $denied(fn () => app(McpApprovals::class)->decide($third['approval_id'], 1, true), 'Aprovação expirada foi aceita.');
        $stale = $tools->automationActivatePrepare(10, 100, 'inactive', 'automation-prep-0005');
        app(McpApprovals::class)->decide($stale['approval_id'], 1, true);
        $pdo->exec("UPDATE automations SET name = 'Renomeada', published_version = 2 WHERE id = 100");
        $denied(fn () => $tools->automationActivate(10, 100, 'inactive', $stale['expected_name'], $stale['expected_version'], $stale['approval_id']), 'Aprovação antiga ativou fluxo modificado.');
        $check($pdo->query('SELECT status FROM automations WHERE id = 100')->fetchColumn() === 'inactive', 'Falha de concorrência alterou automação.');
        $fourth = $tools->automationActivatePrepare(10, 100, 'inactive', 'automation-prep-0004');
        app(McpApprovals::class)->decide($fourth['approval_id'], 1, true);
        $auditFailure = $tools->automationActivatePrepare(10, 100, 'inactive', 'automation-prep-0006');
        app(McpApprovals::class)->decide($auditFailure['approval_id'], 1, true);
        $this->failingTrigger('audit_unavailable', 'INSERT', 'security_audit_log', null, 'auditoria indisponível');
        try {
            $tools->automationActivate(10, 100, 'inactive', $auditFailure['expected_name'], $auditFailure['expected_version'], $auditFailure['approval_id']);
            throw new RuntimeException('Ativação sem auditoria foi aceita.');
        } catch (PDOException) {
            $check($pdo->query('SELECT status FROM automations WHERE id = 100')->fetchColumn() === 'inactive', 'Falha de auditoria não reverteu ativação.');
            $check($pdo->query("SELECT status FROM mcp_operation_approvals WHERE id = '" . $auditFailure['approval_id'] . "'")->fetchColumn() === 'approved', 'Falha de auditoria consumiu aprovação.');
        }
        $check($repo->revoke($grant, 1), 'Revogação falhou.');
        $denied(fn () => $tools->automationActivate(10, 100, 'inactive', $fourth['expected_name'], $fourth['expected_version'], $fourth['approval_id']), 'Revogação não bloqueou execução aprovada.');
        $check($pdo->query('SELECT status FROM automations WHERE id = 100')->fetchColumn() === 'inactive', 'Revogação alterou automação.');
        // Original: MCP: aprovação autenticada vinculada, uso único, expiração, escopos, isolamento e automações OK

        // As conferências acima lançam exceção se o comportamento do original não se mantiver.
        $this->addToAssertionCount(1);
    }
}
