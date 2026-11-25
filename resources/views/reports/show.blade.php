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
        <div><a class="report-back-action" href="{{ route('reports.index') }}"><x-lucide-chevron-left aria-hidden="true" />{{ __('reports.view.back') }}</a><small>{{ __('reports.view.faithful_preview') }}</small></div>
        <a class="report-primary-action" href="{{ route('reports.pdf', ['report' => (int) $report['id']]) }}" download><x-lucide-download aria-hidden="true" />{{ __('reports.view.download_pdf') }}</a>
    </nav>
    @if (is_string($errorMessage) && $errorMessage !== '')<div class="alert alert-error" role="alert">{{ $errorMessage }}</div>@endif
    {{-- O ReportRenderer escapa cada valor ao montar o documento. --}}
    <div class="report-preview-shell">{!! $document !!}</div>
</main>
</x-layouts.dashboard>
