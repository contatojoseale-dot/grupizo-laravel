<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Symfony\Component\Finder\Finder;
use Tests\TestCase;

/**
 * Botões de envio dizem o que está acontecendo ("Salvando…") pelo atributo data-busy-label, lido por
 * public/assets/js/feedback.js. Ver docs/feedback-visual.md.
 */
final class BusyLabelsTest extends TestCase
{
    use RefreshDatabase;

    /** Botões de envio que só fecham um diálogo ou cancelam e, por isso, não têm estado de espera. */
    private const EXEMPT_TEXT_KEYS = ['common.cancel', 'settings.mcp.cancel', 'common.language.soon'];

    public function testLoginButtonSaysItIsSigningIn(): void
    {
        $response = $this->get('/login')->assertOk();

        $response->assertSee('data-busy-label="' . __('common.feedback.actions.signing_in') . '"', false);
    }

    public function testSettingsSaveButtonSaysItIsSaving(): void
    {
        $user = User::factory()->create(['locale' => 'pt-BR']);

        $response = $this->actingAs($user)->get('/settings/account')->assertOk();

        $response->assertSee('data-busy-label="' . __('common.feedback.actions.saving') . '"', false);
    }

    public function testEveryBusyLabelPointsToAnExistingActionInEveryLocale(): void
    {
        $actions = $this->actionKeys('pt_BR');
        foreach (['en_US', 'es_ES'] as $locale) {
            self::assertSame($actions, $this->actionKeys($locale), $locale);
        }

        foreach ($this->views() as $path => $source) {
            preg_match_all("/data-busy-label=\"\\{\\{ __\\('common\\.feedback\\.actions\\.([a-z_]+)'\\) \\}\\}\"/", $source, $matches);
            foreach ($matches[1] as $action) {
                self::assertContains($action, $actions, "{$path}: ação {$action} não existe em common.feedback.actions");
            }
        }
    }

    public function testEverySubmitButtonWithTextHasABusyLabel(): void
    {
        $missing = [];
        foreach ($this->views() as $path => $source) {
            preg_match_all('/<button\b([^>]*)>(.*?)<\/button>/s', $source, $buttons, PREG_SET_ORDER);
            foreach ($buttons as [, $attributes, $inner]) {
                if (!str_contains($attributes, 'type="submit"') || str_contains($attributes, 'data-busy-label')) {
                    continue;
                }
                if (preg_match("/__\\('([a-zA-Z0-9_.]+)'\\)|\\\$i18n\\('([a-z_]+)'\\)/", $inner, $key) !== 1) {
                    continue;
                }
                if (!in_array($key[1], self::EXEMPT_TEXT_KEYS, true)) {
                    $missing[] = "{$path}: {$key[0]}";
                }
            }
        }

        self::assertSame([], $missing);
    }

    /**
     * @return list<string>
     */
    private function actionKeys(string $locale): array
    {
        /** @var array{feedback: array{actions: array<string, string>}} $catalogue */
        $catalogue = require lang_path("{$locale}/common.php");

        return array_keys($catalogue['feedback']['actions']);
    }

    /**
     * @return array<string, string>
     */
    private function views(): array
    {
        $views = [];
        foreach ((new Finder())->files()->in(resource_path('views'))->name('*.blade.php') as $file) {
            $views[$file->getRelativePathname()] = $file->getContents();
        }

        return $views;
    }
}
