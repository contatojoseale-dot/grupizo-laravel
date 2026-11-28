<?php

declare(strict_types=1);

namespace Tests\Feature;

use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Campo de código da verificação em duas etapas: um único campo real, com seis células visuais
 * e alternância para o código de recuperação. Sem JavaScript, o campo de texto original permanece.
 */
final class TwoFactorCodeFieldTest extends TestCase
{
    public function testTheCodeIsASingleRealFieldWithSixVisualCellsAndAnOneTimeCodeHint(): void
    {
        $html = view('auth.login-two-factor', ['email' => 'pessoa.exemplo@example.test', 'errorsList' => []])->render();

        self::assertSame(1, substr_count($html, 'name="code"'));
        self::assertSame(6, substr_count($html, 'data-otp-cell>'));
        self::assertStringContainsString('id="two-factor-code"', $html);
        self::assertStringContainsString('for="two-factor-code"', $html);
        self::assertStringContainsString('autocomplete="one-time-code"', $html);
        self::assertStringContainsString('inputmode="numeric"', $html);
        self::assertStringContainsString('aria-hidden="true"', $html);
        self::assertStringContainsString('two-factor-code.js', $html);
    }

    public function testWithoutJavascriptTheFieldKeepsTheOriginalLimitAndNoHiddenToggle(): void
    {
        $html = view('auth.login-two-factor', ['email' => 'pessoa.exemplo@example.test', 'errorsList' => []])->render();

        self::assertStringContainsString('maxlength="20"', $html);
        self::assertMatchesRegularExpression('/<button type="button" class="otp-mode-toggle" hidden\b/', $html);
        self::assertStringContainsString(__('auth.two_factor.recovery_hint'), $html);
        self::assertStringContainsString('data-hint-recovery="' . __('auth.two_factor.recovery_mode_hint') . '"', $html);
    }

    public function testErrorStateMarksTheCodeFieldInvalidAndKeepsAccessibleDescription(): void
    {
        $html = view('auth.login-two-factor', [
            'email' => 'pessoa.exemplo@example.test',
            'errorsList' => [__('auth.two_factor.invalid')],
        ])->render();

        self::assertStringContainsString('aria-invalid="true"', $html);
        self::assertStringContainsString('aria-describedby="two-factor-code-hint"', $html);
        self::assertStringContainsString('class="otp-field is-error"', $html);
        self::assertStringContainsString(__('auth.two_factor.invalid'), $html);
    }

    public function testOtpScriptTracksCaretSelectionForVisualHighlight(): void
    {
        $script = (string) file_get_contents(public_path('assets/js/two-factor-code.js'));

        self::assertStringContainsString('selectionStart', $script);
        self::assertStringContainsString('selectionchange', $script);
        self::assertStringContainsString('is-selected', $script);
    }

    #[DataProvider('toggleLabelByLocale')]
    public function testTheRecoveryToggleIsTranslatedInEachLocale(string $locale, string $recoveryLabel, string $authenticatorLabel, string $recoveryFieldLabel): void
    {
        app()->setLocale($locale);

        $html = view('auth.login-two-factor', ['email' => 'pessoa.exemplo@example.test', 'errorsList' => []])->render();

        self::assertStringContainsString('data-label-recovery="' . $recoveryLabel . '"', $html);
        self::assertStringContainsString('data-label-authenticator="' . $authenticatorLabel . '"', $html);
        self::assertStringContainsString('data-label-recovery="' . $recoveryFieldLabel . '"', $html);
    }

    /** @return array<string, array{0: string, 1: string, 2: string, 3: string}> */
    public static function toggleLabelByLocale(): array
    {
        return [
            'pt-BR' => ['pt_BR', 'Usar código de recuperação', 'Usar código do aplicativo', 'Código de recuperação'],
            'en-US' => ['en_US', 'Use a recovery code', 'Use an app code', 'Recovery code'],
            'es-ES' => ['es_ES', 'Usar código de recuperación', 'Usar código de la aplicación', 'Código de recuperación'],
        ];
    }
}
