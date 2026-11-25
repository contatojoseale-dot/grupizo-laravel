<?php

declare(strict_types=1);

namespace Tests\Feature\Mcp;

use App\Domain\Contacts\ContactRepository;
use App\Domain\Mcp\McpApprovals;
use App\Domain\Mcp\McpAuthorizationRepository;
use App\Domain\Mcp\McpContactImportTools;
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
 * Porte de tests/mcp_contacts_import_smoke.php do original.
 */
final class McpContactsImportTest extends TestCase
{
    use CampaignFixtures;
    use TruncatesDatabase;

    public function testOriginalScenario(): void
    {
        config(['grupizo.legacy_env.MCP_WRITE_CONTACTS_ENABLED' => '1']);
        config(['grupizo.legacy_env.MCP_WRITE_CONTACT_CREATE_ENABLED' => '1']);
        config(['grupizo.legacy_env.MCP_WRITE_CONTACT_IMPORT_ENABLED' => '1']);
        config(['grupizo.legacy_env.MCP_WRITE_APPROVALS_ENABLED' => '1']);


        $pdo = LegacyDb::connection();
        $pdo->exec("INSERT INTO users (id,email,password_hash,email_verified_at) VALUES (1,'owner@example.test','x',CURRENT_TIMESTAMP)");
        $pdo->exec("INSERT INTO clients (id,user_id,name) VALUES (10,1,'Permitido'),(20,1,'Não consentido')");
        $this->legacyOrganizations();
        $pdo->exec("INSERT INTO contacts (id,client_id,name,phone,phone_normalized) VALUES (100,10,'Anterior','+55 11 99999-1111','5511999991111'),(200,20,'Restrito','+55 11 99999-2222','5511999992222')");
        $pdo->exec("INSERT INTO contact_tags (id,client_id,name) VALUES (301,10,'VIP'),(302,20,'Restrita')");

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
        $readGrant = $repo->create(1, 'https://test.example/read', 'Leitura', [10], [McpScopes::READ_CONTACTS]);
        $reader = new McpContactImportTools(new McpTokenContext(1, $readGrant, $repo, [McpScopes::READ_CONTACTS]));
        $rows = [['phone' => '5511999991111', 'name' => 'Novo nome'], ['phone' => '5511999993333', 'name' => 'Novo contato']];
        $csv = base64_encode("Nome;Telefone\nNovo nome;5511999991111\nNovo contato;5511999993333\n");
        $denied(fn () => $reader->prepare(10, $rows, null, 'contacts-import-read-01'), 'Concessão de leitura preparou importação.');
        $denied(fn () => $reader->prepareCsv(10, $csv, null, 'contacts-import-csv-read-01'), 'Concessão de leitura leu CSV.');
        $partialGrant = $repo->create(1, 'https://test.example/partial', 'Parcial', [10], [McpScopes::IMPORT_CONTACTS, McpScopes::CREATE_CONTACTS]);
        $partial = new McpContactImportTools(new McpTokenContext(1, $partialGrant, $repo, [McpScopes::IMPORT_CONTACTS, McpScopes::CREATE_CONTACTS]));
        $denied(fn () => $partial->prepare(10, $rows, null, 'contacts-import-partial-01'), 'Importação sem escopo de edição foi aceita.');
        $grant = $repo->create(
            1,
            'https://test.example/import',
            'Importação',
            [10],
            [McpScopes::IMPORT_CONTACTS, McpScopes::CREATE_CONTACTS, McpScopes::EDIT_CONTACTS]
        );
        $tools = new McpContactImportTools(new McpTokenContext(
            1,
            $grant,
            $repo,
            [McpScopes::IMPORT_CONTACTS, McpScopes::CREATE_CONTACTS, McpScopes::EDIT_CONTACTS]
        ));
        $server = \Mcp\Server::builder()->setServerInfo('Contact Import Test', '0.1.0')
            ->addTool([$tools, 'prepare'], name: 'grupizo_contacts_import_prepare')
            ->addTool([$tools, 'prepareCsv'], name: 'grupizo_contacts_import_csv_prepare')
            ->addTool([$tools, 'import'], name: 'grupizo_contacts_import')->build();
        $check($server instanceof \Mcp\Server, 'SDK rejeitou esquema da importação.');
        $denied(fn () => $tools->prepareCsv(20, $csv, null, 'contacts-import-csv-cross-01'), 'CSV cruzou cliente não consentido.');
        $denied(fn () => $tools->prepareCsv(10, '../private.csv', null, 'contacts-import-csv-path-01'), 'Caminho em vez de base64 foi aceito.');
        $denied(fn () => $tools->prepareCsv(10, base64_encode("Nome;Telefone\nRuim;\0\n"), null, 'contacts-import-csv-nul-01'), 'CSV binário foi aceito.');
        $denied(fn () => $tools->prepareCsv(10, base64_encode("Nome,Telefone\n" . str_repeat("Contato,5511999990000\n", 21)), null, 'contacts-import-csv-limit-01'), 'CSV acima de 20 contatos foi aceito.');
        $csvPrepared = $tools->prepareCsv(10, $csv, null, 'contacts-import-csv-valid-01');
        $check(
            $csvPrepared['rows'][0]['name'] === $rows[0]['name']
            && $csvPrepared['rows'][0]['phone'] === $rows[0]['phone']
            && $csvPrepared['rows'][1]['name'] === $rows[1]['name']
            && $csvPrepared['rows'][1]['phone'] === $rows[1]['phone']
            && $csvPrepared['preview'] === ['found' => 2, 'new' => 1, 'existing' => 1]
            && (int) $pdo->query('SELECT COUNT(*) FROM contacts')->fetchColumn() === 2,
            'CSV não usou o parser compartilhado ou gravou durante a prévia.'
        );
        $denied(fn () => $tools->prepare(20, [['phone' => '5511999992222', 'name' => 'Errado']], null, 'contacts-import-other-01'), 'Cliente não consentido foi aceito.');
        $denied(fn () => $tools->prepare(10, $rows, 302, 'contacts-import-tag-01'), 'Tag de outro cliente foi aceita.');
        $denied(fn () => $tools->prepare(10, [$rows[0], $rows[0]], null, 'contacts-import-dupe-01'), 'Duplicado no lote foi aceito.');
        $prepared = $tools->prepare(10, $rows, null, 'contacts-import-valid-01');
        $check($prepared['preview'] === ['found' => 2, 'new' => 1, 'existing' => 1]
            && (int) $pdo->query('SELECT COUNT(*) FROM contacts')->fetchColumn() === 2, 'Prévia alterou contatos ou contagem.');
        $check($tools->prepare(10, $rows, null, 'contacts-import-valid-01') === $prepared, 'Prévia não foi idempotente.');
        $denied(fn () => $tools->import(10, $prepared['rows'], null, $prepared['expected_state'], $prepared['approval_id']), 'Importação sem aprovação foi aceita.');
        app(McpApprovals::class)->decide($prepared['approval_id'], 1, true);
        $denied(fn () => $tools->import(
            10,
            [['phone' => '5511999991111', 'name' => 'Divergente'], $prepared['rows'][1]],
            null,
            $prepared['expected_state'],
            $prepared['approval_id']
        ), 'Parâmetros divergentes foram aceitos.');
        $result = $tools->import(10, $prepared['rows'], null, $prepared['expected_state'], $prepared['approval_id']);
        $check(
            $result['stats']['new'] === 1 && $result['stats']['updated'] === 1 && $result['stats']['skipped'] === 0,
            'Importador real não confirmou o lote.'
        );
        $check($pdo->query('SELECT name FROM contacts WHERE id = 100')->fetchColumn() === 'Novo nome'
            && (int) $pdo->query('SELECT COUNT(*) FROM contacts')->fetchColumn() === 3, 'Dados não foram importados ou duplicaram.');
        $check($tools->import(10, $prepared['rows'], null, $prepared['expected_state'], $prepared['approval_id']) === $result
            && (int) $pdo->query('SELECT COUNT(*) FROM contacts')->fetchColumn() === 3, 'Retry duplicou contatos.');
        $check((int) $pdo->query("SELECT COUNT(*) FROM security_audit_log WHERE event_name = 'mcp_contacts_imported'")->fetchColumn() === 1, 'Auditoria ausente ou duplicada.');
        $conflict = $tools->prepare(10, [['phone' => '5511999991111', 'name' => 'Outro nome']], null, 'contacts-import-conflict-01');
        app(McpApprovals::class)->decide($conflict['approval_id'], 1, true);
        $pdo->exec("UPDATE contacts SET name = 'Edição no painel' WHERE id = 100");
        $denied(
            fn () => $tools->import(10, $conflict['rows'], null, $conflict['expected_state'], $conflict['approval_id']),
            'Alteração concorrente foi sobrescrita.'
        );
        $check($pdo->query('SELECT name FROM contacts WHERE id = 100')->fetchColumn() === 'Edição no painel', 'Conflito não preservou o painel.');
        $audit = $tools->prepare(10, [['phone' => '5511999994444', 'name' => 'Sem auditoria']], null, 'contacts-import-audit-01');
        app(McpApprovals::class)->decide($audit['approval_id'], 1, true);
        $this->failingTrigger('audit_unavailable', 'INSERT', 'security_audit_log', null, 'auditoria indisponível');
        try {
            $tools->import(10, $audit['rows'], null, $audit['expected_state'], $audit['approval_id']);
            throw new RuntimeException('Importação sem auditoria foi aceita.');
        } catch (PDOException) {
            $check(
                app(ContactRepository::class)->equivalentContactId(10, '5511999994444') === null,
                'Falha de auditoria não reverteu a importação.'
            );
        }
        $check($repo->revoke($grant, 1), 'Revogação falhou.');
        $denied(
            fn () => $tools->import(10, $prepared['rows'], null, $prepared['expected_state'], $prepared['approval_id']),
            'Revogação manteve replay de escrita.'
        );
        config(['grupizo.legacy_env.MCP_WRITE_CONTACT_IMPORT_ENABLED' => '0']);
        $check(!in_array(McpScopes::IMPORT_CONTACTS, app(McpScopes::class)->available(), true), 'Flag não ocultou a permissão.');
        // Original: MCP: importação aprovada de contatos, deduplicação, concorrência, isolamento, auditoria e revogação OK

        // As conferências acima lançam exceção se o comportamento do original não se mantiver.
        $this->addToAssertionCount(1);
    }
}
