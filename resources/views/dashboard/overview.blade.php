@php
    use App\Support\LocaleFormat;

    ['analytics' => $analytics, 'period' => $period, 'selected' => $selected, 'campaigns' => $campaigns] = $overview;
@endphp
<div class="overview-shell">
    <p class="overview-intro">{{ __('dashboard.operational.subtitle') }}</p>
    @if ($period->invalid)
        <p class="overview-filter-error" role="alert">{{ __('dashboard.operational.filters.invalid') }}</p>
    @endif
    <section class="overview-panel overview-performance" aria-labelledby="performance-heading">
        <header class="overview-panel-header">
            <div>
                <h2 id="performance-heading">{{ __('dashboard.operational.performance.title_before') }} <em>{{ __('dashboard.operational.performance.title_accent') }}</em></h2>
                <p>{{ __('dashboard.operational.performance.description') }}</p>
            </div>
            @if ($selected !== null)
                @include('dashboard.filters')
            @endif
        </header>
        @if ($analytics === null)
            <div class="overview-empty">
                <p>{{ __('dashboard.operational.empty_campaign') }}</p>
                <a href="{{ route('campaigns.index') }}">{{ __('dashboard.operational.open_campaigns') }}</a>
            </div>
        @else
            @php
                $metrics = [
                    'entries' => ['entry', LocaleFormat::number($analytics['entrances']), 'entries_help', 'M5 17 17 5M8 5h9v9'],
                    'exits' => ['exit', LocaleFormat::number($analytics['exits']), 'exits_help', 'm5 7 12 12m0-9v9H8'],
                    'evasion' => ['evasion', LocaleFormat::percent($analytics['evasion'], 1), 'evasion_summary', 'M12 3a9 9 0 1 0 9 9h-9zM15 3v6h6a9 9 0 0 0-6-6'],
                    'net' => ['net', ($analytics['net'] > 0 ? '+' : '') . LocaleFormat::number($analytics['net']), 'net_help', 'M4 19V13h4v6m2 0V9h4v10m2 0V5h4v14'],
                ];
            @endphp
            <div class="overview-performance-grid">
                @foreach ($metrics as $key => [$style, $value, $help, $icon])
                    <article class="overview-metric is-{{ $style }}">
                        <span class="overview-metric-icon" aria-hidden="true"><svg viewBox="0 0 24 24"><path d="{{ $icon }}"/></svg></span>
                        <span>{{ __('dashboard.operational.metrics.' . $key) }}</span>
                        <strong @class(['is-net' => $key === 'net'])>{{ $value }}</strong>
                        <small>{{ __('dashboard.operational.metrics.' . $help) }}</small>
                    </article>
                @endforeach
            </div>
        @endif
    </section>

    <section class="overview-panel overview-chart-panel" id="overview-chart" aria-labelledby="overview-chart-heading">
        <header class="overview-panel-header">
            <div>
                <h2 id="overview-chart-heading">{{ __('dashboard.operational.chart.title') }}</h2>
                <p>{{ __('dashboard.operational.chart.description') }}</p>
            </div>
            @if ($selected !== null)
                <div class="overview-chart-actions">
                    @include('dashboard.filters')
                    <a class="overview-export" href="{{ route('dashboard', [
                        'campaign' => $selected['id'],
                        'period' => $period->choice,
                        'from' => $period->start->format('Y-m-d'),
                        'to' => $period->end->format('Y-m-d'),
                        'export' => 'csv',
                    ]) }}">{{ __('dashboard.operational.chart.export') }}</a>
                </div>
            @endif
        </header>
        @if ($analytics === null)
            <div class="overview-empty">{{ __('dashboard.operational.empty_chart') }}</div>
        @else
            @include('dashboard.chart', ['days' => $analytics['days']])
        @endif
    </section>
</div>
