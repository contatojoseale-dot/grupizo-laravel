@php
    use App\Support\LocaleFormat;

    $chartMax = max(4, (int) ceil(max(array_merge(array_column($days, 'add'), array_column($days, 'remove'))) / 4) * 4);
    $x = static fn (int $index): float => 44 + 1012 * $index / max(1, count($days) - 1);
    $y = static fn (int $value): float => 16 + 220 * (1 - $value / $chartMax);
    $series = ['add' => 'entries', 'remove' => 'exits'];
    $entryLabel = __('dashboard.operational.metrics.entries');
    $exitLabel = __('dashboard.operational.metrics.exits');
    $tickSpacing = max(1, (int) ceil(count($days) / 8));
@endphp
<div class="overview-chart-scroll" data-overview-chart data-entry-label="{{ $entryLabel }}" data-exit-label="{{ $exitLabel }}">
    <svg class="overview-line-chart" viewBox="0 0 1080 276" role="img" aria-labelledby="overview-chart-title overview-chart-description">
        <title id="overview-chart-title">{{ __('dashboard.operational.chart.title') }}</title>
        <desc id="overview-chart-description">{{ __('dashboard.operational.chart.accessible_description') }}</desc>
        @for ($tick = 0; $tick <= 4; $tick++)
            @php
                $value = (int) ($chartMax * (4 - $tick) / 4);
            @endphp
            <line x1="44" x2="1056" y1="{{ $y($value) }}" y2="{{ $y($value) }}" class="overview-chart-grid"/>
            <text x="35" y="{{ $y($value) + 4 }}" text-anchor="end" class="overview-chart-axis">{{ LocaleFormat::number($value) }}</text>
        @endfor
        @foreach ($series as $metric => $class)
            @php
                $points = [];
                foreach ($days as $index => $day) {
                    $points[] = $x($index) . ',' . $y($day[$metric]);
                }
            @endphp
            <polyline points="{{ implode(' ', $points) }}" class="overview-chart-line is-{{ $class }}"/>
        @endforeach
        @foreach ($days as $index => $day)
            @php
                $date = LocaleFormat::date($day['date']);
            @endphp
            @if ($index % $tickSpacing === 0 || $loop->last)
                <text x="{{ $x($index) }}" y="260" text-anchor="middle" class="overview-chart-axis">{{ substr($date, 0, 5) }}</text>
            @endif
            @foreach ($series as $metric => $class)
                <circle class="overview-chart-point is-{{ $class }}" cx="{{ $x($index) }}" cy="{{ $y($day[$metric]) }}" r="4"
                        tabindex="{{ $metric === 'add' ? '0' : '-1' }}" data-chart-date="{{ $date }}"
                        data-chart-entries="{{ $day['add'] }}" data-chart-exits="{{ $day['remove'] }}">
                    <title>{{ $date }} · {{ $entryLabel }} {{ $day['add'] }} · {{ $exitLabel }} {{ $day['remove'] }}</title>
                </circle>
            @endforeach
        @endforeach
    </svg>
    <div class="overview-chart-tooltip" role="status" hidden data-overview-chart-tooltip></div>
</div>
<div class="overview-chart-legend">
    <span class="is-entries">{{ $entryLabel }}</span>
    <span class="is-exits">{{ $exitLabel }}</span>
    <span class="is-members">{{ __('dashboard.operational.chart.members') }}</span>
</div>
<p class="overview-data-note">{{ __('dashboard.operational.chart.history_unavailable') }}</p>
