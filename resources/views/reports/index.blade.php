@php
    $reportStatusLabels = [
        'pending' => __('reports.status.pending'),
        'processing' => __('reports.status.processing'),
        'completed' => __('reports.status.completed'),
        'failed' => __('reports.status.failed'),
    ];
    $successMessage = session('success');
    $errorMessage = session('error');
    $today = date('Y-m-d');
    $periods = ['today', 'yesterday', 'last_7_days', 'last_30_days', 'this_month', 'previous_month', 'custom'];
@endphp
<x-layouts.dashboard
    :page-title="__('reports.title')"
    active-page="Relatórios"
    body-class="dashboard-body reports-page"
    :page-styles="['pages/reports.css']"
    :page-translation-keys="['reports.dialog.select_all', 'reports.dialog.deselect_all', 'reports.feedback.select_campaign', 'reports.feedback.select_section', 'reports.feedback.generating']"
>
<main class="reports-main">
    <header class="reports-hero">
        <div>
            <p class="dashboard-kicker">{{ __('reports.hero.performance_for', ['client' => (string) $client['name']]) }}</p>
            <h1>{{ __('reports.title') }}</h1>
            <p>{{ __('reports.hero.description') }}</p>
        </div>
        <button class="reports-generate-button" type="button" data-report-dialog-open><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M12 5v14M5 12h14"></path></svg>{{ __('reports.hero.generate') }}</button>
    </header>

    @if (is_string($successMessage) && $successMessage !== '')<div class="alert alert-success" role="status"><span aria-hidden="true">✓</span>{{ $successMessage }}</div>@endif
    @if (is_string($errorMessage) && $errorMessage !== '')<div class="alert alert-error" role="alert">{{ $errorMessage }}</div>@endif

    <section class="reports-overview" aria-label="{{ __('reports.overview.label') }}">
        <article>
            <span>{{ __('reports.overview.generated') }}</span>
            <strong>{{ number_format($completedCount, 0, ',', '.') }}</strong>
            <small>{{ __('reports.overview.for_client', ['client' => (string) $client['name']]) }}</small>
        </article>
        <article>
            <span>{{ __('reports.overview.this_month') }}</span>
            <strong>{{ number_format($monthCount, 0, ',', '.') }}</strong>
            <small>{{ __('reports.overview.active_client_history') }}</small>
        </article>
        <article>
            <span>{{ __('reports.overview.campaigns') }}</span>
            <strong>{{ number_format(count($campaigns), 0, ',', '.') }}</strong>
            <small>{{ __('reports.overview.ready_for_analysis') }}</small>
        </article>
    </section>

    <section class="reports-library">
        <header>
            <div>
                <h2>{{ __('reports.library.title') }}</h2>
                <p>{{ __('reports.library.description') }}</p>
            </div>
        </header>
        @if ($reports === [])
            <div class="reports-empty">
                <span aria-hidden="true">↗</span>
                <h3>{{ __('reports.library.empty_title') }}</h3>
                <p>{{ __('reports.library.empty_description') }}</p>
            </div>
        @else
            <div class="reports-table-wrap">
                <table class="reports-table">
                    <thead>
                        <tr>
                            <th>{{ __('reports.library.report') }}</th>
                            <th>{{ __('reports.library.campaign') }}</th>
                            <th>{{ __('reports.library.period') }}</th>
                            <th>{{ __('reports.library.generated_at') }}</th>
                            <th>{{ __('reports.library.status') }}</th>
                            <th>{{ __('reports.library.actions') }}</th>
                        </tr>
                    </thead>
                    <tbody>
                    @foreach ($reports as $report)
                        <tr>
                            <td data-label="{{ __('reports.library.report') }}">
                                <span class="reports-table-title">
                                    <strong>{{ (string) $report['title'] }}</strong>
                                    <small>#{{ (int) $report['id'] }}</small>
                                </span>
                            </td>
                            <td data-label="{{ __('reports.library.campaign') }}">{{ (string) $report['campaign_name'] }}</td>
                            <td data-label="{{ __('reports.library.period') }}">{{ \App\Domain\Reports\ReportRenderer::date((string) $report['period_start']) }} - {{ \App\Domain\Reports\ReportRenderer::date((string) $report['period_end']) }}</td>
                            <td data-label="{{ __('reports.library.generated_at') }}">{{ \App\Domain\Reports\ReportRenderer::date((string) $report['created_at']) }}</td>
                            <td data-label="{{ __('reports.library.status') }}"><span class="report-list-status is-{{ (string) $report['status'] }}">{{ $reportStatusLabels[(string) $report['status']] ?? __('reports.library.unavailable') }}</span></td>
                            <td data-label="{{ __('reports.library.actions') }}">
                                <div class="report-row-actions">
                                    @if ($report['status'] === 'completed')
                                        <a class="is-primary" href="{{ route('reports.show', ['report' => (int) $report['id']]) }}">{{ __('reports.library.view') }}</a>
                                        <a href="{{ route('reports.pdf', ['report' => (int) $report['id']]) }}">PDF</a>
                                    @else
                                        <span>{{ __('reports.library.unavailable') }}</span>
                                    @endif
                                </div>
                            </td>
                        </tr>
                    @endforeach
                    </tbody>
                </table>
            </div>
        @endif
    </section>
</main>

<dialog class="report-dialog" data-report-dialog{{ $autoOpen ? ' data-auto-open' : '' }}>
    <form method="post" action="{{ route('reports.store') }}" data-report-form>
        <header class="report-dialog-header">
            <p class="dashboard-kicker">{{ __('reports.dialog.new_report') }}</p>
            <h2>{{ __('reports.dialog.title') }}</h2>
            <p>{{ __('reports.dialog.description') }}</p>
            <button class="report-dialog-close" type="button" data-report-dialog-close aria-label="{{ __('common.close') }}">×</button>
        </header>
        <div class="report-dialog-body">
            <div class="report-scope-grid">
                <div class="report-client-context"><span>{{ __('reports.dialog.active_client') }}</span><strong>{{ (string) $client['name'] }}</strong><small>{{ __('reports.dialog.client_context') }}</small></div>
                <label><span>{{ __('reports.dialog.campaign') }}</span><select name="campaign_id" data-report-campaign required><option value="">{{ __('reports.dialog.select_campaign') }}</option>@foreach ($campaigns as $campaign)<option value="{{ $campaign['id'] }}"{{ $campaign['id'] === $campaignPreset ? ' selected' : '' }}>{{ $campaign['name'] }}</option>@endforeach</select><small class="report-field-help">{{ __('reports.dialog.campaign_scope') }}</small></label>
            </div>
            <div class="report-form-grid">
                <label><span>{{ __('reports.dialog.report_name') }} <small>{{ __('common.optional') }}</small></span><input type="text" name="title" maxlength="160" placeholder="{{ __('reports.dialog.name_example') }}"></label>
                <label><span>{{ __('reports.dialog.period') }}</span><select name="period" data-report-period>@foreach ($periods as $period)<option value="{{ $period }}"{{ $period === 'last_30_days' ? ' selected' : '' }}>{{ __('reports.dialog.' . $period) }}</option>@endforeach</select></label>
            </div>
            <div class="report-custom-dates" data-report-custom-dates hidden>
                <label><span>{{ __('reports.dialog.start_date') }}</span><input type="date" name="period_start" max="{{ $today }}"></label>
                <label><span>{{ __('reports.dialog.end_date') }}</span><input type="date" name="period_end" max="{{ $today }}"></label>
            </div>
            <section>
                <div class="report-content-heading">
                    <strong>{{ __('reports.dialog.content') }}</strong>
                    <small><button class="report-link-button" type="button" data-report-sections-toggle>{{ __('reports.dialog.deselect_all') }}</button></small>
                </div>
                <div class="report-section-options">
                    @foreach ($sectionLabels as $value => [$label, $description])
                        <label class="report-section-option">
                            <input type="checkbox" name="sections[]" value="{{ $value }}" checked>
                            <span><strong>{{ $label }}</strong><small>{{ $description }}</small></span>
                        </label>
                    @endforeach
                </div>
            </section>
            <p class="report-dialog-error" data-report-form-error hidden></p>
        </div>
        <input type="hidden" name="action" value="generate">
        @csrf
        <footer class="report-dialog-actions">
            <button class="report-secondary-action" type="button" data-report-dialog-close>{{ __('common.cancel') }}</button>
            <button class="report-primary-action" type="submit" data-report-submit>{{ __('reports.hero.generate') }}</button>
        </footer>
    </form>
</dialog>

    @push('scripts')
        <script src="{{ \App\Support\AssetVersion::scriptUrl('reports.js') }}" defer></script>
    @endpush
</x-layouts.dashboard>
