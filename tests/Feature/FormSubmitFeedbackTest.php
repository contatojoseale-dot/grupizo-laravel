<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Resposta ao envio de formulário: o script entra nos dois layouts, respeita envios tratados por outro script e tem
 * um caminho para movimento reduzido. O comportamento no navegador foi validado com Playwright (ver o Diário).
 */
final class FormSubmitFeedbackTest extends TestCase
{
    use RefreshDatabase;

    public function testAuthLayoutLoadsTheSubmitFeedbackScript(): void
    {
        $this->get('/login')->assertOk()->assertSee('/assets/js/form-submit-feedback.js', false);
    }

    public function testDashboardLayoutLoadsTheSubmitFeedbackScript(): void
    {
        $user = User::factory()->create(['locale' => 'pt-BR']);

        $this->actingAs($user)->get('/settings/account')
            ->assertOk()
            ->assertSee('/assets/js/form-submit-feedback.js', false);
    }

    public function testScriptLeavesJavascriptHandledAndDialogFormsAlone(): void
    {
        $script = $this->asset('js/form-submit-feedback.js');

        self::assertStringContainsString('event.defaultPrevented', $script);
        self::assertStringContainsString("form.method === 'dialog'", $script);
        self::assertStringContainsString("'pageshow'", $script);
    }

    public function testSpinnerHasAReducedMotionAlternative(): void
    {
        $css = $this->asset('css/components/forms.css');
        $reduced = substr($css, (int) strpos($css, '@media (prefers-reduced-motion: reduce)'));

        self::assertStringContainsString('.submit-busy-indicator', $reduced);
        self::assertStringContainsString('border-style: dotted', $reduced);
    }

    private function asset(string $relativePath): string
    {
        $contents = file_get_contents(public_path('assets/' . $relativePath));
        self::assertIsString($contents);

        return $contents;
    }
}
