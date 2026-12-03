<?php

declare(strict_types=1);

namespace Tests\Unit\Reports;

use App\Domain\Reports\ReportPdfService;
use App\Domain\Reports\ReportRenderer;
use App\Domain\Reports\ReportService;
use App\Domain\Security\AppKeyResolver;
use App\Domain\WhatsApp\WhatsAppAccountRepository;
use Illuminate\Database\DatabaseManager;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\View;
use Tests\TestCase;

final class ReportRendererAndPdfServiceTest extends TestCase
{
    public function testFormattingAndSvgHelpersRenderExpectedMarkupAndEscapeInputs(): void
    {
        self::assertSame('&lt;b&gt;&quot;Oi&quot;&lt;/b&gt;', ReportRenderer::escape('<b>"Oi"</b>'));
        self::assertSame('1.234', ReportRenderer::number(1234));
        self::assertSame('12,5', ReportRenderer::number(12.5, 1));
        self::assertSame('0', ReportRenderer::number(null));
        self::assertSame('-', ReportRenderer::percent(null));
        self::assertSame('82,5%', ReportRenderer::percent(82.5));

        self::assertSame('', ReportRenderer::date('   '));
        self::assertSame('15/08/2026', ReportRenderer::date('2026-08-15'));
        self::assertSame('15/08/2026 · 14:30', ReportRenderer::date('2026-08-15 14:30:00', true));
        self::assertSame('not-a-date', ReportRenderer::date('not-a-date'));

        self::assertSame('Ativo', ReportRenderer::status('active'));
        self::assertSame('Lotado', ReportRenderer::status('full'));
        self::assertSame('Indisponível', ReportRenderer::status('failed'));
        self::assertSame('Custom state', ReportRenderer::status('custom_state'));

        self::assertStringContainsString('is-new', ReportRenderer::change(null));
        self::assertStringContainsString('Novo no período', ReportRenderer::change(null));
        self::assertStringContainsString('is-positive', ReportRenderer::change(15.2));
        self::assertStringContainsString('+15,2%', ReportRenderer::change(15.2));
        self::assertStringContainsString('is-negative', ReportRenderer::change(-8.4));
        self::assertStringContainsString('-8,4%', ReportRenderer::change(-8.4));
        self::assertStringContainsString('is-neutral', ReportRenderer::change(0.0));

        $smallChart = ReportRenderer::lineChart(
            ['01/08'],
            [['label' => '<Entradas>', 'values' => [2], 'color' => '#2563eb']],
        );
        self::assertStringContainsString('report-line-chart', $smallChart);
        self::assertStringContainsString('2,0', $smallChart);
        self::assertStringContainsString('&lt;Entradas&gt;', $smallChart);

        $multiChart = ReportRenderer::lineChart(
            ['01/08', '02/08', '03/08', '04/08', '05/08', '06/08', '07/08', '08/08'],
            [
                ['label' => 'Entradas', 'values' => [0, 5, 10, 4, 8, 12, 3, 6], 'color' => '#2563eb'],
                ['label' => 'Saídas', 'values' => [0, 1, 2, 0, 1, 0, 1, 2], 'color' => '#ef476f'],
            ],
        );
        self::assertStringContainsString('<polyline points=', $multiChart);
        self::assertStringContainsString('12', $multiChart);

        $nullDonut = ReportRenderer::donut(null, '#2563eb', 'Retenção');
        self::assertStringNotContainsString('report-donut-value', $nullDonut);
        self::assertStringContainsString('RETENÇÃO', $nullDonut);

        $clampedDonut = ReportRenderer::donut(135, '#14b8a6', '<Captação>');
        self::assertStringContainsString('report-donut-value', $clampedDonut);
        self::assertStringContainsString('100,0%', $clampedDonut);
        self::assertStringContainsString('&lt;CAPTAÇÃO&gt;', $clampedDonut);

        $zeroMeter = ReportRenderer::meter(0, 0, '#e3e9f0', '#2d70e7', 'Zero');
        self::assertSame(1, substr_count($zeroMeter, '<rect '));

        $positiveMeter = ReportRenderer::meter(1, 100, '#e3e9f0', '#2d70e7', ' Baixo ');
        self::assertSame(2, substr_count($positiveMeter, '<rect '));
        self::assertStringContainsString('width="3.5"', $positiveMeter);

        $bars = ReportRenderer::bars([
            ['name' => 'Campanha <A>', 'total' => 15],
            ['label' => '02/08', 'value' => 5],
            ['value' => 0],
        ]);
        self::assertStringContainsString('Campanha &lt;A&gt;', $bars);
        self::assertStringContainsString('02/08', $bars);
        self::assertStringContainsString('Item', $bars);
    }

    public function testRenderStandaloneEscapesDynamicFieldsResolvesLocalesAndPropagatesCspNonce(): void
    {
        $renderer = $this->app->make(ReportRenderer::class);
        View::share('cspNonce', 'shared-nonce-123');

        foreach (['pt_BR', 'en_US', 'es_ES'] as $appLocale) {
            $this->app->setLocale($appLocale);
            $html = $renderer->renderStandalone([
                'meta' => [
                    'title' => 'Relatório <Agosto>',
                    'client_name' => '<Cliente>',
                    'campaign_name' => 'Campanha "Teste"',
                    'period_start' => '2026-08-01',
                    'period_end' => '2026-08-31',
                    'created_at' => '2026-09-01 10:00:00',
                ],
                'summary' => [],
                'selected_sections' => [],
                'availability' => [],
            ]);

            self::assertStringContainsString('&lt;Cliente&gt;', $html);
            self::assertStringNotContainsString('<Cliente>', $html);
            self::assertStringContainsString('Relatório &lt;Agosto&gt;', $html);
            self::assertStringContainsString('nonce="shared-nonce-123"', $html);
            self::assertStringContainsString('window.__GRUPIZO_REPORT_READY__=true;', $html);
            self::assertDoesNotMatchRegularExpression(
                '/reports\.(?:document|service|renderer|view|status|library)\.[a-z][a-z0-9_.]+/',
                $html,
            );
        }

        $this->app->setLocale('pt_BR');
        View::share('cspNonce', null);
        request()->attributes->set('csp_nonce', 'request-attr-nonce');
        $fromRequest = $renderer->renderStandalone([
            'meta' => ['title' => 'T', 'client_name' => 'C', 'campaign_name' => 'K', 'period_start' => '2026-08-01', 'period_end' => '2026-08-01', 'created_at' => '2026-08-01 10:00:00'],
            'summary' => [],
            'selected_sections' => [],
            'availability' => [],
        ]);
        self::assertStringContainsString('nonce="request-attr-nonce"', $fromRequest);
    }

    public function testReportDocumentAndDomainClassesUseValidTranslationKeysAndAvoidHardcodedText(): void
    {
        $paths = [
            base_path('resources/views/reports/partials/report-document.blade.php'),
            base_path('app/Domain/Reports/ReportRenderer.php'),
            base_path('app/Domain/Reports/ReportService.php'),
        ];

        foreach (['pt_BR', 'en_US', 'es_ES'] as $locale) {
            $this->app->setLocale($locale);
            foreach ($paths as $path) {
                $content = (string) file_get_contents($path);
                preg_match_all("/\b(?:__|trans_choice)\('([^']+)'/", $content, $matches);
                foreach (array_unique($matches[1]) as $key) {
                    $isPlural = str_contains($content, "trans_choice('" . $key . "'");
                    if ($isPlural) {
                        self::assertNotSame($key, trans_choice($key, 1), "Missing singular key {$key} in {$locale}");
                        self::assertNotSame($key, trans_choice($key, 2), "Missing plural key {$key} in {$locale}");
                    } else {
                        self::assertNotSame($key, __($key), "Missing translation key {$key} in {$locale}");
                    }
                }
            }
        }

        $this->app->setLocale('pt_BR');

        $bladeSource = (string) file_get_contents(base_path('resources/views/reports/partials/report-document.blade.php'));
        $strippedMarkup = (string) preg_replace(
            '/@php\b.*?@endphp|\{\{.*?\}\}|\{!!.*?!!\}|@(?:if|elseif|foreach)\s*\((?:[^()]+|\((?:[^()]+|\([^()]*\))*\))*\)|@(?:else|endif|endforeach)\b/s',
            '',
            $bladeSource,
        );
        preg_match_all('/>([^<]*\p{L}[^<]*)</u', $strippedMarkup, $textMatches);
        foreach ($textMatches[1] as $visibleText) {
            self::assertContains(
                trim($visibleText),
                ['', 'Grupizo'],
                'Unexpected hardcoded visible text in report-document.blade.php: ' . trim($visibleText),
            );
        }
    }

    public function testSignedRenderTokensAndDownloadFilenamesEnforceSecurityAndFormattingRules(): void
    {
        $db = $this->app->make(DatabaseManager::class);
        $pdfService = new ReportPdfService(
            keys: $this->app->make(AppKeyResolver::class),
            service: new ReportService($db, new WhatsAppAccountRepository($db)),
            renderer: $this->app->make(ReportRenderer::class),
        );

        $this->app->setLocale('es_ES');
        $url = $pdfService->signedRenderUrl(42, 5);
        $parts = parse_url($url);
        self::assertIsArray($parts);
        self::assertSame('/reports/print', $parts['path'] ?? null);

        parse_str($parts['query'] ?? '', $query);
        $reportId = (int) ($query['report'] ?? 0);
        $expires = (int) ($query['expires'] ?? 0);
        $signature = (string) ($query['signature'] ?? '');
        $locale = (string) ($query['locale'] ?? '');

        self::assertSame(42, $reportId);
        self::assertSame('es-ES', $locale);
        self::assertGreaterThanOrEqual(time() + 28, $expires);
        self::assertLessThanOrEqual(time() + 35, $expires);
        self::assertTrue($pdfService->verifyRenderToken($reportId, $expires, $signature, $locale));

        // Tampering or boundary violations must fail closed.
        self::assertFalse($pdfService->verifyRenderToken(43, $expires, $signature, $locale));
        self::assertFalse($pdfService->verifyRenderToken($reportId, $expires, $signature, 'pt-BR'));
        self::assertFalse($pdfService->verifyRenderToken($reportId, $expires, $signature, 'fr-FR'));
        self::assertFalse($pdfService->verifyRenderToken(0, $expires, $signature, $locale));
        self::assertFalse($pdfService->verifyRenderToken($reportId, time() - 1, $signature, $locale));
        self::assertFalse($pdfService->verifyRenderToken($reportId, time() + 601, $signature, $locale));
        self::assertFalse($pdfService->verifyRenderToken($reportId, $expires, 'not-hex', $locale));

        // A rota nomeada reports.print (tela de Relatórios) é a que gera o endereço assinado.
        self::assertTrue(Route::has('reports.print'));
        $namedUrl = $pdfService->signedRenderUrl(77, 999);
        self::assertStringStartsWith(route('reports.print') . '?', $namedUrl);

        self::assertSame(
            'relatorio-jose-acao-lancamento-vip-2026-08-01-2026-08-31.pdf',
            ReportPdfService::downloadFilename([
                'client_name' => 'José & Ação',
                'campaign_name' => 'Lançamento VIP!',
                'period_start' => '2026-08-01',
                'period_end' => '2026-08-31',
            ]),
        );
        self::assertSame(
            'relatorio-cliente-a-todas-as-campanhas-2026-08-01-2026-08-31.pdf',
            ReportPdfService::downloadFilename([
                'client_name' => 'Cliente A',
                'campaign_name' => null,
                'period_start' => '2026-08-01',
                'period_end' => '2026-08-31',
            ]),
        );
        $longFilename = ReportPdfService::downloadFilename([
            'client_name' => str_repeat('a', 200),
            'campaign_name' => str_repeat('b', 200),
            'period_start' => '2026-08-01',
            'period_end' => '2026-08-31',
        ]);
        self::assertLessThanOrEqual(154, strlen($longFilename));
        self::assertStringEndsWith('.pdf', $longFilename);

        $this->app->setLocale('pt_BR');
    }

    public function testWeasyPrintPythonScriptCompilesAndRestrictsExternalUrls(): void
    {
        $scriptPath = base_path('bin/render-report-pdf.py');
        self::assertFileExists($scriptPath);

        $source = (string) file_get_contents($scriptPath);
        self::assertStringContainsString("allowed_protocols={'data', 'https'}", $source);
        self::assertStringContainsString("allow_redirects=False", $source);
        self::assertStringContainsString("parts.netloc != 'grupizo.invalid'", $source);
        self::assertStringContainsString('ASSETS not in path.parents', $source);

        $pipes = [];
        $process = proc_open(
            [(PHP_OS_FAMILY === 'Windows' ? 'python' : 'python3'), '-m', 'py_compile', $scriptPath],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            base_path(),
            null,
            ['bypass_shell' => true],
        );
        self::assertIsResource($process);
        $stderr = stream_get_contents($pipes[2]) ?: '';
        fclose($pipes[1]);
        fclose($pipes[2]);
        $exitCode = proc_close($process);

        self::assertSame(0, $exitCode, 'Python syntax check failed: ' . $stderr);
    }
}
