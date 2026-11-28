<?php

declare(strict_types=1);

namespace App\Domain\Reports;

use App\Domain\I18n\LocaleResolver;
use App\Domain\Security\AppKeyResolver;
use Illuminate\Support\Facades\Route;
use RuntimeException;

/**
 * Generates temporary PDFs via WeasyPrint without storing binary artifacts in the database,
 * and issues/verifies short-lived HMAC-signed print URLs.
 */
final class ReportPdfService
{
    public function __construct(
        private readonly AppKeyResolver $keys,
        private readonly ReportService $service,
        private readonly ReportRenderer $renderer,
        private readonly ?string $pythonBinary = null,
        private readonly ?string $scriptPath = null,
        private readonly ?string $storageDirectory = null,
        private readonly float $timeoutSeconds = 60.0,
    ) {
    }

    public function signedRenderUrl(int $reportId, int $ttlSeconds = 120): string
    {
        $expires = time() + max(30, min(300, $ttlSeconds));
        $locale = LocaleResolver::toUiLocale(app()->getLocale());
        $signature = $this->signature($reportId, $expires, $locale);
        $query = [
            'report' => $reportId,
            'expires' => $expires,
            'signature' => $signature,
            'locale' => $locale,
        ];

        if (Route::has('reports.print')) {
            return route('reports.print', $query);
        }

        $baseUrl = rtrim((string) config('app.url', 'http://localhost'), '/');

        return $baseUrl . '/reports/print?' . http_build_query($query);
    }

    public function verifyRenderToken(int $reportId, int $expires, string $signature, string $locale = 'pt-BR'): bool
    {
        $now = time();
        if ($reportId < 1 || $expires < $now || $expires > $now + 600 || preg_match('/^[a-f0-9]{64}$/', $signature) !== 1) {
            return false;
        }

        if (!LocaleResolver::enabled($locale)) {
            return false;
        }

        return hash_equals($this->signature($reportId, $expires, $locale), $signature);
    }

    /**
     * Builds the standalone report HTML in-process and converts it with WeasyPrint (bin/render-report-pdf.py).
     *
     * @param array<string, mixed> $report
     */
    public function render(array $report): string
    {
        $directory = $this->storageDirectory ?? storage_path('reports');
        if (!is_dir($directory) && !mkdir($directory, 0700, true) && !is_dir($directory)) {
            throw new RuntimeException((string) __('reports.service.pdf_dir_failed'));
        }

        $temporary = tempnam($directory, 'report-');
        if (!is_string($temporary)) {
            throw new RuntimeException((string) __('reports.service.pdf_reserve_failed'));
        }
        @unlink($temporary);
        $pdfPath = $temporary . '.pdf';

        $html = $this->renderer->renderStandalone($this->service->generate($report));
        $python = $this->resolvePythonBinary();
        $script = $this->scriptPath ?? base_path('bin/render-report-pdf.py');
        $command = [$python, $script, $pdfPath];
        $pipes = [];
        $process = @proc_open(
            $command,
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            base_path(),
            null,
            ['bypass_shell' => true],
        );
        if (!is_resource($process)) {
            throw new RuntimeException((string) __('reports.service.pdf_engine_start_failed'));
        }

        fwrite($pipes[0], $html);
        fclose($pipes[0]);
        stream_set_blocking($pipes[1], false);
        stream_set_blocking($pipes[2], false);

        $stdout = '';
        $stderr = '';
        $deadline = microtime(true) + max(0.05, $this->timeoutSeconds);
        do {
            $stdout .= stream_get_contents($pipes[1]) ?: '';
            $stderr .= stream_get_contents($pipes[2]) ?: '';
            $status = proc_get_status($process);
            if (!$status['running']) {
                break;
            }
            if (microtime(true) >= $deadline) {
                proc_terminate($process);
                fclose($pipes[1]);
                fclose($pipes[2]);
                proc_close($process);
                @unlink($pdfPath);
                throw new RuntimeException((string) __('reports.service.pdf_timeout'));
            }
            usleep(50_000);
        } while (true);

        $stdout .= stream_get_contents($pipes[1]) ?: '';
        $stderr .= stream_get_contents($pipes[2]) ?: '';
        fclose($pipes[1]);
        fclose($pipes[2]);
        proc_close($process);

        clearstatcache(true, $pdfPath);
        if (!is_file($pdfPath) || (int) filesize($pdfPath) < 1_000) {
            @unlink($pdfPath);
            throw new RuntimeException(
                (string) __('reports.service.pdf_engine_failed') . ' ' . mb_substr(trim($stderr ?: $stdout), -500)
            );
        }

        return $pdfPath;
    }

    /**
     * @param array<string, mixed> $report
     */
    public static function downloadFilename(array $report): string
    {
        $parts = [
            'relatorio',
            (string) ($report['client_name'] ?? ''),
            (string) (($report['campaign_name'] ?? null) ?: 'todas-as-campanhas'),
            (string) ($report['period_start'] ?? ''),
            (string) ($report['period_end'] ?? ''),
        ];
        $value = implode('-', $parts);
        $ascii = iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $value);
        $slug = strtolower(is_string($ascii) ? $ascii : $value);
        $slug = trim((string) preg_replace('/[^a-z0-9]+/', '-', $slug), '-');

        return mb_substr($slug !== '' ? $slug : 'relatorio-grupizo', 0, 150) . '.pdf';
    }

    private function signature(int $reportId, int $expires, string $locale): string
    {
        return hash_hmac('sha256', $reportId . '|' . $expires . '|' . $locale, $this->keys->appKey());
    }

    private function resolvePythonBinary(): string
    {
        if (is_string($this->pythonBinary) && trim($this->pythonBinary) !== '') {
            return trim($this->pythonBinary);
        }

        $configured = config('grupizo.pdf.python_binary');
        if (is_string($configured) && trim($configured) !== '') {
            return trim($configured);
        }

        return PHP_OS_FAMILY === 'Windows' ? 'python' : 'python3';
    }
}
