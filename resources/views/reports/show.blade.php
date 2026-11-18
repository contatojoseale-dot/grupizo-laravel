@php
    $errorMessage = session('error');
@endphp
<x-layouts.dashboard
    :page-title="(string) $report['title']"
    active-page="Relatórios"
    body-class="dashboard-body report-view-page"
    :page-styles="['pages/reports.css']"
>
<main class="report-view-main">
    <nav class="report-screen-toolbar" aria-label="{{ __('reports.view.actions') }}">
        <div><a class="report-back-action" href="{{ route('reports.index') }}"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="m15 18-6-6 6-6"></path></svg>{{ __('reports.view.back') }}</a><small>{{ __('reports.view.faithful_preview') }}</small></div>
        <a class="report-primary-action" href="{{ route('reports.pdf', ['report' => (int) $report['id']]) }}"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M12 3v12m0 0 4-4m-4 4-4-4M5 20h14"></path></svg>{{ __('reports.view.download_pdf') }}</a>
    </nav>
    @if (is_string($errorMessage) && $errorMessage !== '')<div class="alert alert-error" role="alert">{{ $errorMessage }}</div>@endif
    {{-- O ReportRenderer escapa cada valor ao montar o documento. --}}
    <div class="report-preview-shell">{!! $document !!}</div>
</main>
</x-layouts.dashboard>
