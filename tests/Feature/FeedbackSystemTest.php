<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Blade;
use Tests\TestCase;

/**
 * Feedback visual global (docs/feedback-visual.md): os dois layouts carregam o módulo e os tokens, os textos de erro
 * chegam ao JavaScript e os componentes Blade expõem o estado certo para leitores de tela.
 */
final class FeedbackSystemTest extends TestCase
{
    use RefreshDatabase;

    public function testAuthLayoutLoadsFeedbackAssetsAndMessages(): void
    {
        $this->get('/login')
            ->assertOk()
            ->assertSee('/assets/js/feedback.js', false)
            ->assertSee('/assets/css/components/feedback.css', false)
            ->assertSee('"common.feedback.timeout"', false)
            ->assertDontSee('form-submit-feedback.js', false);
    }

    public function testDashboardLayoutLoadsFeedbackAssetsAndCsrfMeta(): void
    {
        $user = User::factory()->create(['locale' => 'pt-BR']);

        $this->actingAs($user)->get('/settings/account')
            ->assertOk()
            ->assertSee('/assets/js/feedback.js', false)
            ->assertSee('/assets/css/components/feedback.css', false)
            ->assertSee('<meta name="csrf-token"', false)
            ->assertSee('"common.feedback.network"', false);
    }

    public function testProgressWithoutRealValueIsIndeterminate(): void
    {
        $html = Blade::render('<x-feedback.progress label="Enviando" />');

        self::assertStringContainsString('gz-progress is-indeterminate', $html);
        self::assertStringContainsString('role="progressbar"', $html);
        self::assertStringNotContainsString('aria-valuenow', $html);
    }

    public function testProgressWithRealValueExposesThePercentage(): void
    {
        $html = Blade::render('<x-feedback.progress :value="0.426" label="Enviando" />');

        self::assertStringNotContainsString('is-indeterminate', $html);
        self::assertStringContainsString('aria-valuenow="43"', $html);
        self::assertStringContainsString('data-progress="0.426"', $html);
        self::assertStringNotContainsString('style=', $html);
    }

    public function testSpinnerIsDecorativeUnlessItHasALabel(): void
    {
        self::assertStringContainsString('aria-hidden="true"', Blade::render('<x-feedback.spinner />'));

        $labelled = Blade::render('<x-feedback.spinner size="sm" label="Sincronizando" />');
        self::assertStringContainsString('role="status"', $labelled);
        self::assertStringContainsString('aria-label="Sincronizando"', $labelled);
        self::assertStringContainsString('gz-spinner--sm', $labelled);
    }

    public function testSkeletonRendersRequestedRowsAndAScreenReaderLabel(): void
    {
        $html = Blade::render('<x-feedback.skeleton :rows="4" label="Carregando disparos" />');

        self::assertSame(4, substr_count($html, 'gz-skeleton-row'));
        self::assertStringContainsString('aria-busy="true"', $html);
        self::assertStringContainsString('Carregando disparos', $html);
    }

    public function testEveryLoadingAnimationHasAReducedMotionAlternative(): void
    {
        $css = (string) file_get_contents(public_path('assets/css/components/feedback.css'));
        $reduced = substr($css, (int) strpos($css, '@media (prefers-reduced-motion: reduce)'));

        foreach (['.gz-spinner', '.gz-busy-indicator', '.gz-skeleton', '.gz-progress.is-indeterminate', '.gz-nav-progress'] as $selector) {
            self::assertStringContainsString($selector, $reduced, $selector);
        }
    }
}
