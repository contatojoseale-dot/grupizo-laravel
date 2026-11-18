<?php

declare(strict_types=1);

namespace App\Domain\Reports;

use App\Domain\I18n\LocaleResolver;
use App\Support\AssetVersion;
use DateTimeImmutable;
use Illuminate\Contracts\View\Factory;
use RuntimeException;
use Throwable;

/**
 * Shared rendering between the authenticated report preview and WeasyPrint PDF output.
 */
final class ReportRenderer
{
    public function __construct(
        private readonly Factory $views,
    ) {
    }

    /**
     * @param array<string, mixed> $data
     */
    public function renderDocument(array $data): string
    {
        return $this->views->make('reports.partials.report-document', ['data' => $data])->render();
    }

    /**
     * @param array<string, mixed> $data
     */
    public function renderStandalone(array $data, ?string $cspNonce = null): string
    {
        $meta = is_array($data['meta'] ?? null) ? $data['meta'] : [];
        $title = self::escape((string) ($meta['title'] ?? __('reports.renderer.default_title')));
        $locale = LocaleResolver::toUiLocale(app()->getLocale());
        $stylesheetUrl = $this->stylesheetUrl();
        $nonce = $cspNonce ?? $this->resolveCspNonce();

        return '<!doctype html><html lang="' . self::escape($locale) . '"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">'
            . '<title>' . $title . '</title><link rel="stylesheet" href="' . self::escape($stylesheetUrl) . '"></head>'
            . '<body class="report-print-body">' . $this->renderDocument($data)
            . '<script nonce="' . self::escape($nonce) . '">window.__GRUPIZO_REPORT_READY__=true;</script></body></html>';
    }

    public static function escape(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    public static function number(int|float|string|null $value, int $decimals = 0): string
    {
        return number_format((float) ($value ?? 0), $decimals, ',', '.');
    }

    public static function percent(int|float|string|null $value): string
    {
        return $value === null ? '-' : self::number((float) $value, 1) . '%';
    }

    public static function date(string $value, bool $withTime = false): string
    {
        if (trim($value) === '') {
            return '';
        }

        try {
            return (new DateTimeImmutable($value))->format($withTime ? 'd/m/Y · H:i' : 'd/m/Y');
        } catch (Throwable) {
            return $value;
        }
    }

    public static function status(string $status): string
    {
        return [
            'active' => __('reports.renderer.active'),
            'full' => __('reports.renderer.full'),
            'creating' => __('reports.renderer.creating'),
            'failed' => __('reports.library.unavailable'),
            'completed' => __('reports.renderer.completed'),
            'processing' => __('reports.status.processing'),
            'pending' => __('reports.status.pending'),
        ][$status] ?? ucfirst(str_replace('_', ' ', $status));
    }

    public static function change(?float $change): string
    {
        if ($change === null) {
            return '<span class="report-change is-new">' . self::escape(__('reports.renderer.new_in_period')) . '</span>';
        }

        $tone = $change > 0 ? 'is-positive' : ($change < 0 ? 'is-negative' : 'is-neutral');
        $prefix = $change > 0 ? '+' : '';

        return '<span class="report-change ' . $tone . '">'
            . self::escape(__('reports.renderer.change_vs_previous', ['change' => $prefix . self::number($change, 1)]))
            . '</span>';
    }

    /**
     * @param list<string> $labels
     * @param list<array{label: string, values: list<int>, color: string}> $series
     */
    public static function lineChart(array $labels, array $series): string
    {
        $left = 44.0;
        $top = 18.0;
        $chartWidth = 690.0;
        $chartHeight = 188.0;
        $allValues = [];
        foreach ($series as $item) {
            $allValues = array_merge($allValues, $item['values']);
        }
        $max = max(1, $allValues === [] ? 1 : max($allValues));
        $count = max(1, count($labels));
        $svg = '<svg class="report-line-chart" viewBox="0 0 760 250" role="img" aria-label="' . self::escape(__('reports.renderer.chart_evolution')) . '">';

        for ($i = 0; $i <= 4; $i++) {
            $y = $top + ($chartHeight * $i / 4);
            $axisValue = $max * (1 - $i / 4);
            $label = $max < 4 ? number_format($axisValue, 1, ',', '.') : number_format($axisValue, 0, ',', '.');
            $svg .= '<line x1="' . $left . '" y1="' . $y . '" x2="' . ($left + $chartWidth) . '" y2="' . $y . '" class="chart-grid"/>';
            $svg .= '<text x="36" y="' . ($y + 4) . '" text-anchor="end" class="chart-axis">' . $label . '</text>';
        }

        foreach ($series as $item) {
            $points = [];
            foreach ($item['values'] as $index => $value) {
                $x = $left + ($count <= 1 ? 0 : $chartWidth * $index / ($count - 1));
                $y = $top + $chartHeight - ($chartHeight * ((int) $value / $max));
                $points[] = round($x, 2) . ',' . round($y, 2);
            }
            if ($points !== []) {
                $svg .= '<polyline points="' . implode(' ', $points) . '" fill="none" stroke="' . self::escape($item['color']) . '" stroke-width="3" stroke-linecap="round" stroke-linejoin="round"/>';
            }
        }

        $step = max(1, (int) ceil($count / 6));
        foreach ($labels as $index => $label) {
            if ($index % $step !== 0 && $index !== $count - 1) {
                continue;
            }
            $x = $left + ($count <= 1 ? 0 : $chartWidth * $index / ($count - 1));
            $svg .= '<text x="' . round($x, 2) . '" y="232" text-anchor="middle" class="chart-axis">' . self::escape($label) . '</text>';
        }

        $legendX = $left;
        foreach ($series as $item) {
            $svg .= '<circle cx="' . $legendX . '" cy="246" r="4" fill="' . self::escape($item['color']) . '"/>'
                . '<text x="' . ($legendX + 10) . '" y="250" class="chart-legend">' . self::escape($item['label']) . '</text>';
            $legendX += 150;
        }

        return $svg . '</svg>';
    }

    public static function donut(int|float|string|null $value, string $color, string $label): string
    {
        $percentage = $value === null ? 0.0 : max(0.0, min(100.0, (float) $value));
        $display = $value === null ? '-' : self::percent($percentage);
        // Dash lengths in real units (circumference of r=46): the PDF engine ignores pathLength.
        $circumference = 2 * M_PI * 46;
        $dash = number_format($circumference * $percentage / 100, 2, '.', '');
        $gap = number_format($circumference, 2, '.', '');
        // Presentation attributes, not CSS: WeasyPrint ignores CSS classes inside SVG,
        // and the app's CSP forbids inline style attributes.
        $valueCircle = $value !== null && $percentage > 0
            ? '<circle cx="60" cy="60" r="46" class="report-donut-value" fill="none" stroke-width="10" stroke-linecap="round" transform="rotate(-90 60 60)" stroke="' . self::escape($color) . '" stroke-dasharray="' . $dash . ' ' . $gap . '"/>'
            : '';

        return '<div class="report-donut">'
            . '<svg viewBox="0 0 120 120" role="img" aria-label="' . self::escape($label . ': ' . $display) . '">'
            . '<circle cx="60" cy="60" r="46" class="report-donut-track" fill="none" stroke="#e8edf3" stroke-width="10"/>'
            . $valueCircle
            . '<text x="60" y="57" text-anchor="middle" class="report-donut-number" fill="#162238" font-size="17" font-weight="800">' . self::escape($display) . '</text>'
            . '<text x="60" y="75" text-anchor="middle" class="report-donut-label" fill="#718096" font-size="8" font-weight="700">' . self::escape(mb_strtoupper($label, 'UTF-8')) . '</text>'
            . '</svg></div>';
    }

    /**
     * Horizontal bar as SVG (no <progress>: PDF engines cannot draw it; no inline style: CSP).
     */
    public static function meter(
        int|float|string|null $value,
        int|float $max = 100,
        string $track = '#e3e9f0',
        string $fill = '#2d70e7',
        string $label = '',
    ): string {
        $ratio = $max > 0 ? max(0.0, min(1.0, (float) ($value ?? 0) / $max)) : 0.0;
        $width = round($ratio * 100, 2);

        return '<svg class="report-meter" viewBox="0 0 100 7" preserveAspectRatio="none" role="img" aria-label="' . self::escape($label) . '">'
            . '<rect width="100" height="7" rx="3.5" fill="' . self::escape($track) . '"/>'
            . ($width > 0 ? '<rect width="' . max(3.5, $width) . '" height="7" rx="3.5" fill="' . self::escape($fill) . '"/>' : '')
            . '</svg>';
    }

    /**
     * @param list<array{name?: string, label?: string, total?: int, value?: int}> $items
     */
    public static function bars(array $items): string
    {
        $values = array_map(static fn (array $item): int => (int) ($item['total'] ?? $item['value'] ?? 0), $items);
        $max = max(1, $values === [] ? 1 : max($values));
        $html = '<div class="report-bars">';
        foreach ($items as $item) {
            $value = (int) ($item['total'] ?? $item['value'] ?? 0);
            $label = (string) ($item['name'] ?? $item['label'] ?? __('reports.renderer.item'));
            $html .= '<div class="report-bar-row"><div><span>' . self::escape($label) . '</span><strong>' . self::number($value) . '</strong></div>'
                . self::meter($value, $max, '#e4e9ef', '#2563eb', $label . ': ' . self::number($value))
                . '</div>';
        }

        return $html . '</div>';
    }

    private function stylesheetUrl(): string
    {
        try {
            return AssetVersion::stylesheetUrls(['pages/reports.css'])[0];
        } catch (RuntimeException) {
            return '/assets/css/pages/reports.css?v=1';
        }
    }

    private function resolveCspNonce(): string
    {
        $shared = $this->views->shared('cspNonce');
        if (is_string($shared)) {
            return $shared;
        }

        if (app()->bound('request')) {
            $attribute = request()->attributes->get('csp_nonce');
            if (is_string($attribute)) {
                return $attribute;
            }
        }

        return '';
    }
}
