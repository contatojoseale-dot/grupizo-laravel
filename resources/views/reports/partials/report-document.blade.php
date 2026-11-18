@php
    use App\Domain\Reports\ReportRenderer;

    /** @var array<string, mixed> $data */
    $meta = is_array($data['meta'] ?? null) ? $data['meta'] : [];
    $summary = is_array($data['summary'] ?? null) ? $data['summary'] : [];
    $selected = is_array($data['selected_sections'] ?? null) ? $data['selected_sections'] : [];
    $availability = is_array($data['availability'] ?? null) ? $data['availability'] : [];
    $show = static fn (string $section): bool => in_array($section, $selected, true) && ($availability[$section] ?? false) === true;
@endphp
<article class="performance-report">
    <img class="report-watermark" src="/assets/brand/brand-mark-monochrome.svg" alt="" aria-hidden="true">
    <header class="report-cover">
        <div class="report-brand"><img src="/assets/brand/app-icon.svg" alt="" width="44" height="44"><span>Grupizo</span></div>
        <div class="report-cover-copy">
            <p>{{ __('reports.document.cover_label') }}</p>
            <h1>{{ (string) ($meta['title'] ?? '') }}</h1>
            <span>{{ __('reports.document.cover_description') }}</span>
        </div>
        <dl class="report-meta-grid">
            <div><dt>{{ __('reports.document.client') }}</dt><dd>{{ (string) ($meta['client_name'] ?? '') }}</dd></div>
            <div><dt>{{ __('reports.library.campaign') }}</dt><dd>{{ (string) ($meta['campaign_name'] ?? '') }}</dd></div>
            <div><dt>{{ __('reports.library.period') }}</dt><dd>{{ ReportRenderer::date((string) ($meta['period_start'] ?? '')) }} - {{ ReportRenderer::date((string) ($meta['period_end'] ?? '')) }}</dd></div>
            <div><dt>{{ __('reports.library.generated_at') }}</dt><dd>{{ ReportRenderer::date((string) ($meta['created_at'] ?? ''), true) }}</dd></div>
        </dl>
    </header>

    @if ($show('summary'))
    <section class="report-section">
        <header class="report-section-heading"><div><small>{{ __('reports.document.executive_view') }}</small><h2>{{ __('reports.document.period_summary') }}</h2></div><p>{{ __('reports.document.summary_description') }}</p></header>
        <div class="report-metric-grid">
            <article><span>{{ __('reports.document.current_members') }}</span><strong>{{ ReportRenderer::number($summary['current_members'] ?? 0) }}</strong><small>{{ (string) ($summary['member_basis'] ?? '') }}</small></article>
            <article><span>{{ __('reports.document.period_entries') }}</span><strong>{{ ReportRenderer::number($summary['new_members'] ?? 0) }}</strong>{!! ReportRenderer::change(isset($summary['new_members_change']) ? (float) $summary['new_members_change'] : null) !!}</article>
            <article><span>{{ __('reports.document.period_departures') }}</span><strong>{{ ReportRenderer::number($summary['departures'] ?? 0) }}</strong><small>{{ __('reports.document.campaign_events') }}</small></article>
            <article><span>{{ __('reports.document.net_growth') }}</span><strong class="{{ (int) ($summary['net_member_growth'] ?? 0) < 0 ? 'report-value-negative' : 'report-value-positive' }}">{{ (int) ($summary['net_member_growth'] ?? 0) > 0 ? '+' : '' }}{{ ReportRenderer::number($summary['net_member_growth'] ?? 0) }}</strong><small>{{ __('reports.document.entries_minus_departures') }}</small></article>
            <article><span>{{ __('reports.document.evasion_rate') }}</span><strong>{{ ReportRenderer::percent($summary['evasion_rate'] ?? null) }}</strong><small>{{ __('reports.document.departures_vs_base') }}</small></article>
            <article><span>{{ __('reports.document.captured_contacts') }}</span><strong>{{ ReportRenderer::number($summary['contacts_captured'] ?? 0) }}</strong>{!! ReportRenderer::change(isset($summary['contacts_captured_change']) ? (float) $summary['contacts_captured_change'] : null) !!}</article>
            <article><span>{{ __('reports.sections.communities.label') }}</span><strong>{{ ReportRenderer::number($summary['communities'] ?? 0) }}</strong><small>{{ __('reports.document.active_or_available') }}</small></article>
            <article><span>{{ __('reports.document.average_per_community') }}</span><strong>{{ ReportRenderer::number($summary['average_members_per_community'] ?? null, 1) }}</strong><small>{{ __('reports.document.current_members_per_community') }}</small></article>
            <article><span>{{ __('reports.document.confirmed_sends') }}</span><strong>{{ ReportRenderer::number($summary['messages_sent'] ?? 0) }}</strong>{!! ReportRenderer::change(isset($summary['messages_sent_change']) ? (float) $summary['messages_sent_change'] : null) !!}</article>
            <article class="is-wide"><span>{{ __('reports.document.connected_numbers') }}</span><strong>{{ ReportRenderer::number($summary['connected_numbers'] ?? 0) }}/{{ ReportRenderer::number($summary['total_numbers'] ?? 0) }}</strong><small>{{ __('reports.document.current_status') }}</small></article>
        </div>
    </section>
    @endif

    @if ($show('analysis'))
    @php /** @var array<string, mixed> $analysis */ $analysis = is_array($data['analysis'] ?? null) ? $data['analysis'] : []; @endphp
    <section class="report-section report-analysis-section">
        <header class="report-section-heading"><div><small>{{ __('reports.sections.analysis.label') }}</small><h2>{{ __('reports.document.campaign_efficiency') }}</h2></div><p>{{ __('reports.document.analysis_description') }}</p></header>
        <div class="report-donut-grid">
            <article>{!! ReportRenderer::donut($analysis['retention_rate'] ?? null, '#2563eb', __('reports.document.retention')) !!}<p>{{ __('reports.document.retention_description') }}</p></article>
            <article>{!! ReportRenderer::donut($analysis['capture_rate'] ?? null, '#14b8a6', __('reports.document.capture')) !!}<p>{{ __('reports.document.capture_description') }}</p></article>
            <article>{!! ReportRenderer::donut($analysis['send_rate'] ?? null, '#7c5cff', __('reports.document.sends')) !!}<p>{{ __('reports.document.sends_description') }}</p></article>
            <article>{!! ReportRenderer::donut($analysis['average_community_occupancy'] ?? null, '#f59e0b', __('reports.document.occupancy')) !!}<p>{{ __('reports.document.occupancy_description') }}</p></article>
        </div>
        <div class="report-analysis-facts">
            <span><strong>{{ ReportRenderer::percent($analysis['evasion_rate'] ?? null) }}</strong> {{ __('reports.document.evasion_fact') }}</span>
            <span><strong>{{ ReportRenderer::number($summary['available_community_capacity'] ?? 0) }}</strong> {{ trans_choice('reports.document.capacity_fact', (int) ($summary['available_community_capacity'] ?? 0)) }}</span>
            <span><strong>{{ ReportRenderer::number($summary['near_capacity_communities'] ?? 0) }}</strong> {{ trans_choice('reports.document.near_capacity_fact', (int) ($summary['near_capacity_communities'] ?? 0)) }}</span>
        </div>
        <p class="report-data-note">{{ __('reports.document.evasion_note') }}</p>
    </section>
    @endif

    @if ($show('growth'))
    @php /** @var array<string, mixed> $growth */ $growth = is_array($data['growth'] ?? null) ? $data['growth'] : []; @endphp
    <section class="report-section report-chart-section">
        <header class="report-section-heading"><div><small>{{ __('reports.sections.growth.label') }}</small><h2>{{ __('reports.document.entries_over_period') }}</h2></div></header>
        <div class="report-highlight-row"><article><span>{{ __('reports.document.entries') }}</span><strong>{{ ReportRenderer::number($growth['total_members'] ?? 0) }}</strong><small>{{ ReportRenderer::number($growth['daily_average'] ?? 0, 1) }} {{ __('reports.document.per_day') }}</small></article><article><span>{{ __('reports.document.exits') }}</span><strong>{{ ReportRenderer::number($growth['total_exits'] ?? 0) }}</strong></article><article><span>{{ __('reports.document.net_balance') }}</span><strong class="{{ (int) ($growth['net_growth'] ?? 0) < 0 ? 'report-value-negative' : 'report-value-positive' }}">{{ (int) ($growth['net_growth'] ?? 0) > 0 ? '+' : '' }}{{ ReportRenderer::number($growth['net_growth'] ?? 0) }}</strong></article><article><span>{{ __('reports.document.best_day') }}</span><strong>{{ (string) ($growth['best_day'] ?? '-') }}</strong><small>{{ ReportRenderer::number($growth['best_day_members'] ?? 0) }} {{ trans_choice('reports.document.entries_count', (int) ($growth['best_day_members'] ?? 0)) }}</small></article></div>
        {!! ReportRenderer::lineChart($growth['labels'] ?? [], [['label' => __('reports.document.entries'), 'values' => $growth['members'] ?? [], 'color' => '#2563eb'], ['label' => __('reports.document.exits'), 'values' => $growth['exits'] ?? [], 'color' => '#ef476f'], ['label' => __('reports.document.contacts'), 'values' => $growth['contacts'] ?? [], 'color' => '#14b8a6']]) !!}
    </section>
    @endif

    @if ($show('communities'))
    @php /** @var array<string, mixed> $communities */ $communities = is_array($data['communities'] ?? null) ? $data['communities'] : []; @endphp
    <section class="report-section">
        <header class="report-section-heading"><div><small>{{ __('reports.document.structure') }}</small><h2>{{ __('reports.sections.communities.label') }}</h2></div><p>{{ __('reports.document.communities_description') }}</p></header>
        @if (is_array($communities['top_growth'] ?? null) || is_array($communities['top_contacts'] ?? null))
        <div class="report-callouts">
            @if (is_array($communities['top_growth'] ?? null))<article><span>{{ __('reports.document.highest_growth') }}</span><strong>{{ (string) $communities['top_growth']['name'] }}</strong><small>+{{ ReportRenderer::number($communities['top_growth']['new_members']) }} {{ trans_choice('reports.document.members_count', (int) $communities['top_growth']['new_members']) }}</small></article>@endif
            @if (is_array($communities['top_contacts'] ?? null))<article><span>{{ __('reports.document.most_contacts') }}</span><strong>{{ (string) $communities['top_contacts']['name'] }}</strong><small>{{ ReportRenderer::number($communities['top_contacts']['contacts']) }} {{ trans_choice('reports.document.contacts_count', (int) $communities['top_contacts']['contacts']) }}</small></article>@endif
        </div>
        @endif
        <div class="report-community-facts"><span><strong>{{ ReportRenderer::percent($communities['average_occupancy'] ?? null) }}</strong> {{ __('reports.document.average_occupancy') }}</span><span><strong>{{ ReportRenderer::number($communities['available_capacity'] ?? 0) }}</strong> {{ trans_choice('reports.document.available_places', (int) ($communities['available_capacity'] ?? 0)) }}</span><span><strong>{{ ReportRenderer::number($communities['near_capacity_count'] ?? 0) }}</strong> {{ trans_choice('reports.document.near_full', (int) ($communities['near_capacity_count'] ?? 0)) }}</span></div>
        <div class="report-table-wrap"><table class="report-communities-table"><thead><tr><th>{{ __('reports.document.community') }}</th><th class="numeric">{{ __('reports.document.members') }}</th><th class="numeric">{{ __('reports.document.movement') }}</th><th class="numeric">{{ __('reports.document.balance') }}</th><th class="numeric">{{ __('reports.document.contacts') }}</th><th>{{ __('reports.document.occupancy') }}</th></tr></thead><tbody>@foreach (($communities['items'] ?? []) as $item)<tr><td><strong>{{ (string) $item['name'] }}</strong><small class="report-community-status">{{ ReportRenderer::status((string) $item['status']) }}</small></td><td class="numeric">{{ ReportRenderer::number($item['members']) }}</td><td class="numeric"><span class="report-movement"><b>{{ (int) $item['new_members'] > 0 ? '+' : '' }}{{ ReportRenderer::number($item['new_members']) }}</b><i>{{ (int) $item['departures'] > 0 ? '-' : '' }}{{ ReportRenderer::number($item['departures']) }}</i></span></td><td class="numeric {{ (int) $item['net_growth'] < 0 ? 'report-value-negative' : 'report-value-positive' }}">{{ (int) $item['net_growth'] > 0 ? '+' : '' }}{{ ReportRenderer::number($item['net_growth']) }}</td><td class="numeric">{{ ReportRenderer::number($item['contacts']) }}</td><td><div class="occupancy">{!! ReportRenderer::meter(min(100, (float) $item['occupancy']), 100, '#e3e9f0', '#2d70e7', ReportRenderer::percent($item['occupancy'])) !!}<span>{{ ReportRenderer::percent($item['occupancy']) }}</span></div></td></tr>@endforeach</tbody></table></div>
        @if (((int) ($communities['hidden_count'] ?? 0)) > 0)<p class="report-more">+ {{ ReportRenderer::number($communities['hidden_count']) }} {{ trans_choice('reports.document.other_communities', (int) $communities['hidden_count']) }}</p>@endif
    </section>
    @endif

    @if ($show('contacts'))
    @php /** @var array<string, mixed> $contacts */ $contacts = is_array($data['contacts'] ?? null) ? $data['contacts'] : []; @endphp
    <section class="report-section report-split-section">
        <div>
            <header class="report-section-heading"><div><small>{{ __('reports.document.audience') }}</small><h2>{{ __('reports.sections.contacts.label') }}</h2></div></header>
            <div class="report-highlight-row is-compact"><article><span>{{ __('reports.document.captured') }}</span><strong>{{ ReportRenderer::number($contacts['captured'] ?? 0) }}</strong></article><article><span>{{ __('reports.document.new') }}</span><strong>{{ ReportRenderer::number($contacts['new'] ?? 0) }}</strong></article><article><span>{{ __('reports.document.existing') }}</span><strong>{{ ReportRenderer::number($contacts['existing'] ?? 0) }}</strong></article><article><span>{{ __('reports.document.capture_rate') }}</span><strong>{{ ReportRenderer::percent($contacts['capture_rate'] ?? null) }}</strong></article></div>
        </div>
        @if (($contacts['origins'] ?? []) !== [])<div class="report-origin-card"><h3>{{ __('reports.document.contact_origins') }}</h3>{!! ReportRenderer::bars($contacts['origins']) !!}</div>@endif
    </section>
    @endif

    @if ($show('broadcasts'))
    @php /** @var array<string, mixed> $broadcasts */ $broadcasts = is_array($data['broadcasts'] ?? null) ? $data['broadcasts'] : []; @endphp
    <section class="report-section report-split-section">
        <div><header class="report-section-heading"><div><small>{{ __('reports.document.communication') }}</small><h2>{{ __('reports.sections.broadcasts.label') }}</h2></div></header><div class="report-highlight-row is-compact"><article><span>{{ __('reports.document.confirmed') }}</span><strong>{{ ReportRenderer::number($broadcasts['sent'] ?? 0) }}</strong></article><article><span>{{ __('reports.document.failed') }}</span><strong>{{ ReportRenderer::number($broadcasts['failed'] ?? 0) }}</strong></article><article><span>{{ __('reports.document.unconfirmed') }}</span><strong>{{ ReportRenderer::number($broadcasts['unconfirmed'] ?? 0) }}</strong></article><article><span>{{ __('reports.document.confirmed_rate') }}</span><strong>{{ ReportRenderer::percent($broadcasts['send_rate'] ?? null) }}</strong></article></div><p class="report-data-note">{{ __('reports.document.broadcast_note') }}</p></div>
        @if (($broadcasts['daily'] ?? []) !== [])<div class="report-origin-card"><h3>{{ __('reports.document.sends_per_day') }}</h3>{!! ReportRenderer::bars($broadcasts['daily']) !!}</div>@endif
    </section>
    @endif

    @if ($show('automations'))
    @php /** @var array<string, mixed> $automations */ $automations = is_array($data['automations'] ?? null) ? $data['automations'] : []; @endphp
    <section class="report-section">
        <header class="report-section-heading"><div><small>{{ __('reports.document.productivity') }}</small><h2>{{ __('reports.document.automations') }}</h2></div></header>
        <div class="report-highlight-row"><article><span>{{ __('reports.document.executions') }}</span><strong>{{ ReportRenderer::number($automations['executions'] ?? 0) }}</strong></article><article><span>{{ __('reports.document.completed') }}</span><strong>{{ ReportRenderer::number($automations['succeeded'] ?? 0) }}</strong></article><article><span>{{ __('reports.document.errors') }}</span><strong>{{ ReportRenderer::number($automations['failed'] ?? 0) }}</strong></article><article><span>{{ __('reports.document.success_rate') }}</span><strong>{{ ReportRenderer::percent($automations['success_rate'] ?? null) }}</strong></article></div>
        <div class="report-table-wrap"><table><thead><tr><th>{{ __('reports.document.automation') }}</th><th class="numeric">{{ __('reports.document.executions') }}</th><th class="numeric">{{ __('reports.document.success') }}</th><th class="numeric">{{ __('reports.document.errors') }}</th></tr></thead><tbody>@foreach (($automations['items'] ?? []) as $item)<tr><td><strong>{{ (string) $item['name'] }}</strong></td><td class="numeric">{{ ReportRenderer::number($item['executions']) }}</td><td class="numeric">{{ ReportRenderer::percent($item['success_rate']) }}</td><td class="numeric">{{ ReportRenderer::number($item['failed']) }}</td></tr>@endforeach</tbody></table></div>
    </section>
    @endif

    @if ($show('health'))
    @php /** @var array<string, mixed> $health */ $health = is_array($data['health'] ?? null) ? $data['health'] : []; @endphp
    <section class="report-section report-health-section">
        <div class="report-health-score"><span>{{ __('reports.sections.health.label') }}</span><strong>{{ ReportRenderer::number($health['score'] ?? 0) }}<small>/100</small></strong>{!! ReportRenderer::meter((int) ($health['score'] ?? 0), 100, '#324969', '#13b8a6', (int) ($health['score'] ?? 0) . '/100') !!}</div>
        <div class="report-health-list">@foreach (($health['indicators'] ?? []) as $indicator)<p class="is-{{ (string) $indicator['tone'] }}"><span aria-hidden="true">{{ $indicator['tone'] === 'good' ? '✓' : '!' }}</span>{{ (string) $indicator['text'] }}</p>@endforeach</div>
    </section>
    @endif

    @if ($show('incidents'))
    <section class="report-section report-incidents-section"><header class="report-section-heading"><div><small>{{ __('reports.document.follow_up') }}</small><h2>{{ __('reports.document.important_incidents') }}</h2></div></header><div class="report-incidents">@foreach (($data['incidents'] ?? []) as $incident)<article class="is-{{ (string) $incident['tone'] }}"><time>{{ (string) $incident['date'] }}</time><strong>{{ (string) $incident['title'] }}</strong><p>{{ (string) $incident['description'] }}</p></article>@endforeach</div></section>
    @endif

    @if ($show('insights'))
    @php /** @var array<string, mixed> $analysis */ $analysis = is_array($data['analysis'] ?? null) ? $data['analysis'] : []; @endphp
    <section class="report-section report-insights">
        <header class="report-section-heading"><div><small>{{ __('reports.document.analysis') }}</small><h2>{{ __('reports.document.period_highlights') }}</h2></div><p>{{ __('reports.document.highlights_description') }}</p></header>
        <div class="report-insights-grid">
            <article><span>{{ __('reports.document.current_base') }}</span><strong>{{ ReportRenderer::number($summary['current_members'] ?? 0) }}</strong><small>{{ trans_choice('reports.document.members_in_communities', (int) ($summary['current_members'] ?? 0)) }}</small></article>
            <article><span>{{ __('reports.document.period_balance') }}</span><strong class="{{ (int) ($summary['net_member_growth'] ?? 0) < 0 ? 'is-negative' : 'is-positive' }}">{{ (int) ($summary['net_member_growth'] ?? 0) > 0 ? '+' : '' }}{{ ReportRenderer::number($summary['net_member_growth'] ?? 0) }}</strong><small>{{ __('reports.document.entries_less_exits') }}</small></article>
            <article><span>{{ __('reports.document.evasion_rate') }}</span><strong>{{ ReportRenderer::percent($analysis['evasion_rate'] ?? null) }}</strong><small>{{ __('reports.document.departures_vs_base_lower') }}</small></article>
            <article><span>{{ __('reports.document.average_occupancy_title') }}</span><strong>{{ ReportRenderer::percent($analysis['average_community_occupancy'] ?? null) }}</strong><small>{{ __('reports.document.community_capacity') }}</small></article>
            <article><span>{{ __('reports.document.available_capacity') }}</span><strong>{{ ReportRenderer::number($summary['available_community_capacity'] ?? 0) }}</strong><small>{{ trans_choice('reports.document.places_in_communities', (int) ($summary['available_community_capacity'] ?? 0)) }}</small></article>
            <article><span>{{ __('reports.document.capture_rate_title') }}</span><strong>{{ ReportRenderer::percent($analysis['capture_rate'] ?? null) }}</strong><small>{{ __('reports.document.contacts_vs_entries') }}</small></article>
        </div>
        <div class="report-insights-list">@foreach (($data['insights'] ?? []) as $insight)<blockquote>{{ (string) $insight }}</blockquote>@endforeach</div>
    </section>
    @endif

    <footer class="report-footer"><span>{{ __('reports.document.footer_date', ['date' => ReportRenderer::date((string) ($meta['created_at'] ?? ''), true)]) }}</span><strong>{{ __('reports.document.footer_brand') }}</strong></footer>
</article>
