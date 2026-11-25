<?php

declare(strict_types=1);

namespace Tests\Feature\Settings;

use App\Domain\Workers\ExternalWorkerApi;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Tela de Workers (antes public/settings-workers.php e api/workers-status.php), com o conector simulado.
 */
final class WorkersSettingsScreenTest extends TestCase
{
    use RefreshDatabase;

    private const ALPHA = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';

    public function testGuestsAreSentToLogin(): void
    {
        $this->get(route('settings.workers'))->assertRedirect(route('login'));
        $this->get(route('settings.workers.status'))->assertRedirect(route('login'));
    }

    public function testOnlyInstallationAdministratorsGetIn(): void
    {
        $user = $this->owner(administrator: false);

        $this->actingAs($user)->get(route('settings.workers'))->assertForbidden();
        $this->actingAs($user)->post(route('settings.workers.update'), ['action' => 'create', 'name' => 'Worker'])->assertForbidden();
        $this->actingAs($user)->getJson(route('settings.workers.status'))->assertForbidden();
        self::assertSame(0, DB::table('worker_nodes')->count());
    }

    public function testEmptyPageWithoutWorkersOrConnector(): void
    {
        $admin = $this->owner();
        $this->fakeConnector(null);

        $this->actingAs($admin)->get(route('settings.workers'))
            ->assertOk()
            ->assertSee('class="settings-card workers-card"', false)
            ->assertSee('data-workers-status-url="' . route('settings.workers.status') . '"', false)
            ->assertSee('data-mcp-copy-success="' . __('installation.workers_copied') . '"', false)
            ->assertSee('href="' . route('settings.workers') . '"', false)
            ->assertSee(__('installation.workers_mode_direct'))
            ->assertSee(__('installation.workers_none'))
            ->assertSee(__('installation.workers_whatsapp_unavailable'))
            ->assertDontSee('class="mcp-address"', false);
    }

    public function testCreatingAPairingShowsTheInstallCommandOnce(): void
    {
        $admin = $this->owner();
        $this->fakeConnector(null);
        config(['app.url' => 'https://painel.example.test']);

        $this->actingAs($admin)
            ->post(route('settings.workers.update'), ['action' => 'create', 'name' => 'Worker São Paulo'])
            ->assertRedirect(route('settings.workers'));
        self::assertSame('Worker São Paulo', DB::table('worker_nodes')->value('name'));

        $page = $this->actingAs($admin)->get(route('settings.workers'))->assertOk();
        $command = $this->installCommand((string) $page->getContent());
        self::assertNotNull($command);
        $code = substr($command, (int) strrpos($command, ' ') + 1);
        self::assertSame(hash('sha256', $code), DB::table('worker_nodes')->value('pairing_hash'));
        $page->assertSee('Worker São Paulo')->assertSee(__('installation.workers_pending_help'));

        // O código só aparece na primeira visita depois de gerado.
        self::assertNull($this->installCommand((string) $this->actingAs($admin)->get(route('settings.workers'))->getContent()));
    }

    public function testInstallCommandNeedsAnHttpsAddress(): void
    {
        $admin = $this->owner();
        $this->fakeConnector(null);
        config(['app.url' => 'http://painel.example.test']);

        $this->actingAs($admin)->post(route('settings.workers.update'), ['action' => 'create', 'name' => '']);
        self::assertStringStartsWith('Worker ', (string) DB::table('worker_nodes')->value('name'));
        self::assertNull($this->installCommand((string) $this->actingAs($admin)->get(route('settings.workers'))->getContent()));
    }

    public function testPairedWorkersShowMetricsAndOutdatedVersions(): void
    {
        $admin = $this->owner();
        $this->fakeConnector(null);
        config(['app.url' => 'https://painel.example.test']);
        DB::table('worker_nodes')->insert([
            'name' => 'Worker Antigo', 'paired_at' => now(), 'last_seen_at' => now(), 'version' => 'grupizo-worker/1.0',
            'metrics_json' => json_encode(['cpu_percent' => 91, 'cpu_count' => 4, 'mem_used' => 1073741824, 'mem_total' => 4294967296, 'jobs_last_minute' => 30]),
            'metrics_at' => now(),
        ]);

        $this->actingAs($admin)->get(route('settings.workers'))
            ->assertOk()
            ->assertSee('class="worker-node is-online is-busy"', false)
            ->assertSee(__('installation.workers_mode_worker'))
            ->assertSee('4 ' . __('installation.workers_cores'))
            ->assertSee('1,0 GB ' . __('installation.workers_of') . ' 4,0 GB')
            ->assertSee('0,50 ' . __('installation.workers_per_second'))
            ->assertSee(__('installation.workers_update_hint'))
            ->assertSee('curl -fsSL https://painel.example.test/worker/install.sh | sudo bash -s -- update');
    }

    public function testUpToDateWorkerWithoutMetrics(): void
    {
        $admin = $this->owner();
        $this->fakeConnector(null);
        DB::table('worker_nodes')->insert(['name' => 'Worker Novo', 'paired_at' => now(), 'last_seen_at' => now()->subHour(), 'version' => ExternalWorkerApi::LATEST_WORKER_VERSION]);

        $this->actingAs($admin)->get(route('settings.workers'))
            ->assertOk()
            ->assertSee('class="worker-node is-offline"', false)
            ->assertSee(__('installation.workers_no_metrics'))
            ->assertDontSee(__('installation.workers_update_hint'));
    }

    public function testRevokingAWorker(): void
    {
        $admin = $this->owner();
        $workerId = (int) DB::table('worker_nodes')->insertGetId(['name' => 'Worker', 'paired_at' => now(), 'token_hash' => str_repeat('f', 64)]);

        $this->actingAs($admin)
            ->post(route('settings.workers.update'), ['action' => 'revoke', 'worker_id' => (string) $workerId])
            ->assertRedirect(route('settings.workers'))
            ->assertSessionHas('settings_success', __('installation.workers_revoked'));
        $row = DB::table('worker_nodes')->where('id', $workerId)->first();
        self::assertNotNull($row?->revoked_at);
        self::assertNull($row->token_hash);
    }

    public function testNumbersListShowsTheRouteAndMovesANumber(): void
    {
        $admin = $this->owner();
        $clientId = (int) DB::table('clients')->insertGetId(['user_id' => $admin->id, 'name' => 'Cliente', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('whatsapp_accounts')->insert([
            ['client_id' => $clientId, 'connection_id' => self::ALPHA, 'display_name' => 'Atendimento', 'phone_number' => '5511911111111', 'connection_status' => 'connected', 'created_at' => now(), 'updated_at' => now()],
            ['client_id' => $clientId, 'connection_id' => str_repeat('b', 32), 'display_name' => '', 'phone_number' => '5511922222222', 'connection_status' => 'registered', 'created_at' => now(), 'updated_at' => now()],
        ]);
        $this->fakeConnector([
            'workers' => [['id' => 7, 'name' => 'Worker Sete', 'online' => true, 'streams' => 2], ['id' => 8, 'name' => 'Worker Oito', 'online' => false]],
            'assignments' => [self::ALPHA => 7],
        ]);

        $this->actingAs($admin)->get(route('settings.workers'))
            ->assertOk()
            ->assertSee('class="workers-numbers"', false)
            ->assertSee('Atendimento')
            ->assertSee('class="workers-route is-worker"', false)
            ->assertSee(strtr(__('installation.workers_via'), [':name' => 'Worker Sete']) . ' · ' . __('installation.workers_online'))
            ->assertSee(__('installation.workers_whatsapp_direct'))
            ->assertSee('<option value="7" selected>Worker Sete</option>', false)
            ->assertSee('<option value="8">Worker Oito</option>', false);

        $this->actingAs($admin)
            ->post(route('settings.workers.update'), ['action' => 'assign_whatsapp', 'connection_id' => self::ALPHA, 'worker_id' => '8'])
            ->assertSessionHas('settings_success', __('installation.workers_whatsapp_moved'));
        Http::assertSent(static fn (HttpRequest $request): bool => str_ends_with($request->url(), '/worker-tunnels/assignments')
            && $request['connectionId'] === self::ALPHA && $request['workerId'] === 8);
        self::assertTrue(DB::table('security_audit_log')->where('event_name', 'external_worker_whatsapp_assigned')->exists());
    }

    public function testMovingANumberRejectsInvalidInputAndConnectorFailures(): void
    {
        $admin = $this->owner();
        $this->fakeConnector(null);

        foreach ([['connection_id' => '../x', 'worker_id' => '1'], ['connection_id' => self::ALPHA, 'worker_id' => '0'], ['connection_id' => self::ALPHA, 'worker_id' => '1']] as $input) {
            $this->actingAs($admin)
                ->post(route('settings.workers.update'), ['action' => 'assign_whatsapp'] + $input)
                ->assertSessionHas('settings_error', __('settings.common.invalid_request'));
        }
        Http::assertNotSent(static fn (HttpRequest $request): bool => $request['connectionId'] !== self::ALPHA || $request['workerId'] !== 1);
    }

    public function testDirectFallbackSwitch(): void
    {
        $admin = $this->owner();

        $this->actingAs($admin)
            ->post(route('settings.workers.update'), ['action' => 'fallback', 'allow_direct_fallback' => 'true'])
            ->assertSessionHas('settings_success', __('installation.saved'));
        self::assertTrue((bool) DB::table('egress_settings')->where('id', 1)->value('allow_direct_fallback'));

        $this->actingAs($admin)->post(route('settings.workers.update'), ['action' => 'fallback', 'allow_direct_fallback' => 'false']);
        self::assertFalse((bool) DB::table('egress_settings')->where('id', 1)->value('allow_direct_fallback'));
    }

    public function testUnknownActionIsRejected(): void
    {
        $admin = $this->owner();

        $this->actingAs($admin)
            ->post(route('settings.workers.update'), ['action' => 'qualquer'])
            ->assertRedirect(route('settings.workers'))
            ->assertSessionHas('settings_error', __('settings.common.invalid_request'));
    }

    public function testStatusEndpointForAutoRefresh(): void
    {
        $admin = $this->owner();
        DB::table('worker_nodes')->insert(['name' => 'Worker', 'paired_at' => now(), 'last_seen_at' => now()]);
        $this->fakeConnector(['workers' => [], 'assignments' => [self::ALPHA => 1]]);

        $this->actingAs($admin)->getJson(route('settings.workers.status'))
            ->assertOk()
            ->assertHeader('Cache-Control', 'no-store, private')
            ->assertJsonPath('workers.0.name', 'Worker')
            ->assertJsonPath('workers.0.state', 'online')
            ->assertJsonPath('queue', ['queued' => 0, 'claimed' => 0])
            ->assertJsonPath('assignments', [self::ALPHA => 1])
            ->assertJsonPath('connector', true);
    }

    public function testStatusEndpointReportsAnUnavailableConnector(): void
    {
        $admin = $this->owner();
        $this->fakeConnector(null);

        $this->actingAs($admin)->getJson(route('settings.workers.status'))
            ->assertOk()
            ->assertJsonPath('workers', [])
            ->assertJsonPath('assignments', [])
            ->assertJsonPath('connector', false);
    }

    public function testLastSeenIsPublishedWithItsUtcOffset(): void
    {
        $admin = $this->owner();
        $this->fakeConnector(null);
        DB::table('worker_nodes')->insert([
            'name' => 'Worker', 'paired_at' => '2000-01-01 03:00:00', 'last_seen_at' => '2000-01-01 03:04:05',
        ]);

        $this->actingAs($admin)->getJson(route('settings.workers.status'))
            ->assertOk()
            ->assertJsonPath('workers.0.state', 'offline')
            ->assertJsonPath('workers.0.last_seen', '2000-01-01T03:04:05+00:00');
        $this->actingAs($admin)->get(route('settings.workers'))
            ->assertOk()
            ->assertSee('data-seen-at="2000-01-01T03:04:05+00:00"', false);
    }

    public function testPendingWorkerHasHiddenMetersReadyForTheLiveTransition(): void
    {
        $admin = $this->owner();
        $this->fakeConnector(null);
        DB::table('worker_nodes')->insert(['name' => 'Worker pendente']);

        $this->actingAs($admin)->get(route('settings.workers'))
            ->assertOk()
            ->assertSee('class="worker-node is-pending"', false)
            ->assertSee('data-worker-pairing-help', false)
            ->assertSee('data-worker-paired hidden', false)
            ->assertSee('data-meter="cpu"', false);
    }

    private function owner(bool $administrator = true): User
    {
        $owner = User::factory()->create(['email' => ($administrator ? 'admin' : 'dono') . '-workers@example.test']);
        $organizationId = (int) DB::table('organizations')->insertGetId(['owner_user_id' => $owner->id, 'name' => 'Empresa Workers', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('organization_members')->insert([
            'organization_id' => $organizationId, 'user_id' => $owner->id, 'invited_name' => 'Dono', 'email' => $owner->email,
            'role' => 'owner', 'all_clients' => true, 'status' => 'active', 'created_at' => now(), 'updated_at' => now(),
        ]);
        if ($administrator) {
            DB::table('installation_administrators')->insert(['user_id' => $owner->id, 'created_at' => gmdate('Y-m-d H:i:s')]);
        }

        return $owner;
    }

    /**
     * Conector simulado: GET /worker-tunnels responde com $tunnels (null = indisponível); a troca de worker responde ok.
     *
     * @param array<string, mixed>|null $tunnels
     */
    private function fakeConnector(?array $tunnels): void
    {
        config(['grupizo.whatsapp.connector_url' => 'http://conector.test', 'grupizo.whatsapp.api_token' => str_repeat('t', 40)]);
        Http::fake(static function (HttpRequest $request) use ($tunnels) {
            $path = (string) parse_url($request->url(), PHP_URL_PATH);

            return match (true) {
                $path === '/worker-tunnels/assignments' && $tunnels !== null => Http::response(['ok' => true], 200),
                $path === '/worker-tunnels' && $tunnels !== null => Http::response($tunnels, 200),
                default => Http::response(['error' => 'indisponível'], 503),
            };
        });
    }

    private function installCommand(string $html): ?string
    {
        return preg_match('#<code>(curl -fsSL https://[^<]+/worker/install\.sh \| sudo bash -s -- https://\S+ [A-Za-z0-9_-]{20,64})</code>#', $html, $match) === 1
            ? html_entity_decode($match[1])
            : null;
    }
}
