<x-layouts.dashboard :page-title="__('settings.mcp.approval_title')" active-page="Configurações" :page-styles="['pages/settings.css', 'pages/settings-mcp.css', 'pages/mcp-approval-result.css']" :body-class="'dashboard-body settings-page mcp-page'">
<main class="settings-main">
  <x-settings-nav section="mcp" />
  <section class="settings-content mcp-content">
    <header class="settings-hero mcp-hero"><h1>{{ __('settings.mcp.approval_title') }}</h1><p>{{ __('settings.mcp.approval_description') }}</p></header>
    @if (is_string(session('mcp_approval_success')))<p role="status" class="mcp-notice is-success">{{ session('mcp_approval_success') }}</p>@endif
    @if (is_string(session('mcp_approval_error')))<p role="alert" class="mcp-notice is-error">{{ session('mcp_approval_error') }}</p>@endif
    <section class="settings-card mcp-card mcp-approval-card" aria-labelledby="mcp-approval-app">
      <div class="mcp-card-heading"><div><h2 id="mcp-approval-app">{{ (string) $approval['application_name'] }}</h2><p>{{ __('settings.mcp.approval_app_request') }}</p></div></div>
      <dl class="mcp-details">
        <div><dt>{{ __('settings.mcp.client_id') }}</dt><dd>{{ (string) $approval['oauth_client_id'] }}</dd></div>
        <div><dt>{{ __('settings.mcp.approval_client') }}</dt><dd>{{ (string) $approval['client_name'] }}</dd></div>
        <div><dt>{{ __('settings.mcp.approval_action') }}</dt><dd>{{ $action }}</dd></div>
        <div><dt>{{ __('settings.mcp.approval_resource') }}</dt><dd>{{ $resource }}</dd></div>
        @if ($currentState !== null)<div><dt>{{ __('settings.mcp.approval_current_state') }}</dt><dd>{{ $currentState }}</dd></div>@endif
        @if ($newState !== null)<div><dt>{{ __('settings.mcp.approval_requested_state') }}</dt><dd>{{ $newState }}</dd></div>@endif
        @foreach ($permissionChanges as $change)<div><dt>{{ $change['label'] }}</dt><dd>{{ __('settings.mcp.approval_current_state') . ': ' . $change['before'] . ' → ' . __('settings.mcp.approval_requested_state') . ': ' . $change['after'] }}</dd></div>@endforeach
        @if ($newMessage !== null)<div><dt>{{ __('settings.mcp.approval_new_message') }}</dt><dd style="white-space:pre-wrap;overflow-wrap:anywhere">{{ $newMessage }}</dd></div>@endif
        @if ($destinations !== [])<div><dt>{{ __('settings.mcp.approval_destinations') }}</dt><dd style="overflow-wrap:anywhere">{{ implode(' · ', $destinations) }}</dd></div>@endif
        @if ($pollQuestion !== null)<div><dt>{{ __('settings.mcp.approval_poll_question') }}</dt><dd style="overflow-wrap:anywhere">{{ $pollQuestion }}</dd></div>@endif
        @if ($pollOptions !== [])<div><dt>{{ __('settings.mcp.approval_poll_options') }}</dt><dd style="overflow-wrap:anywhere">{{ implode(' · ', $pollOptions) }}</dd></div>@endif
        <div><dt>{{ __('settings.mcp.approval_expires') }}</dt><dd>{{ \App\Support\LocaleFormat::dateTime((int) $approval['expires_at_epoch']) }}</dd></div>
      </dl>
      @if ($pending)
        @if ($autoExecute)<p class="mcp-helper">{{ __('settings.mcp.approval_auto_help') }}</p>@endif
        <p class="mcp-helper">{{ __('settings.mcp.approval_warning') }}</p>
        <form method="post" action="{{ route('mcp.approval.update', ['id' => $approvalId]) }}" class="mcp-actions">
          @csrf
          <button data-busy-label="{{ __('common.feedback.actions.rejecting') }}" type="submit" name="decision" value="deny" class="settings-secondary">{{ __('settings.mcp.approval_reject') }}</button>
          <button type="submit" name="decision" value="approve" class="settings-primary">{{ __('settings.mcp.' . ($autoSchedule ? 'approval_schedule' : ($autoExecute ? 'approval_execute' : 'approval_confirm'))) }}</button>
        </form>
      @elseif ($autoExecute && in_array($approval['status'], ['approved','consumed'], true))
        <p role="status" class="mcp-notice">{{ __('settings.mcp.approval_execution_' . $execution['execution_status']) }}</p>
        @if (is_string($execution['error_message']) && $execution['error_message'] !== '')<p class="mcp-helper">{{ $execution['error_message'] }}</p>@endif
        <a class="settings-secondary" href="{{ route('mcp.approval', ['id' => $approvalId]) }}">{{ __('settings.mcp.approval_refresh') }}</a>
      @else<p role="status" class="mcp-notice">{{ __('settings.mcp.approval_unavailable') }}</p>@endif
    </section>
  </section>
</main>
</x-layouts.dashboard>
