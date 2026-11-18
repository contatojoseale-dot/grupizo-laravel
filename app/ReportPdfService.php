<?php

declare(strict_types=1);

/** Gera PDF temporário via WeasyPrint sem armazenar o arquivo no banco. */
final class ReportPdfService
{
    public static function signedRenderUrl(int $reportId, int $ttlSeconds = 120): string
    {
        $expires = time() + max(30, min(300, $ttlSeconds));
        $locale = Translation::locale();
        $signature = hash_hmac('sha256', $reportId . '|' . $expires . '|' . $locale, Config::appKey());
        $baseUrl = rtrim((string) (Config::get('REPORT_RENDER_BASE_URL', Config::appUrl()) ?? Config::appUrl()), '/');
        return $baseUrl . '/report-print.php?' . http_build_query(['report' => $reportId, 'expires' => $expires, 'signature' => $signature, 'locale' => $locale]);
    }

    public static function verifyRenderToken(int $reportId, int $expires, string $signature, string $locale = 'pt-BR'): bool
    {
        if ($expires < time() || $expires > time() + 600 || preg_match('/^[a-f0-9]{64}$/', $signature) !== 1) {
            return false;
        }
        return LocaleResolver::enabled($locale) && hash_equals(hash_hmac('sha256', $reportId . '|' . $expires . '|' . $locale, Config::appKey()), $signature);
    }

    /** Builds the report HTML in-process and converts it with WeasyPrint (bin/render-report-pdf.py). */
    public static function render(array $report): string
    {
        $directory = APP_ROOT . '/storage/reports';
        if (!is_dir($directory) && !mkdir($directory, 0700, true) && !is_dir($directory)) {
            throw new RuntimeException('Não foi possível preparar o diretório temporário do relatório.');
        }
        $temporary = tempnam($directory, 'report-');
        if (!is_string($temporary)) {
            throw new RuntimeException('Não foi possível reservar o PDF temporário.');
        }
        @unlink($temporary);
        $pdfPath = $temporary . '.pdf';
        $html = ReportRenderer::renderStandalone((new ReportService())->generate($report));
        $python = Config::get('REPORT_PDF_PYTHON', PHP_OS_FAMILY === 'Windows' ? 'python' : 'python3') ?? 'python3';
        $command = [$python, APP_ROOT . '/bin/render-report-pdf.py', $pdfPath];
        $pipes = [];
        $process = proc_open($command, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, APP_ROOT, null, ['bypass_shell' => true]);
        if (!is_resource($process)) {
            throw new RuntimeException('Não foi possível iniciar o gerador de PDF.');
        }
        fwrite($pipes[0], $html);
        fclose($pipes[0]);
        stream_set_blocking($pipes[1], false);
        stream_set_blocking($pipes[2], false);
        $stdout = '';
        $stderr = '';
        $deadline = microtime(true) + 60;
        do {
            $stdout .= stream_get_contents($pipes[1]) ?: '';
            $stderr .= stream_get_contents($pipes[2]) ?: '';
            $status = proc_get_status($process);
            if (!$status['running']) {
                break;
            }
            if (microtime(true) >= $deadline) {
                proc_terminate($process);
                @unlink($pdfPath);
                throw new RuntimeException('A geração do PDF excedeu o tempo permitido.');
            }
            usleep(50_000);
        } while (true);
        $stdout .= stream_get_contents($pipes[1]) ?: '';
        $stderr .= stream_get_contents($pipes[2]) ?: '';
        fclose($pipes[1]);
        fclose($pipes[2]);
        proc_close($process);
        if (!is_file($pdfPath) || filesize($pdfPath) < 1_000) {
            @unlink($pdfPath);
            throw new RuntimeException('O WeasyPrint não conseguiu concluir o PDF. ' . mb_substr(trim($stderr ?: $stdout), -500));
        }
        return $pdfPath;
    }

    public static function downloadFilename(array $report): string
    {
        $parts = ['relatorio', (string) $report['client_name'], (string) (($report['campaign_name'] ?? null) ?: 'todas-as-campanhas'), (string) $report['period_start'], (string) $report['period_end']];
        $value = implode('-', $parts);
        $ascii = iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $value);
        $slug = strtolower(is_string($ascii) ? $ascii : $value);
        $slug = trim((string) preg_replace('/[^a-z0-9]+/', '-', $slug), '-');
        return mb_substr($slug !== '' ? $slug : 'relatorio-grupizo', 0, 150) . '.pdf';
    }
}
