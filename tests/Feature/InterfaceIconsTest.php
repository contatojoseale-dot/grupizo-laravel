<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Ícones da interface vêm do blade-lucide-icons. O olho da senha usa dois ícones (eye e eye-closed) que o CSS alterna
 * conforme a senha está visível; a engrenagem do menu continua com a classe que a animação de hover usa.
 */
final class InterfaceIconsTest extends TestCase
{
    use RefreshDatabase;

    public function testPasswordToggleRendersBothEyeIcons(): void
    {
        $user = User::factory()->create(['locale' => 'pt-BR']);

        $this->actingAs($user)->get('/settings/security')
            ->assertOk()
            ->assertSee('class="settings-eye-open"', false)
            ->assertSee('class="settings-eye-closed"', false);
    }

    public function testLoginPasswordToggleRendersOpenAndClosedEyes(): void
    {
        $this->get('/login')
            ->assertOk()
            ->assertSee('class="password-toggle-show"', false)
            ->assertSee('class="password-toggle-hide"', false)
            ->assertDontSee('◉');
    }

    public function testSidebarSettingsGearKeepsItsAnimationClass(): void
    {
        $user = User::factory()->create(['locale' => 'pt-BR']);

        $this->actingAs($user)->get('/dashboard')
            ->assertOk()
            ->assertSee('class="sidebar-settings-icon"', false);
    }
}
