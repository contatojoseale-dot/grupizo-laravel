<?php

declare(strict_types=1);

namespace Tests\Feature\Mcp;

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
 * Porte de tests/mcp_contact_write_smoke.php do original.
 */
final class McpContactWriteTest extends TestCase
{
    use CampaignFixtures;
    use TruncatesDatabase;

    public function testOriginalScenario(): void
    {
        config(['grupizo.legacy_env.MCP_WRITE_CONTACTS_ENABLED' => '1']);


        $pdo = LegacyDb::connection();
        $pdo->exec("INSERT INTO users (id,email,password_hash,email_verified_at) VALUES (1,'owner@example.test','x',CURRENT_TIMESTAMP)");
        $pdo->exec("INSERT INTO clients (id,user_id,name) VALUES (10,1,'Permitido'),(20,1,'Não consentido')");
        $this->legacyOrganizations();
        $pdo->exec("INSERT INTO contacts (id,client_id,name,phone,phone_normalized) VALUES (100,10,'Anterior','+5511999999999','5511999999999'),(200,20,'Restrito','+5511888888888','5511888888888')");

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
        $oldGrant = $repo->create(1, 'https://test.example/metadata', 'Antigo', [10], [McpScopes::READ_CONTACTS]);
        $oldTools = new McpWriteTools(new McpTokenContext(1, $oldGrant, $repo, [McpScopes::READ_CONTACTS]));
        $denied(fn () => $oldTools->contactUpdate(10, 100, 'Anterior', 'Novo'), 'Concessão somente leitura alterou contato.');
        $grant = $repo->create(1, 'https://test.example/metadata', 'Novo', [10], [McpScopes::EDIT_CONTACTS]);
        $tokenWithoutWrite = new McpWriteTools(new McpTokenContext(1, $grant, $repo, [McpScopes::READ_CONTACTS]));
        $denied(fn () => $tokenWithoutWrite->contactUpdate(10, 100, 'Anterior', 'Novo'), 'Token sem escrita alterou contato.');
        $tools = new McpWriteTools(new McpTokenContext(1, $grant, $repo, [McpScopes::EDIT_CONTACTS]));
        $server = \Mcp\Server::builder()->setServerInfo('Grupizo Write Test', '0.1.0')
            ->addTool([$tools, 'contactUpdate'], name: 'grupizo_contact_update', annotations: new \Mcp\Schema\ToolAnnotations(readOnlyHint: false, destructiveHint: true, idempotentHint: true))
            ->build();
        $check($server instanceof \Mcp\Server, 'SDK rejeitou o esquema da ferramenta de escrita.');
        $denied(fn () => $tools->contactUpdate(20, 200, 'Restrito', 'Invasão'), 'Alteração cruzou cliente não consentido.');
        $denied(fn () => $tools->contactUpdate(10, 100, 'Nome errado', 'Novo'), 'Conflito de edição não foi detectado.');
        $result = $tools->contactUpdate(10, 100, 'Anterior', 'Novo');
        $check($result['changed'] && $result['name'] === 'Novo', 'Nome não foi alterado.');
        $check($pdo->query('SELECT name FROM contacts WHERE id = 100')->fetchColumn() === 'Novo', 'Persistência falhou.');
        $check($pdo->query('SELECT name FROM contacts WHERE id = 200')->fetchColumn() === 'Restrito', 'Contato não consentido foi alterado.');
        $check((int) $pdo->query("SELECT COUNT(*) FROM security_audit_log WHERE event_name = 'mcp_contact_updated'")->fetchColumn() === 1, 'Edição não foi auditada.');
        $pdo->prepare('UPDATE mcp_authorizations SET scopes_json = :scopes WHERE id = :id')->execute(['scopes' => json_encode([McpScopes::READ_CONTACTS]), 'id' => $grant]);
        $denied(fn () => $tools->contactUpdate(10, 100, 'Novo', 'Escopo removido'), 'Redução de permissão não teve efeito imediato.');
        $pdo->prepare('UPDATE mcp_authorizations SET scopes_json = :scopes WHERE id = :id')->execute(['scopes' => json_encode([McpScopes::EDIT_CONTACTS]), 'id' => $grant]);
        $check($tools->contactUpdate(10, 100, 'Novo', 'Novo')['changed'] === false, 'Repetição idempotente mudou contato.');
        $denied(fn () => $tools->contactUpdate(10, 100, 'Anterior', 'Outro'), 'Edição concorrente sobrescreveu contato.');
        $this->failingTrigger('audit_unavailable', 'INSERT', 'security_audit_log', null, 'auditoria indisponível');
        try {
            $tools->contactUpdate(10, 100, 'Novo', 'Sem auditoria');
            throw new RuntimeException('Edição sem auditoria foi aceita.');
        } catch (PDOException) {
            $check($pdo->query('SELECT name FROM contacts WHERE id = 100')->fetchColumn() === 'Novo', 'Falha de auditoria não reverteu edição.');
        }
        config(['grupizo.legacy_env.MCP_WRITE_CONTACTS_ENABLED' => '0']);
        $denied(fn () => $tools->contactUpdate(10, 100, 'Novo', 'Desligado'), 'Chave de desativação não bloqueou a escrita.');
        config(['grupizo.legacy_env.MCP_WRITE_CONTACTS_ENABLED' => '1']);
        $check($repo->revoke($grant, 1), 'Revogação falhou.');
        $denied(fn () => $tools->contactUpdate(10, 100, 'Novo', 'Revogado'), 'Concessão revogada continuou editando.');
        $check($pdo->query('SELECT name FROM contacts WHERE id = 100')->fetchColumn() === 'Novo', 'Revogação alterou dados.');
        // Original: MCP: edição de contato, isolamento, escopo do token, concorrência e revogação OK

        // As conferências acima lançam exceção se o comportamento do original não se mantiver.
        $this->addToAssertionCount(1);
    }
}
