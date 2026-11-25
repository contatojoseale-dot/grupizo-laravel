<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Página de demonstração dos componentes de feedback: existe só em ambiente local e mostra todos os estados.
 */
final class DevFeedbackPageTest extends TestCase
{
    use RefreshDatabase;

    public function testPageDoesNotExistOutsideTheLocalEnvironment(): void
    {
        $user = User::factory()->create(['locale' => 'pt-BR']);

        self::assertFalse($this->app->isLocal());
        $this->actingAs($user)->get('/dev/feedback')->assertNotFound();
    }

    public function testViewRendersEveryComponentState(): void
    {
        $user = User::factory()->create(['locale' => 'pt-BR']);
        $this->actingAs($user);
        $this->get('/dashboard')->assertOk();

        $html = view('dev.feedback')->render();

        foreach (['gz-spinner', 'gz-circular', 'is-indeterminate', 'gz-progress', 'data-demo-list', 'data-demo-table', 'data-demo-overlay', 'data-state="offline"', 'data-state="processing"', 'data-demo-toast="processing"', 'data-busy-label', 'dev-feedback.js'] as $needle) {
            self::assertStringContainsString($needle, $html, $needle);
        }
    }
}
