<?php

declare(strict_types=1);

namespace Tests\Feature\Reports;

use App\Domain\Clients\ClientContext;
use App\Domain\Reports\ReportPdfService;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Telas de Relatórios (antes reports.php, report.php, report-pdf.php e report-print.php).
 */
final class ReportsScreenTest extends TestCase
{
    use RefreshDatabase;

    private const SECTIONS = ['summary', 'analysis', 'growth', 'communities', 'contacts', 'broadcasts', 'health', 'incidents', 'insights'];

    public function testGuestsAreSentToLogin(): void
    {
        $this->get(route('reports.index'))->assertRedirect(route('login'));
        $this->get(route('reports.show', ['report' => 1]))->assertRedirect(route('login'));
        $this->get(route('reports.pdf', ['report' => 1]))->assertRedirect(route('login'));
    }

    public function testWithoutAnActiveClientTheDashboardOpens(): void
    {
        $workspace = $this->workspace();
        DB::table('clients')->insert(['user_id' => $workspace['owner']->id, 'name' => 'Outro cliente', 'created_at' => now(), 'updated_at' => now()]);

        $this->actingAs($workspace['owner'])->get(route('reports.index'))->assertRedirect(route('dashboard'));
    }

    public function testEmptyLibraryListsTheClientsCampaigns(): void
    {
        $workspace = $this->workspace();
        $this->deletedCampaign($workspace);

        $this->asOwner($workspace)->get(route('reports.index'))
            ->assertOk()
            ->assertSee('class="reports-main"', false)
            ->assertSee('class="reports-empty"', false)
            ->assertSee('<option value="' . $workspace['campaign'] . '">Lançamento</option>', false)
            ->assertDontSee('Campanha excluída')
            ->assertDontSee('Campanha alheia')
            ->assertDontSee('data-auto-open', false)
            ->assertSee('href="' . route('reports.index') . '"', false);
    }

    public function testCampaignParameterPreselectsAndOpensTheDialog(): void
    {
        $workspace = $this->workspace();

        $this->asOwner($workspace)->get(route('reports.index', ['campaign' => $workspace['campaign']]))
            ->assertOk()
            ->assertSee('data-report-dialog data-auto-open', false)
            ->assertSee('<option value="' . $workspace['campaign'] . '" selected>Lançamento</option>', false);
        $this->asOwner($workspace)->get(route('reports.index', ['campaign' => $workspace['foreignCampaign']]))
            ->assertOk()
            ->assertDontSee('data-auto-open', false);
        $this->asOwner($workspace)->get(route('reports.index', ['new' => '1']))->assertSee('data-auto-open', false);
    }

    public function testGeneratingAReportOpensIt(): void
    {
        $workspace = $this->workspace();

        $response = $this->asOwner($workspace)->post(route('reports.store'), [
            'action' => 'generate', 'campaign_id' => (string) $workspace['campaign'], 'period' => 'last_7_days',
            'title' => 'Relatório de teste', 'sections' => self::SECTIONS,
        ]);
        $report = DB::table('performance_reports')->first();
        self::assertNotNull($report);
        $response->assertRedirect(route('reports.show', ['report' => $report->id]));
        self::assertSame('completed', $report->status);
        self::assertSame('Relatório de teste', $report->title);
        self::assertTrue(DB::table('security_audit_log')->where('event_name', 'performance_report_generated')->exists());

        $this->asOwner($workspace)->get(route('reports.show', ['report' => $report->id]))
            ->assertOk()
            ->assertSee('class="report-view-main"', false)
            ->assertSee('class="report-preview-shell"', false)
            ->assertSee('href="' . route('reports.pdf', ['report' => $report->id]) . '"', false);

        $this->asOwner($workspace)->get(route('reports.index'))
            ->assertOk()
            ->assertSee('Relatório de teste')
            ->assertSee('class="report-list-status is-completed"', false);
    }

    public function testDefaultTitleUsesTheMonthOfThePeriodEnd(): void
    {
        $workspace = $this->workspace();

        $this->asOwner($workspace)->post(route('reports.store'), [
            'action' => 'generate', 'campaign_id' => (string) $workspace['campaign'], 'period' => 'custom',
            'period_start' => '2026-03-01', 'period_end' => '2026-03-31', 'sections' => ['summary'],
        ]);
        self::assertSame(__('reports.default_title', ['month' => '03/2026']), DB::table('performance_reports')->value('title'));
    }

    public function testGenerationValidations(): void
    {
        $workspace = $this->workspace();
        $cases = [
            [['action' => 'outra'], __('reports.feedback.invalid_action')],
            [['action' => 'generate', 'campaign_id' => 'abc'], __('reports.feedback.select_campaign')],
            [['action' => 'generate', 'campaign_id' => (string) $workspace['campaign'], 'title' => 'AB', 'sections' => ['summary']], __('reports.feedback.invalid_title')],
            [['action' => 'generate', 'campaign_id' => (string) $workspace['foreignCampaign'], 'sections' => ['summary']], 'A campanha selecionada não pertence a este cliente.'],
            [['action' => 'generate', 'campaign_id' => (string) $workspace['campaign'], 'sections' => []], 'Escolha pelo menos uma seção para o relatório.'],
        ];
        foreach ($cases as [$input, $message]) {
            $this->asOwner($workspace)->post(route('reports.store'), $input)
                ->assertRedirect(route('reports.index'))
                ->assertSessionHas('error', $message);
        }
        self::assertSame(0, DB::table('performance_reports')->count());
    }

    public function testUnfinishedReportsAreNotShown(): void
    {
        $workspace = $this->workspace();
        $pending = $this->insertReport($workspace, 'processing');

        $this->asOwner($workspace)->get(route('reports.show', ['report' => $pending]))
            ->assertRedirect(route('reports.index'))
            ->assertSessionHas('error', __('reports.view.not_available'));
        $this->asOwner($workspace)->get(route('reports.pdf', ['report' => $pending]))->assertNotFound();
        $this->asOwner($workspace)->get(route('reports.show', ['report' => 'abc']))->assertNotFound();
    }

    public function testReportsOfOtherUsersAreNotShown(): void
    {
        $workspace = $this->workspace();
        $stranger = User::factory()->create(['email' => 'outro-relatorios@example.test']);
        $strangerOrganization = (int) DB::table('organizations')->insertGetId(['owner_user_id' => $stranger->id, 'name' => 'Outra empresa', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('organization_members')->insert([
            'organization_id' => $strangerOrganization, 'user_id' => $stranger->id, 'invited_name' => 'Outro', 'email' => $stranger->email,
            'role' => 'owner', 'all_clients' => true, 'status' => 'active', 'created_at' => now(), 'updated_at' => now(),
        ]);
        $completed = $this->insertReport($workspace, 'completed');
        $this->actingAs($stranger)->get(route('reports.show', ['report' => $completed]))->assertNotFound();
        $this->actingAs($stranger)->get(route('reports.pdf', ['report' => $completed]))->assertNotFound();
    }

    public function testSignedPrintPageRendersWithoutLogin(): void
    {
        $workspace = $this->workspace();
        $reportId = $this->insertReport($workspace, 'completed');

        $url = app(ReportPdfService::class)->signedRenderUrl($reportId);
        self::assertStringContainsString('/reports/print?', $url);
        $this->get($url)
            ->assertOk()
            ->assertHeader('Cache-Control', 'no-store, private')
            ->assertSee('window.__GRUPIZO_REPORT_READY__=true', false);

        $this->get(str_replace('signature=', 'signature=0', $url))->assertForbidden();
        $this->get(route('reports.print', ['report' => $reportId, 'expires' => time() + 60, 'signature' => str_repeat('a', 64)]))->assertForbidden();
    }

    /**
     * Dono com um cliente (ativo), uma campanha dele e uma campanha de outro dono.
     *
     * @return array{owner: User, client: int, campaign: int, foreignCampaign: int}
     */
    private function workspace(): array
    {
        $owner = User::factory()->create(['email' => 'dono-relatorios@example.test']);
        $organizationId = (int) DB::table('organizations')->insertGetId(['owner_user_id' => $owner->id, 'name' => 'Empresa Relatórios', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('organization_members')->insert([
            'organization_id' => $organizationId, 'user_id' => $owner->id, 'invited_name' => 'Dono', 'email' => $owner->email,
            'role' => 'owner', 'all_clients' => true, 'status' => 'active', 'created_at' => now(), 'updated_at' => now(),
        ]);
        $client = (int) DB::table('clients')->insertGetId(['user_id' => $owner->id, 'name' => 'Cliente Relatórios', 'created_at' => now(), 'updated_at' => now()]);
        $stranger = User::factory()->create(['email' => 'alheio-relatorios@example.test']);
        $foreignClient = (int) DB::table('clients')->insertGetId(['user_id' => $stranger->id, 'name' => 'Cliente Alheio', 'created_at' => now(), 'updated_at' => now()]);

        return [
            'owner' => $owner,
            'client' => $client,
            'campaign' => $this->insertCampaign($client, 'Lançamento'),
            'foreignCampaign' => $this->insertCampaign($foreignClient, 'Campanha alheia'),
        ];
    }

    private function insertCampaign(int $clientId, string $name): int
    {
        $accountId = (int) DB::table('whatsapp_accounts')->insertGetId([
            'client_id' => $clientId, 'connection_id' => bin2hex(random_bytes(16)), 'display_name' => 'Número',
            'phone_number' => '55119' . random_int(10000000, 99999999), 'connection_status' => 'connected',
        ]);

        return (int) DB::table('campaigns')->insertGetId([
            'client_id' => $clientId, 'whatsapp_account_id' => $accountId, 'name' => $name, 'message_text' => 'Mensagem',
            'status' => 'active', 'audience_type' => 'groups', 'structure_type' => 'community', 'group_name' => 'VIP', 'group_capacity' => 1000,
        ]);
    }

    /** @param array{owner: User, client: int, campaign: int, foreignCampaign: int} $workspace */
    private function deletedCampaign(array $workspace): void
    {
        $id = $this->insertCampaign($workspace['client'], 'Campanha excluída');
        DB::table('campaigns')->where('id', $id)->update(['deleted_at' => now()]);
    }

    /** @param array{owner: User, client: int, campaign: int, foreignCampaign: int} $workspace */
    private function insertReport(array $workspace, string $status): int
    {
        return (int) DB::table('performance_reports')->insertGetId([
            'public_id' => bin2hex(random_bytes(16)), 'client_id' => $workspace['client'], 'campaign_id' => $workspace['campaign'],
            'campaign_name_snapshot' => 'Lançamento', 'title' => 'Relatório ' . $status, 'period_start' => '2026-01-01',
            'period_end' => '2026-01-31', 'sections_json' => json_encode(self::SECTIONS), 'status' => $status,
            'created_by' => $workspace['owner']->id,
        ]);
    }

    /** @param array{owner: User, client: int, campaign: int, foreignCampaign: int} $workspace */
    private function asOwner(array $workspace): self
    {
        return $this->actingAs($workspace['owner'])->withSession([ClientContext::SESSION_KEY => $workspace['client']]);
    }
}
