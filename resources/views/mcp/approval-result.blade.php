@php
    $resultIcon = match ($result) {
        'approved' => '<path d="m5 12.5 4.5 4.5L19 7.5"/>',
        'denied' => '<path d="M7 7l10 10M17 7 7 17"/>',
        default => '<circle cx="12" cy="12" r="8.5"/><path d="M12 7.5V12l3 2"/>',
    };
    $resultText = match ($result) {
        'approved' => __('settings.mcp.approval_result_approved_' . ($autoExecute ? 'auto' : 'manual'), ['app' => $requesterName]),
        'denied' => __('settings.mcp.approval_result_denied_text', ['app' => $requesterName]),
        default => __('settings.mcp.approval_result_unavailable_text', ['app' => $requesterName]),
    };
    $countdown = $result === 'approved' && $returnUrl !== null ? 5 : 0;
@endphp
<x-layouts.dashboard :page-title="__('settings.mcp.approval_title')" active-page="Configurações" :page-styles="['pages/settings.css', 'pages/settings-mcp.css', 'pages/mcp-approval-result.css']" :body-class="'dashboard-body settings-page mcp-page'">
<main class="settings-main mcp-result-main">
  <section class="mcp-result-card is-{{ $result }}" aria-labelledby="mcp-result-title"@if ($countdown > 0) data-mcp-return="{{ $returnUrl }}" data-mcp-seconds="{{ $countdown }}" data-mcp-countdown-text="{{ __('settings.mcp.approval_result_countdown', ['app' => $requesterName, 'seconds' => '{s}']) }}"@endif>
    <span class="mcp-result-icon" aria-hidden="true"><svg viewBox="0 0 24 24">{!! $resultIcon !!}</svg></span>
    <h1 id="mcp-result-title">{{ __('settings.mcp.approval_result_' . $result . '_title') }}</h1>
    <p class="mcp-result-text">{{ $resultText }}</p>
    @if ($result !== 'unavailable')
    <dl class="mcp-result-details">
      <div><dt>{{ __('settings.mcp.approval_client') }}</dt><dd>{{ (string) $approval['client_name'] }}</dd></div>
      <div><dt>{{ __('settings.mcp.approval_result_operation') }}</dt><dd>{{ $action }}</dd></div>
      <div><dt>{{ __('settings.mcp.approval_resource') }}</dt><dd>{{ $resource }}</dd></div>
    </dl>
    @endif
    @if ($countdown > 0)
    <div class="mcp-result-countdown" role="timer" aria-live="polite"><span data-mcp-countdown-label>{{ __('settings.mcp.approval_result_countdown', ['app' => $requesterName, 'seconds' => (string) $countdown]) }}</span><div class="mcp-result-progress"><i data-mcp-countdown-bar></i></div></div>
    @endif
    <div class="mcp-result-actions">
      @if ($result === 'approved')
        @if ($returnUrl !== null)<a class="mcp-result-primary" href="{{ $returnUrl }}" data-mcp-return-link>{{ __('settings.mcp.approval_result_back', ['app' => $requesterName]) }}</a>@endif
        <a class="mcp-result-secondary" href="{{ route('dashboard') }}" data-mcp-stay>{{ __('settings.mcp.approval_result_stay') }}</a>
      @else
        <a class="mcp-result-primary" href="{{ route('dashboard') }}">{{ __('settings.mcp.approval_result_panel') }}</a>
        @if ($result === 'denied' && $returnUrl !== null)<a class="mcp-result-secondary" href="{{ $returnUrl }}">{{ __('settings.mcp.approval_result_back', ['app' => $requesterName]) }}</a>@endif
      @endif
    </div>
  </section>
</main>
@push('scripts')
    <script src="{{ \App\Support\AssetVersion::scriptUrl('mcp-approval-result.js') }}" defer></script>
@endpush
</x-layouts.dashboard>
