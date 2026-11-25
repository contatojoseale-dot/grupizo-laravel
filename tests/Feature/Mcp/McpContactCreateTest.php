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
use LogicException;
use PDOException;
use RuntimeException;
use Tests\Support\CampaignFixtures;
use Tests\Support\TruncatesDatabase;
use Tests\TestCase;

/**
 * Porte de tests/mcp_contact_create_smoke.php do original.
 */
final class McpContactCreateTest extends TestCase
{
    use CampaignFixtures;
    use TruncatesDatabase;

    public function testOriginalScenario(): void
    {
        config(['grupizo.legacy_env.MCP_WRITE_CONTACTS_ENABLED' => '1']);
        config(['grupizo.legacy_env.MCP_WRITE_CONTACT_CREATE_ENABLED' => '1']);
        config(['grupizo.legacy_env.MCP_WRITE_CONTACT_TAGS_ENABLED' => '1']);


        $pdo = LegacyDb::connection();
        $pdo->exec("INSERT INTO users (id,email,password_hash,email_verified_at) VALUES (1,'owner@example.test','x',CURRENT_TIMESTAMP)");
        $pdo->exec("INSERT INTO clients (id,user_id,name) VALUES (10,1,'Permitido'),(20,1,'Não consentido')");
        $this->legacyOrganizations();
        $pdo->exec("INSERT INTO contacts (id,client_id,name,phone,phone_normalized) VALUES (200,20,'Restrito','+5511888888888','5511888888888')");
        $pdo->exec("INSERT INTO contact_tags (id,client_id,name) VALUES (501,10,'VIP'),(502,20,'Reservada')");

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
        $readGrant = $repo->create(1, 'https://test.example/read', 'Antigo', [10], [McpScopes::READ_CONTACTS]);
        $readTools = new McpWriteTools(new McpTokenContext(1, $readGrant, $repo, [McpScopes::READ_CONTACTS]));
        $denied(fn () => $readTools->contactCreate(10, '11999999999', 'Ana', 'contact-create-0001'), 'Concessão anterior criou contato.');
        $createOnlyGrant = $repo->create(1, 'https://test.example/create', 'Criar', [10], [McpScopes::CREATE_CONTACTS]);
        $createOnlyTools = new McpWriteTools(new McpTokenContext(1, $createOnlyGrant, $repo, [McpScopes::CREATE_CONTACTS]));
        $denied(fn () => $createOnlyTools->contactCreate(10, '11999999999', 'Ana', 'contact-create-0001'), 'Criar sem editar permitiu UPSERT.');
        $grant = $repo->create(1, 'https://test.example/both', 'Ambos', [10], [McpScopes::CREATE_CONTACTS, McpScopes::EDIT_CONTACTS]);
        $wrongToken = new McpWriteTools(new McpTokenContext(1, $grant, $repo, [McpScopes::CREATE_CONTACTS]));
        $denied(fn () => $wrongToken->contactCreate(10, '11999999999', 'Ana', 'contact-create-0001'), 'Token sem editar criou contato.');
        $tools = new McpWriteTools(new McpTokenContext(1, $grant, $repo, [McpScopes::CREATE_CONTACTS, McpScopes::EDIT_CONTACTS]));
        $denied(fn () => $tools->contactCreate(20, '11999999999', 'Invasão', 'contact-cross-0001'), 'Criou contato em cliente não consentido.');
        $created = $tools->contactCreate(10, '11999999999', 'Ana', 'contact-create-0001');
        $check($created['created'] && !$created['updated'] && $created['contact_id'] > 0, 'Cadastro não criou contato.');
        $check($tools->contactCreate(10, '11999999999', 'Ana', 'contact-create-0001') === $created, 'Repetição não retornou resultado persistido.');
        $check((int) $pdo->query('SELECT COUNT(*) FROM contacts WHERE client_id = 10')->fetchColumn() === 1, 'Repetição duplicou contato.');
        $denied(fn () => $tools->contactCreate(10, '11999999999', 'Outro', 'contact-create-0001'), 'Reutilização de chave com dados diferentes foi aceita.');
        $updated = $tools->contactCreate(10, '11999999999', 'Ana Maria', 'contact-create-0002');
        $check(!$updated['created'] && $updated['updated'] && $updated['contact_id'] === $created['contact_id'], 'Contato existente não foi atualizado.');
        $check($pdo->query('SELECT name FROM contacts WHERE id = ' . $created['contact_id'])->fetchColumn() === 'Ana Maria', 'Atualização não persistiu.');
        $check($pdo->query('SELECT name FROM contacts WHERE id = 200')->fetchColumn() === 'Restrito', 'Cliente não consentido foi afetado.');
        $check((int) $pdo->query('SELECT COUNT(*) FROM campaign_broadcasts')->fetchColumn() === 0, 'Cadastro iniciou disparo.');
        $check((int) $pdo->query("SELECT COUNT(*) FROM security_audit_log WHERE event_name = 'mcp_contact_created_or_updated'")->fetchColumn() === 2, 'Auditoria não registrou apenas as duas operações reais.');
        $tagGrant = $repo->create(1, 'https://test.example/tags', 'Tags', [10], [McpScopes::EDIT_CONTACT_TAGS]);
        $tagTools = new McpWriteTools(new McpTokenContext(1, $tagGrant, $repo, [McpScopes::EDIT_CONTACT_TAGS]));
        $denied(fn () => $tagTools->contactTagAdd(20, 200, 502), 'Tag cruzou cliente não consentido.');
        $denied(fn () => $tagTools->contactTagAdd(10, $created['contact_id'], 502), 'Tag de outro cliente foi aplicada.');
        $check($tagTools->contactTagAdd(10, $created['contact_id'], 501)['changed'], 'Tag não foi adicionada.');
        $check(!$tagTools->contactTagAdd(10, $created['contact_id'], 501)['changed'], 'Tag repetida não foi idempotente.');
        $check($tagTools->contactTagRemove(10, $created['contact_id'], 501)['changed'], 'Tag não foi removida.');
        $check(!$tagTools->contactTagRemove(10, $created['contact_id'], 501)['changed'], 'Remoção repetida não foi idempotente.');
        $check((int) $pdo->query('SELECT COUNT(*) FROM contact_tag_assignments')->fetchColumn() === 0, 'Atribuição de tag permaneceu.');
        $check((int) $pdo->query("SELECT COUNT(*) FROM security_audit_log WHERE event_name IN ('mcp_contact_tag_added','mcp_contact_tag_removed')")->fetchColumn() === 2, 'Mudanças de tag não foram auditadas.');
        $pdo->prepare('UPDATE mcp_authorizations SET scopes_json = :scopes WHERE id = :id')->execute(['scopes' => json_encode([McpScopes::CREATE_CONTACTS]), 'id' => $grant]);
        $denied(fn () => $tools->contactCreate(10, '11999999999', 'Indevido', 'contact-create-0003'), 'Redução de permissão não teve efeito imediato.');
        $pdo->prepare('UPDATE mcp_authorizations SET scopes_json = :scopes WHERE id = :id')->execute(['scopes' => json_encode([McpScopes::CREATE_CONTACTS, McpScopes::EDIT_CONTACTS]), 'id' => $grant]);
        $this->failingTrigger('audit_unavailable', 'INSERT', 'security_audit_log', null, 'auditoria indisponível');
        try {
            $tools->contactCreate(10, '11777777777', 'Sem auditoria', 'contact-create-0004');
            throw new RuntimeException('Cadastro sem auditoria foi aceito.');
        } catch (PDOException) {
            $check((int) $pdo->query('SELECT COUNT(*) FROM contacts WHERE client_id = 10')->fetchColumn() === 1, 'Falha de auditoria não reverteu cadastro.');
        }
        config(['grupizo.legacy_env.MCP_WRITE_CONTACT_CREATE_ENABLED' => '0']);
        $denied(fn () => $tools->contactCreate(10, '11666666666', 'Desligado', 'contact-create-0005'), 'Flag não bloqueou cadastro.');
        config(['grupizo.legacy_env.MCP_WRITE_CONTACT_CREATE_ENABLED' => '1']);
        $check($repo->revoke($grant, 1), 'Revogação falhou.');
        $denied(fn () => $tools->contactCreate(10, '11666666666', 'Revogado', 'contact-create-0005'), 'Concessão revogada criou contato.');
        // Original: MCP: cadastro de contato, idempotência, escopos, isolamento, auditoria e revogação OK

        // As conferências acima lançam exceção se o comportamento do original não se mantiver.
        $this->addToAssertionCount(1);
    }
}
