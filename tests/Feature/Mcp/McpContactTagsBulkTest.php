<?php

declare(strict_types=1);

namespace Tests\Feature\Mcp;

use App\Domain\Contacts\ContactRepository;
use App\Domain\Mcp\McpApprovals;
use App\Domain\Mcp\McpAuthorizationRepository;
use App\Domain\Mcp\McpContactTagTools;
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
 * Porte de tests/mcp_contact_tags_bulk_smoke.php do original.
 */
final class McpContactTagsBulkTest extends TestCase
{
    use CampaignFixtures;
    use TruncatesDatabase;

    public function testOriginalScenario(): void
    {
        config(['grupizo.legacy_env.MCP_WRITE_TAG_CREATE_ENABLED' => '1']);
        config(['grupizo.legacy_env.MCP_WRITE_TAG_BULK_ENABLED' => '1']);
        config(['grupizo.legacy_env.MCP_WRITE_CONTACT_TAGS_ENABLED' => '1']);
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
        $denied = static function (callable $action): void {
            try {
                $action();
            } catch (DomainException|InvalidArgumentException|LogicException) {
                return;
            }
            throw new RuntimeException('Unauthorized action accepted.');
        };
        $repo = new McpAuthorizationRepository($pdo);
        $grant = $repo->create(1, 'https://test.example/tags', 'Tags', [10], [McpScopes::CREATE_CONTACT_TAGS,McpScopes::BULK_CONTACT_TAGS]);
        $tools = new McpContactTagTools(new McpTokenContext(1, $grant, $repo));
        $old = $repo->create(1, 'https://test.example/old-tags', 'Old', [10], [McpScopes::READ_CONTACTS,McpScopes::EDIT_CONTACT_TAGS]);
        $oldTools = new McpContactTagTools(new McpTokenContext(1, $old, $repo));
        $denied(fn () => $oldTools->create(10, 'VIP', 'tag-create-old-0001'));
        $tag = $tools->create(10, '  VIP  ', 'tag-create-new-0001');
        $check($tools->create(10, 'VIP', 'tag-create-new-0001') === $tag, 'Create replay changed result');
        $check($tools->create(10, 'VIP', 'tag-create-new-0002')['tag_id'] === $tag['tag_id'], 'Tag duplicated');
        $denied(fn () => $tools->create(10, 'Other', 'tag-create-new-0001'));
        $denied(fn () => $tools->create(20, 'Other', 'tag-create-cross-0001'));
        $id = $tag['tag_id'];
        $denied(fn () => $tools->prepare(10, [100,200], $id, false, 'tag-prepare-cross-0001'));
        $denied(fn () => $oldTools->prepare(10, [100,101], $id, false, 'tag-prepare-old-0001'));
        $prepared = $tools->prepare(10, [101,100], $id, false, 'tag-prepare-new-0001');
        $check((int)$pdo->query('SELECT COUNT(*) FROM contact_tag_assignments')->fetchColumn() === 0, 'Prepare changed tags');
        $denied(fn () => $tools->execute(10, [100,101], $id, false, $prepared['expected_version'], $prepared['approval_id']));
        app(McpApprovals::class)->decide($prepared['approval_id'], 1, true);
        $denied(fn () => $tools->execute(10, [100], $id, false, $prepared['expected_version'], $prepared['approval_id']));
        $done = $tools->execute(10, [100,101], $id, false, $prepared['expected_version'], $prepared['approval_id']);
        $check($done['changed'] === 2, 'Bulk did not apply');
        $check($tools->execute(10, [101,100], $id, false, $prepared['expected_version'], $prepared['approval_id']) === $done, 'Replay not persistent');
        $stale = $tools->prepare(10, [100,101], $id, true, 'tag-prepare-stale-0001');
        app(McpApprovals::class)->decide($stale['approval_id'], 1, true);
        app(ContactRepository::class)->bulkTag(10, 1, [100], $id, true);
        $denied(fn () => $tools->execute(10, [100,101], $id, true, $stale['expected_version'], $stale['approval_id']));
        $retry = $tools->prepare(10, [100,101], $id, true, 'tag-prepare-retry-0001');
        app(McpApprovals::class)->decide($retry['approval_id'], 1, true);
        $this->failingTrigger('tag_audit_failure', 'INSERT', 'security_audit_log', "NEW.event_name='mcp_contact_tags_bulk_changed'", 'controlled audit fault');
        try {
            $tools->execute(10, [100,101], $id, true, $retry['expected_version'], $retry['approval_id']);
            throw new LogicException('Audit failure ignored');
        } catch (PDOException) {
        }
        $check((int)$pdo->query('SELECT COUNT(*) FROM contact_tag_assignments')->fetchColumn() === 1, 'Audit failure did not roll back');
        $this->dropFailingTrigger('tag_audit_failure', 'security_audit_log');
        $check($tools->execute(10, [100,101], $id, true, $retry['expected_version'], $retry['approval_id'])['changed'] === 1, 'Retry after rollback failed');
        $check($repo->revoke($grant, 1), 'Revoke failed');
        $denied(fn () => $tools->execute(10, [100,101], $id, false, $prepared['expected_version'], $prepared['approval_id']));
        // Original: MCP contact tags: create, approved bulk, isolation, state conflict, replay, audit rollback and revocation OK

        // As conferências acima lançam exceção se o comportamento do original não se mantiver.
        $this->addToAssertionCount(1);
    }
}
