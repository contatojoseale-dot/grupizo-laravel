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

    public function testCircularProgressShowsRealValueOrSpinsWithoutOne(): void
    {
        $determinate = Blade::render('<x-feedback.circular :value="0.68" :show-value="true" label="Enviando" />');
        self::assertStringContainsString('aria-valuenow="68"', $determinate);
        self::assertStringContainsString('stroke-dashoffset="32"', $determinate);
        self::assertStringContainsString('68%', $determinate);

        $indeterminate = Blade::render('<x-feedback.circular size="sm" />');
        self::assertStringContainsString('is-indeterminate', $indeterminate);
        self::assertStringNotContainsString('aria-valuenow', $indeterminate);
    }

    public function testStateComponentAnnouncesErrorsButNotEmptyLists(): void
    {
        $error = Blade::render('<x-feedback.state type="error" title="Falhou" message="Tente de novo">acao</x-feedback.state>');
        self::assertStringContainsString('data-state="error"', $error);
        self::assertStringContainsString('role="alert"', $error);
        self::assertStringContainsString('acao', $error);

        self::assertStringNotContainsString('role="alert"', Blade::render('<x-feedback.state title="Nada aqui" />'));
    }

    public function testStatusIndicatorCarriesStateAndLabel(): void
    {
        $html = Blade::render('<x-feedback.status state="processing" label="Sincronizando" />');

        self::assertStringContainsString('data-state="processing"', $html);
        self::assertStringContainsString('Sincronizando', $html);
    }

    public function testAlertComponentPairsEachTypeWithAnIconAndRole(): void
    {
        $error = Blade::render('<x-alert>Muitas tentativas.</x-alert>');
        self::assertStringContainsString('class="alert alert-error" role="alert"', $error);
        self::assertStringContainsString('data-notification', $error);
        self::assertStringContainsString('<div class="alert-message">Muitas tentativas.</div>', $error);
        self::assertMatchesRegularExpression('/<svg[^>]*class="alert-icon"/', $error);

        $pending = Blade::render('<x-alert type="pending">Sincronizando</x-alert>');
        self::assertStringContainsString('class="alert alert-pending" role="status"', $pending);
        self::assertStringNotContainsString('data-notification', $pending);
        self::assertStringNotContainsString('data-notification', Blade::render('<x-alert type="info" :persistent="true">Leia o QR code</x-alert>'));
    }

    public function testViewsUseIconsInsteadOfTextGlyphsInNotices(): void
    {
        $views = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(resource_path('views')));
        foreach ($views as $file) {
            if (! str_ends_with($file->getFilename(), '.blade.php')) {
                continue;
            }
            $source = (string) file_get_contents($file->getPathname());
            self::assertDoesNotMatchRegularExpression('/<span aria-hidden="true">(!|✓|i)<\/span>/u', $source, $file->getPathname());
            self::assertStringNotContainsString('class="alert alert-', $source, $file->getPathname());
        }
    }

    public function testFormBlockedByTheContentSecurityPolicyReleasesTheButton(): void
    {
        $script = (string) file_get_contents(public_path('assets/js/feedback.js'));

        self::assertStringContainsString("addEventListener('securitypolicyviolation'", $script);
        self::assertStringContainsString("effectiveDirective !== 'form-action'", $script);
        $this->get('/login')->assertOk()->assertSee('"common.feedback.blocked"', false);
    }

    public function testLayoutsShipTheToastIcons(): void
    {
        $this->get('/login')->assertOk()->assertSee('id="grupizo-toast-icons"', false)->assertSee('data-toast-icon="processing"', false);
    }

    public function testEveryLoadingAnimationHasAReducedMotionAlternative(): void
    {
        $css = (string) file_get_contents(public_path('assets/css/components/feedback.css'));
        $reduced = substr($css, (int) strpos($css, '@media (prefers-reduced-motion: reduce)'));

        foreach (['.gz-spinner', '.gz-busy-indicator', '.gz-skeleton', '.gz-progress.is-indeterminate', '.gz-nav-progress', '.gz-circular', '.gz-overlay', '.gz-status'] as $selector) {
            self::assertStringContainsString($selector, $reduced, $selector);
        }
        // Spinner e anel do botão não param: girar devagar é o que mostra que a tela não travou.
        self::assertMatchesRegularExpression('/\\.gz-busy-indicator::before[^{]*\\{\\s*animation-duration: var\\(--motion-spin-reduced\\)/', $reduced);
    }
}
