<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Padrões comuns das telas do painel (public/assets/css/components/page-patterns.css): carregados por último no
 * layout, e as telas não voltam a ter rótulo acima do título nem largura própria no conteúdo.
 */
final class PagePatternsTest extends TestCase
{
    use RefreshDatabase;

    public function testDashboardLayoutLoadsPagePatternsAfterPageStyles(): void
    {
        $user = User::factory()->create(['locale' => 'pt-BR']);

        $html = (string) $this->actingAs($user)->get('/blacklist')->assertOk()->getContent();

        $patterns = strpos($html, '/assets/css/components/page-patterns.css');
        $page = strpos($html, '/assets/css/pages/blacklist.css');
        self::assertNotFalse($patterns);
        self::assertNotFalse($page);
        self::assertGreaterThan($page, $patterns);
    }

    public function testAccountsHeaderHasNoKickerAboveTheTitle(): void
    {
        $user = User::factory()->create(['locale' => 'pt-BR']);

        $html = (string) $this->actingAs($user)->get('/accounts')->assertOk()->getContent();
        $start = strpos($html, '<header class="accounts-header">');
        self::assertNotFalse($start);
        $header = substr($html, $start, (int) strpos($html, '</header>', $start) - $start);

        self::assertStringNotContainsString('dashboard-kicker', $header);
    }

    public function testPageContentDoesNotSetItsOwnWidth(): void
    {
        $css = (string) file_get_contents(public_path('assets/css/components/account-management.css'));

        self::assertStringNotContainsString('max-width: 1180px', $css);
    }
}
