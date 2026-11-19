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
 * Porte de tests/mcp_contact_delete_approval_smoke.php do original.
 */
final class McpContactDeleteApprovalTest extends TestCase
{
    use CampaignFixtures;
    use TruncatesDatabase;

    public function testOriginalScenario(): void
    {
        config(['grupizo.legacy_env.MCP_WRITE_CONTACT_DELETE_ENABLED' => '1']);
        config(['grupizo.legacy_env.MCP_WRITE_APPROVALS_ENABLED' => '1']);


        $pdo = LegacyDb::connection();
        $pdo->exec("INSERT INTO users (id,email,password_hash,email_verified_at) VALUES (1,'owner@example.test','x',CURRENT_TIMESTAMP)");
        $pdo->exec("INSERT INTO clients (id,user_id,name) VALUES (10,1,'Permitido'),(20,1,'Não consentido')");
        $this->legacyOrganizations();
        $pdo->exec("INSERT INTO contacts (id,client_id,name,phone,phone_normalized) VALUES (100,10,'Ana','+5511999999999','5511999999999'),(101,10,'Bia','+5511888888888','5511888888888'),(200,20,'Restrito','+5511777777777','5511777777777')");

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
        $oldGrant = $repo->create(1, 'https://test.example/read', 'Leitura', [10], [McpScopes::READ_CONTACTS]);
        $oldTools = new McpWriteTools(new McpTokenContext(1, $oldGrant, $repo, [McpScopes::READ_CONTACTS]));
        $denied(fn () => $oldTools->contactDeletePrepare(10, 100, 'contact-delete-old-0001'), 'Concessão antiga preparou exclusão.');
        $grant = $repo->create(1, 'https://test.example/delete', 'Excluir', [10], [McpScopes::DELETE_CONTACTS]);
        $tools = new McpWriteTools(new McpTokenContext(1, $grant, $repo, [McpScopes::DELETE_CONTACTS]));
        $denied(fn () => $tools->contactDeletePrepare(20, 200, 'contact-delete-cross-0001'), 'Cliente não consentido foi autorizado.');
        $denied(fn () => $tools->contactDeletePrepare(10, 200, 'contact-delete-cross-0002'), 'Contato de outro cliente foi autorizado.');
        $prepared = $tools->contactDeletePrepare(10, 100, 'contact-delete-0001');
        $check($prepared['expected_name'] === 'Ana' && $prepared['expected_phone'] === '+5511999999999', 'Identidade não foi vinculada à preparação.');
        $check($tools->contactDeletePrepare(10, 100, 'contact-delete-0001') === $prepared, 'Repetição criou outra aprovação.');
        $denied(fn () => $tools->contactDelete(10, 100, 'Ana', '+5511999999999', $prepared['approval_id']), 'Exclusão sem confirmação foi aceita.');
        $denied(fn () => app(McpApprovals::class)->decide($prepared['approval_id'], 999, true), 'Outro usuário aprovou.');
        app(McpApprovals::class)->decide($prepared['approval_id'], 1, true);
        $denied(fn () => $tools->contactDelete(10, 100, 'Ana', '+5511000000000', $prepared['approval_id']), 'Parâmetro diferente foi aceito.');
        $check($tools->contactDelete(10, 100, 'Ana', '+5511999999999', $prepared['approval_id'])['deleted'], 'Contato aprovado não foi excluído.');
        $denied(fn () => $tools->contactDelete(10, 100, 'Ana', '+5511999999999', $prepared['approval_id']), 'Aprovação foi reutilizada.');
        $check((int) $pdo->query('SELECT COUNT(*) FROM contacts WHERE id = 100')->fetchColumn() === 0, 'Contato permaneceu.');
        $check((int) $pdo->query('SELECT COUNT(*) FROM contacts WHERE id = 200')->fetchColumn() === 1, 'Cliente não consentido foi alterado.');
        $stale = $tools->contactDeletePrepare(10, 101, 'contact-delete-0002');
        app(McpApprovals::class)->decide($stale['approval_id'], 1, true);
        $pdo->exec("UPDATE contacts SET name = 'Bia Atualizada' WHERE id = 101");
        $denied(fn () => $tools->contactDelete(10, 101, $stale['expected_name'], $stale['expected_phone'], $stale['approval_id']), 'Mudança posterior não bloqueou exclusão.');
        $check($pdo->query('SELECT name FROM contacts WHERE id = 101')->fetchColumn() === 'Bia Atualizada', 'Contato alterado foi excluído.');
        $check($pdo->query("SELECT status FROM mcp_operation_approvals WHERE id = '" . $stale['approval_id'] . "'")->fetchColumn() === 'approved', 'Tentativa concorrente consumiu aprovação.');
        $retry = $tools->contactDeletePrepare(10, 101, 'contact-delete-0003');
        app(McpApprovals::class)->decide($retry['approval_id'], 1, true);
        $this->failingTrigger('audit_unavailable', 'INSERT', 'security_audit_log', null, 'auditoria indisponível');
        try {
            $tools->contactDelete(10, 101, $retry['expected_name'], $retry['expected_phone'], $retry['approval_id']);
            throw new RuntimeException('Exclusão sem auditoria foi aceita.');
        } catch (PDOException) {
            $check((int) $pdo->query('SELECT COUNT(*) FROM contacts WHERE id = 101')->fetchColumn() === 1, 'Falha de auditoria não reverteu exclusão.');
            $check($pdo->query("SELECT status FROM mcp_operation_approvals WHERE id = '" . $retry['approval_id'] . "'")->fetchColumn() === 'approved', 'Falha de auditoria consumiu aprovação.');
        }
        $check($repo->revoke($grant, 1), 'Revogação falhou.');
        $denied(fn () => $tools->contactDelete(10, 101, $retry['expected_name'], $retry['expected_phone'], $retry['approval_id']), 'Revogação não bloqueou exclusão.');
        // Original: MCP: exclusão individual com aprovação, isolamento, concorrência, auditoria e revogação OK

        // As conferências acima lançam exceção se o comportamento do original não se mantiver.
        $this->addToAssertionCount(1);
    }
}
