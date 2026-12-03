<?php

declare(strict_types=1);

namespace App\Domain\Reports;

use App\Domain\I18n\LocaleResolver;
use App\Domain\Security\AppKeyResolver;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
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
        $input = tmpfile();
        $output = tmpfile();
        $errors = tmpfile();
        if ($input === false || $output === false || $errors === false) {
            throw new RuntimeException((string) __('reports.service.pdf_engine_start_failed'));
        }
        fwrite($input, $html);
        rewind($input);
        $pipes = [];
        $process = @proc_open($command, [$input, $output, $errors], $pipes, base_path(), null, ['bypass_shell' => true]);
        if (!is_resource($process)) {
            throw new RuntimeException((string) __('reports.service.pdf_engine_start_failed'));
        }

        $deadline = microtime(true) + max(0.05, $this->timeoutSeconds);
        while (proc_get_status($process)['running']) {
            if (microtime(true) >= $deadline) {
                proc_terminate($process);
                proc_close($process);
                @unlink($pdfPath);
                throw new RuntimeException((string) __('reports.service.pdf_timeout'));
            }
            usleep(50_000);
        }
        $exitCode = proc_close($process);
        $stderr = $this->processOutputTail($errors);
        $stdout = $this->processOutputTail($output);

        clearstatcache(true, $pdfPath);
        if ($exitCode !== 0 || !is_file($pdfPath) || (int) filesize($pdfPath) < 1_000) {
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
        $ascii = strtolower(Str::ascii(implode('-', $parts)));
        $slug = trim((string) preg_replace('/[^a-z0-9]+/', '-', $ascii), '-');

        return mb_substr($slug !== '' ? $slug : 'relatorio-grupizo', 0, 150) . '.pdf';
    }

    /** @param resource $stream */
    private function processOutputTail($stream): string
    {
        $size = fstat($stream)['size'] ?? 0;
        fseek($stream, max(0, $size - 2_000));

        return stream_get_contents($stream) ?: '';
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
