<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Domain\Clients\ClientOnboarding;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

final class HomeAndPreferencesTest extends TestCase
{
    use RefreshDatabase;

    public function testHomeRedirectsGuestsToLoginAndAuthenticatedUsersToDashboard(): void
    {
        $guestResponse = $this->get('/');
        $guestResponse->assertStatus(303)->assertRedirect(route('login'));

        $user = User::factory()->create();
        $authResponse = $this->actingAs($user)->get('/');
        $authResponse->assertStatus(303)->assertRedirect(route('dashboard'));
    }

    public function testDashboardShellRendersWithSecurityHeadersForAuthenticatedUser(): void
    {
        $user = User::factory()->create(['locale' => 'pt-BR']);
        $response = $this->actingAs($user)->get('/dashboard');

        $response->assertOk();
        $response->assertHeader('X-Content-Type-Options', 'nosniff');
        $response->assertHeader('X-Frame-Options', 'DENY');
        $response->assertHeader('Referrer-Policy', 'strict-origin-when-cross-origin');

        $csp = (string) $response->headers->get('Content-Security-Policy');
        self::assertStringContainsString("default-src 'self'", $csp);
        self::assertStringContainsString("'nonce-", $csp);

        $response->assertSee('lang="pt-BR"', false);
        $response->assertSee('data-theme="dark"', false);
        $response->assertSee('Dashboard · Grupizo');
        $response->assertSee('Tudo pronto para organizar suas conexões.');
        $response->assertSee('data-sidebar', false);
        $response->assertSee('id="grupizo-translations"', false);
        $response->assertSee('/assets/css/components/dashboard-shell.css?v=', false);
    }

    public function testDashboardCardsLinkToTheirPages(): void
    {
        // Os cartões apontavam para "#"; no sistema atual levam a Números, Campanhas e Automações.
        $user = User::factory()->create(['locale' => 'pt-BR']);

        $this->actingAs($user)->get('/dashboard')
            ->assertOk()
            ->assertSee('class="roadmap-card" href="' . route('numbers.index') . '"', false)
            ->assertSee('class="roadmap-card" href="' . route('campaigns.index') . '"', false)
            ->assertSee('class="roadmap-card" href="' . route('automations.index') . '"', false)
            ->assertDontSee('class="roadmap-card" href="#"', false);
    }

    public function testLoginPageHonoursBrowserAcceptLanguageForGuests(): void
    {
        $defaultPt = $this->withHeaders(['Accept-Language' => ''])->get('/login');
        $defaultPt->assertOk()->assertSee('lang="pt-BR"', false);

        $english = $this->withHeaders(['Accept-Language' => 'en-US,en;q=0.9'])->get('/login');
        $english->assertOk()->assertSee('lang="en-US"', false);
    }

    public function testLocaleEndpointPersistsPreferenceForGuestsAndAuthenticatedUsers(): void
    {
        $guestResponse = $this->postJson('/locale', ['locale' => 'es-ES']);
        $guestResponse->assertOk()->assertExactJson(['ok' => true, 'locale' => 'es-ES']);
        $guestResponse->assertCookie('grupizo_locale', 'es-ES');

        $invalidResponse = $this->postJson('/locale', ['locale' => 'de-DE']);
        $invalidResponse->assertStatus(422)->assertJsonStructure(['error']);

        $user = User::factory()->create(['locale' => 'pt-BR']);
        $authResponse = $this->actingAs($user)->postJson('/locale', ['locale' => 'en-US']);
        $authResponse->assertOk()->assertExactJson(['ok' => true, 'locale' => 'en-US']);

        self::assertSame('en-US', $user->fresh()?->locale);
    }

    public function testThemeEndpointDeniesGuestsAndPersistsThemeForAuthenticatedUsers(): void
    {
        $guestResponse = $this->postJson('/theme', ['theme' => 'sky']);
        $guestResponse->assertUnauthorized();

        $user = User::factory()->create(['first_name' => 'Maria', 'profile_type' => 'pf']);

        $invalidResponse = $this->actingAs($user)->postJson('/theme', ['theme' => 'neon']);
        $invalidResponse->assertStatus(422)->assertJsonStructure(['error']);

        $validResponse = $this->actingAs($user)->postJson('/theme', ['theme' => 'sky']);
        $validResponse->assertOk()->assertExactJson(['ok' => true, 'theme' => 'sky']);
        $validResponse->assertCookie('grupizo_theme', 'sky');

        self::assertSame(
            'sky',
            DB::table('user_settings')->where('user_id', $user->id)->value('appearance_theme')
        );

        $dashboardResponse = $this->actingAs($user)->get('/dashboard');
        $dashboardResponse->assertOk();
        $dashboardResponse->assertSee('data-theme="sky"', false);
        $dashboardResponse->assertSee('<meta name="color-scheme" content="light">', false);
        $dashboardResponse->assertSee('Maria');
    }

    #[TestWith(['pt-BR', 'Sua conexão está desconectada.', 'Sua conexão já está pronta.'])]
    #[TestWith(['en-US', 'Your connection is disconnected.', 'Your connection is ready.'])]
    #[TestWith(['es-ES', 'Tu conexión está desconectada.', 'Tu conexión ya está lista.'])]
    public function testDashboardOnboardingReflectsDisconnectedWhatsappAccount(
        string $locale,
        string $expectedTitle,
        string $unexpectedReadyTitle,
    ): void {
        $user = User::factory()->create(['locale' => $locale]);
        $organizationId = (int) DB::table('organizations')->insertGetId([
            'owner_user_id' => $user->id,
            'name' => 'Empresa Onboarding',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('organization_members')->insert([
            'organization_id' => $organizationId,
            'user_id' => $user->id,
            'invited_name' => 'Dono',
            'email' => $user->email,
            'role' => 'owner',
            'all_clients' => true,
            'status' => 'active',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $clientId = (int) DB::table('clients')->insertGetId([
            'user_id' => $user->id,
            'name' => 'Cliente Desconectado',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('whatsapp_accounts')->insert([
            'client_id' => $clientId,
            'connection_id' => str_repeat('a', 32),
            'display_name' => 'Principal',
            'phone_number' => '5511911110001',
            'connection_status' => 'disconnected',
            'connected_at' => now()->subHour(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $onboarding = ClientOnboarding::forClient($clientId);
        self::assertSame('disconnected', $onboarding['hero']);
        self::assertSame(2, $onboarding['currentStep']);
        self::assertSame('complete', $onboarding['steps'][1]);
        self::assertSame('current', $onboarding['steps'][2]);
        self::assertSame('pending', $onboarding['steps'][3]);

        $this->actingAs($user)
            ->withSession(['active_client_id' => $clientId])
            ->get('/dashboard')
            ->assertOk()
            ->assertSee($expectedTitle)
            ->assertDontSee($unexpectedReadyTitle)
            ->assertSee('<li class="is-current"><span>02</span>', false);

        DB::table('whatsapp_accounts')
            ->where('client_id', $clientId)
            ->update(['connection_status' => 'connected']);

        $connectedOnboarding = ClientOnboarding::forClient($clientId);
        self::assertSame('step3', $connectedOnboarding['hero']);
        self::assertSame('complete', $connectedOnboarding['steps'][2]);

        $this->actingAs($user)
            ->withSession(['active_client_id' => $clientId])
            ->get('/dashboard')
            ->assertOk()
            ->assertSee($unexpectedReadyTitle)
            ->assertDontSee($expectedTitle);
    }

    public function testFocusVisibleStylesCoverControlsAndScrollableRegionsWithoutGlobalSuppression(): void
    {
        $baseCss = (string) file_get_contents(public_path('assets/css/base.css'));
        $themesCss = (string) file_get_contents(public_path('assets/css/components/themes.css'));
        $dashboardJs = (string) file_get_contents(public_path('assets/js/dashboard.js'));

        self::assertStringContainsString('button:focus-visible', $baseCss);
        self::assertStringContainsString('select:focus-visible', $baseCss);
        self::assertStringContainsString('textarea:focus-visible', $baseCss);
        self::assertStringNotContainsString('outline: none', $baseCss);
        self::assertStringNotContainsString('outline: 0', $baseCss);

        self::assertStringContainsString('.client-context-list', $themesCss);
        self::assertStringContainsString('.report-dialog-body', $themesCss);
        self::assertStringContainsString('.sidebar-navigation-scroll', $themesCss);
        self::assertStringContainsString('.dashboard-body .sidebar :is(a, button):focus-visible', $themesCss);

        self::assertStringContainsString("active?.classList.contains('client-context-list')", $dashboardJs);
    }
}
