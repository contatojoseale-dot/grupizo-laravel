<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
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
}
