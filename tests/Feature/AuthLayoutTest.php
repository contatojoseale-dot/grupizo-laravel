<?php

declare(strict_types=1);

namespace Tests\Feature;

use Tests\TestCase;

/**
 * Estrutura do login: marca e seletor de idioma no mesmo cabeçalho do grid, texto institucional e painel na linha de
 * conteúdo, rodapé fora do painel e sem rótulo acima do título.
 */
final class AuthLayoutTest extends TestCase
{
    public function testHeaderHoldsBrandAndLanguageInsideTheGrid(): void
    {
        $html = (string) $this->get('/login')->assertOk()->getContent();

        $header = $this->between($html, '<header class="auth-header">', '</header>');
        self::assertStringContainsString('class="brand"', $header);
        self::assertStringContainsString('data-auth-language', $header);
        self::assertStringContainsString('<section class="brand-copy"', $html);
        self::assertStringContainsString('<section class="form-panel">', $html);
        self::assertStringNotContainsString('auth-footer', $this->between($html, '<section class="form-panel">', '</section>'));
    }

    public function testAuthPagesHaveNoKickerAboveTheHeading(): void
    {
        foreach (['/login', '/forgot-password'] as $uri) {
            $this->get($uri)->assertOk()->assertDontSee('mobile-only', false)->assertDontSee('class="eyebrow', false);
        }
    }

    private function between(string $html, string $start, string $end): string
    {
        $from = strpos($html, $start);
        self::assertNotFalse($from, "Trecho não encontrado: {$start}");
        $to = strpos($html, $end, $from);
        self::assertNotFalse($to);

        return substr($html, $from, $to - $from);
    }
}
