<?php

declare(strict_types=1);

namespace Tests\Feature\Mcp;

use App\Domain\Mcp\McpAuthorizationRepository;
use App\Domain\Mcp\McpScopes;
use App\Support\LegacyDb;
use Illuminate\Support\Facades\DB;
use Tests\Support\CampaignFixtures;
use Tests\Support\TruncatesDatabase;
use Tests\TestCase;

/**
 * Página de aprovação de operações pedidas por aplicativos de IA (antes public/mcp-approval.php).
 */
final class McpApprovalPageTest extends TestCase
{
    use CampaignFixtures;
    use TruncatesDatabase;

    private const ID = 'abcdef0123456789abcdef0123456789abcdef0123456789';

    public function testGuestsAreSentToLogin(): void
    {
        $this->get('/mcp-approval.php?id=' . self::ID)->assertRedirect(route('login'));
    }

    public function testDisabledApprovalsOrInvalidIdsAreNotFound(): void
    {
        $workspace = $this->campaignWorkspace();
        config(['grupizo.legacy_env.MCP_ENABLED' => true, 'grupizo.legacy_env.MCP_WRITE_APPROVALS_ENABLED' => false]);
        $this->actingAs($workspace['owner'])->get('/mcp-approval.php?id=' . self::ID)->assertNotFound();

        $this->enable();
        $this->actingAs($workspace['owner'])->get('/mcp-approval.php?id=xyz')->assertNotFound();
        $this->actingAs($workspace['owner'])->get('/mcp-approval.php?id=' . self::ID)->assertNotFound();
    }

    public function testPendingApprovalIsShownAndCanBeApproved(): void
    {
        $this->enable();
        $workspace = $this->campaignWorkspace();
        $this->approval((int) $workspace['owner']->id, $workspace['client']);

        $this->actingAs($workspace['owner'])->get('/mcp-approval.php?id=' . self::ID)
            ->assertOk()
            ->assertSee(\__('settings.mcp.approval_action_contact_delete'))
            ->assertSee('Contato Ana');

        $this->actingAs($workspace['owner'])->post('/mcp-approval.php?id=' . self::ID, ['decision' => 'approve'])
            ->assertRedirect(route('mcp.approval', ['id' => self::ID]))
            ->assertSessionHas('mcp_approval_result', 'approved');
        self::assertSame('approved', DB::table('mcp_operation_approvals')->where('id', self::ID)->value('status'));

        // Depois da decisão, o link mostra só o resultado.
        $this->actingAs($workspace['owner'])->get('/mcp-approval.php?id=' . self::ID)
            ->assertOk()
            ->assertDontSee('name="decision"', false);
    }

    public function testDenyAndInvalidDecision(): void
    {
        $this->enable();
        $workspace = $this->campaignWorkspace();
        $this->approval((int) $workspace['owner']->id, $workspace['client']);

        $this->actingAs($workspace['owner'])->post('/mcp-approval.php?id=' . self::ID, ['decision' => 'talvez'])
            ->assertSessionHas('mcp_approval_error', \__('settings.mcp.approval_failed'));
        $this->actingAs($workspace['owner'])->post('/mcp-approval.php?id=' . self::ID, ['decision' => 'deny'])
            ->assertSessionHas('mcp_approval_result', 'denied');
        self::assertSame('denied', DB::table('mcp_operation_approvals')->where('id', self::ID)->value('status'));
    }

    public function testAnotherUsersApprovalIsNotFoundAndCannotBeDecided(): void
    {
        $this->enable();
        $workspace = $this->campaignWorkspace();
        $this->legacyOrganizations();
        $stranger = (int) DB::table('clients')->where('id', $workspace['foreignClient'])->value('user_id');
        $this->approval($stranger, $workspace['foreignClient']);

        $this->actingAs($workspace['owner'])->get('/mcp-approval.php?id=' . self::ID)->assertNotFound();
        $this->actingAs($workspace['owner'])->post('/mcp-approval.php?id=' . self::ID, ['decision' => 'approve'])
            ->assertSessionHas('mcp_approval_error', \__('settings.mcp.approval_failed'));
        self::assertSame('pending', DB::table('mcp_operation_approvals')->where('id', self::ID)->value('status'));
    }

    private function enable(): void
    {
        config([
            'grupizo.legacy_env.MCP_ENABLED' => true,
            'grupizo.legacy_env.MCP_WRITE_APPROVALS_ENABLED' => true,
            'grupizo.legacy_env.MCP_WRITE_CONTACT_DELETE_ENABLED' => true,
        ]);
    }

    private function approval(int $userId, int $clientId): void
    {
        $authorizationId = (new McpAuthorizationRepository(LegacyDb::connection()))
            ->create($userId, 'https://cliente.example/app.json', 'Assistente de Testes', [$clientId], [McpScopes::DELETE_CONTACTS]);
        DB::table('mcp_operation_approvals')->insert([
            'id' => self::ID, 'authorization_id' => $authorizationId, 'user_id' => $userId, 'client_id' => $clientId,
            'scope' => McpScopes::DELETE_CONTACTS, 'tool_name' => 'grupizo_contact_delete_execute',
            'params_sha256' => str_repeat('0', 64),
            'summary_json' => json_encode(['action_key' => 'contact_delete', 'resource' => 'Contato Ana'], JSON_THROW_ON_ERROR),
            'expires_at_epoch' => time() + 600,
        ]);
    }
}
