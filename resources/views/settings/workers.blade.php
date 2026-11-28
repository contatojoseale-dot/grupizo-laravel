@php
    $i18n = static fn (string $key): string => __('installation.' . $key);
@endphp
<x-layouts.dashboard
    :page-title="$i18n('workers_title')"
    active-page="Configurações"
    body-class="dashboard-body settings-page"
    :body-attributes="['data-mcp-copy-success' => $i18n('workers_copied'), 'data-mcp-copy-error' => $i18n('workers_copy_error')]"
    :page-styles="['pages/settings.css', 'pages/settings-mcp.css', 'pages/settings-workers.css']"
>
<main class="settings-main">
<x-settings-nav section="workers" />
<section class="settings-content">
<header class="settings-hero">
    <h1>{{ $i18n('workers_title') }}</h1>
    <p>{{ $i18n('workers_description') }}</p>
</header>
@if (is_string($settingsError) && $settingsError !== '')
    <p class="settings-alert is-error" role="alert">{{ $settingsError }}</p>
@endif
@if (is_string($settingsSuccess) && $settingsSuccess !== '')
    <p class="settings-alert is-success" role="status">{{ $settingsSuccess }}</p>
@endif

<div class="workers-summary">
  <div class="workers-summary-mode{{ $hasPaired ? ' is-on' : '' }}"><span aria-hidden="true"></span>{{ $i18n($hasPaired ? 'workers_mode_worker' : 'workers_mode_direct') }}</div>
  <dl>
    <div><dt>{{ $i18n('workers_summary_online') }}</dt><dd data-summary="online">{{ $onlineCount }}/{{ $pairedCount }}</dd></div>
    <div><dt>{{ $i18n('workers_summary_numbers') }}</dt><dd data-summary="numbers">{{ $numbersOnWorkers }}/{{ count($whatsappNumbers) }}</dd></div>
    <div><dt>{{ $i18n('workers_queue') }}</dt><dd data-summary="queue">{{ (int) ($queue['queued'] + $queue['claimed']) }}</dd></div>
  </dl>
</div>

@if ($command !== null)
<section class="settings-card">
  <header class="settings-card-heading">
    <div>
      <h2>{{ $i18n('workers_command_title') }}</h2>
      <p>{{ $i18n('workers_command_help') }}</p>
    </div>
  </header>
  <div class="mcp-address" data-mcp-url="{{ $command }}"><code>{{ $command }}</code><button type="button" data-mcp-copy>{{ $i18n('workers_copy') }}</button></div>
</section>
@endif

<section
  class="settings-card workers-card"
  data-workers-status-url="{{ route('settings.workers.status') }}"
  data-label-online="{{ $i18n('workers_online') }}"
  data-label-offline="{{ $i18n('workers_offline') }}"
  data-label-pending="{{ $i18n('workers_pending') }}"
  data-label-seen="{{ $i18n('workers_seen_ago') }}"
  data-label-cores="{{ $i18n('workers_cores') }}"
  data-label-of="{{ $i18n('workers_of') }}"
  data-label-per-second="{{ $i18n('workers_per_second') }}"
  data-label-last-minute="{{ $i18n('workers_last_minute') }}"
  data-label-numbers="{{ $i18n('workers_numbers_connections') }}"
  data-label-sync-failed="{{ $i18n('workers_sync_failed') }}"
>
  <header class="settings-card-heading">
    <div>
      <h2>{{ $i18n('workers_list') }}</h2>
      <p>{{ $i18n('workers_list_help') }}</p>
    </div>
    <label class="workers-switch"><input type="checkbox" data-workers-auto-refresh checked><span aria-hidden="true"></span>{{ $i18n('workers_auto_refresh') }}</label>
  </header>
  <p class="gz-sync workers-sync" data-workers-sync data-state="error" role="status" aria-live="polite" hidden></p>
  <form method="post" action="{{ route('settings.workers.update') }}" class="workers-add">
    @csrf
    <input type="hidden" name="action" value="create">
    <label><span>{{ $i18n('workers_name') }}</span><input name="name" maxlength="80" placeholder="{{ $i18n('workers_name_placeholder') }}"></label>
    <button data-busy-label="{{ __('common.feedback.actions.generating') }}" type="submit" class="settings-primary">{{ $i18n('workers_generate') }}</button>
  </form>
  @if ($workers === [])
    <p class="workers-empty">{{ $i18n('workers_none') }}</p>
  @endif
  <div class="workers-grid">
    @foreach ($workers as $worker)
      @php
          $m = $worker['metrics'];
          $u = $worker['usage'];
      @endphp
    <article class="worker-node is-{{ $worker['state'] }}{{ $worker['busy'] ? ' is-busy' : '' }}" data-worker-id="{{ (int) $worker['id'] }}">
      <header>
        <div>
          <h3>{{ $worker['name'] }}</h3>
          <p><span data-worker-version>{{ $worker['version'] ?: '—' }}</span> · <span data-worker-seen data-seen-at="{{ (string) ($worker['last_seen'] ?? '') }}"></span></p>
        </div>
        <span class="worker-state" data-worker-state>{{ $i18n('workers_' . $worker['state']) }}</span>
      </header>
      <p class="worker-note" data-worker-pairing-help{{ $worker['state'] !== 'pending' ? ' hidden' : '' }}>{{ $i18n('workers_pending_help') }}</p>
      <div class="worker-paired" data-worker-paired{{ $worker['state'] === 'pending' ? ' hidden' : '' }}>
      <div class="worker-meters">
        @foreach (['cpu' => 'workers_metric_cpu', 'memory' => 'workers_metric_memory', 'disk' => 'workers_metric_disk'] as $key => $label)
          @php
              $detail = match ($key) {
                  'cpu' => isset($m['cpu_count']) ? $m['cpu_count'] . ' ' . $i18n('workers_cores') : '',
                  'memory' => isset($m['mem_total']) ? \App\Support\HumanBytes::format($m['mem_used'] ?? null) . ' ' . $i18n('workers_of') . ' ' . \App\Support\HumanBytes::format($m['mem_total']) : '',
                  default => isset($m['disk_total']) ? \App\Support\HumanBytes::format($m['disk_used'] ?? null) . ' ' . $i18n('workers_of') . ' ' . \App\Support\HumanBytes::format($m['disk_total']) : '',
              };
          @endphp
        <div class="worker-meter" data-meter="{{ $key }}" data-percent="{{ $u[$key] === null ? '' : (string) $u[$key] }}">
          <div><span>{{ $i18n($label) }}</span><strong data-meter-value>{{ $u[$key] === null ? '—' : \App\Support\LocaleFormat::percent((float) $u[$key]) }}</strong></div>
          <div class="worker-bar"><i data-meter-bar></i></div>
          <small data-meter-detail>{{ $detail }}</small>
        </div>
        @endforeach
      </div>
      <dl class="worker-stats">
        <div><dt>{{ $i18n('workers_metric_network') }}</dt><dd data-stat="network">↓ {{ \App\Support\HumanBytes::format($m['net_rx_bps'] ?? null) }}/s · ↑ {{ \App\Support\HumanBytes::format($m['net_tx_bps'] ?? null) }}/s</dd></div>
        <div><dt>{{ $i18n('workers_metric_executions') }}</dt><dd data-stat="executions">{{ \App\Support\LocaleFormat::number(((int) ($m['jobs_last_minute'] ?? 0)) / 60, 2) }} {{ $i18n('workers_per_second') }} · {{ \App\Support\LocaleFormat::number((int) ($m['jobs_last_minute'] ?? 0)) }} {{ $i18n('workers_last_minute') }}</dd></div>
        <div><dt>{{ $i18n('workers_metric_whatsapp') }}</dt><dd data-stat="whatsapp">{{ strtr($i18n('workers_numbers_connections'), [':numbers' => (string) $worker['whatsapp']['numbers'], ':streams' => (string) $worker['whatsapp']['streams']]) }}</dd></div>
      </dl>
      <p class="worker-note is-warning" data-worker-busy{{ $worker['busy'] ? '' : ' hidden' }}>{{ $i18n('workers_busy') }}</p>
      <p class="worker-note" data-worker-no-metrics{{ $m !== [] ? ' hidden' : '' }}>{{ $i18n('workers_no_metrics') }}</p>
      @if ($worker['outdated'])
        <div class="worker-note">{{ $i18n('workers_update_hint') }}<div class="mcp-address" data-mcp-url="{{ $updateCommand }}"><code>{{ $updateCommand }}</code><button type="button" data-mcp-copy>{{ $i18n('workers_copy') }}</button></div></div>
      @endif
      </div>
      <footer>
        <form method="post" action="{{ route('settings.workers.update') }}" data-confirm="{{ strtr($i18n('workers_revoke_confirm'), [':name' => $worker['name']]) }}">
          @csrf
          <input type="hidden" name="action" value="revoke">
          <input type="hidden" name="worker_id" value="{{ (int) $worker['id'] }}">
          <button data-busy-label="{{ __('common.feedback.actions.revoking') }}" type="submit" class="worker-revoke">{{ $i18n('workers_revoke') }}</button>
        </form>
      </footer>
    </article>
    @endforeach
  </div>
</section>

<section class="settings-card">
  <header class="settings-card-heading">
    <div>
      <h2>{{ $i18n('workers_whatsapp_title') }}</h2>
      <p>{{ $i18n('workers_whatsapp_help') }}</p>
    </div>
  </header>
  @if ($tunnels === null)
    <p class="worker-note is-warning workers-pad">{{ $i18n('workers_whatsapp_unavailable') }}</p>
  @elseif ($tunnelWorkers === [])
    <p class="workers-empty">{{ $i18n('workers_whatsapp_none') }}</p>
  @else
  <ul class="workers-numbers">
    @foreach ($whatsappNumbers as $number)
      @php
          $connectionId = rtrim((string) $number['connection_id']);
          $assigned = isset($assignments[$connectionId]) ? (int) $assignments[$connectionId] : null;
          $assignedWorker = null;
          foreach ($tunnelWorkers as $tunnelWorker) {
              if ((int) ($tunnelWorker['id'] ?? 0) === $assigned) {
                  $assignedWorker = $tunnelWorker;
              }
          }
          $label = (string) ($number['display_name'] ?: $number['phone_number']);
          $route = $assignedWorker === null
              ? $i18n('workers_whatsapp_direct')
              : strtr($i18n('workers_via'), [':name' => (string) ($assignedWorker['name'] ?? '')]) . ' · ' . $i18n(!empty($assignedWorker['online']) ? 'workers_online' : 'workers_offline');
      @endphp
    <li>
      <span class="workers-number-avatar" aria-hidden="true">{{ mb_strtoupper(mb_substr($label, 0, 1)) }}</span>
      <div><strong>{{ $label }}</strong><small>{{ (string) ($number['phone_number'] ?? '') }}</small></div>
      <span class="workers-route{{ $assignedWorker === null ? '' : (!empty($assignedWorker['online']) ? ' is-worker' : ' is-offline') }}">{{ $route }}</span>
      <form method="post" action="{{ route('settings.workers.update') }}">
        @csrf
        <input type="hidden" name="action" value="assign_whatsapp">
        <input type="hidden" name="connection_id" value="{{ $connectionId }}">
        <select name="worker_id" aria-label="{{ $i18n('workers_whatsapp_move') }}">@foreach ($tunnelWorkers as $tunnelWorker)<option value="{{ (int) ($tunnelWorker['id'] ?? 0) }}"{{ (int) ($tunnelWorker['id'] ?? 0) === $assigned ? ' selected' : '' }}>{{ (string) ($tunnelWorker['name'] ?? '') }}</option>@endforeach</select>
        <button data-busy-label="{{ __('common.feedback.actions.moving') }}" type="submit" class="settings-secondary">{{ $i18n('workers_whatsapp_move') }}</button>
      </form>
    </li>
    @endforeach
  </ul>
  @endif
</section>

<form method="post" action="{{ route('settings.workers.update') }}" class="settings-card workers-fallback">
  @csrf
  <input type="hidden" name="action" value="fallback">
  <input type="hidden" name="allow_direct_fallback" value="false">
  <label class="workers-fallback-row">
    <div><strong>{{ $i18n('workers_fallback_title') }}</strong><span>{{ $i18n('workers_fallback') }}</span><small>{{ $i18n('workers_fallback_help') }}</small></div>
    <span class="workers-switch is-large"><input type="checkbox" name="allow_direct_fallback" value="true"{{ $fallback ? ' checked' : '' }}><span aria-hidden="true"></span></span>
  </label>
  <footer><button data-busy-label="{{ __('common.feedback.actions.saving') }}" type="submit" class="settings-secondary">{{ $i18n('workers_fallback_save') }}</button></footer>
</form>
</section>
</main>

    @push('scripts')
        <script src="{{ \App\Support\AssetVersion::scriptUrl('settings-mcp.js') }}" defer></script>
        <script src="{{ \App\Support\AssetVersion::scriptUrl('settings-workers.js') }}" defer></script>
    @endpush
</x-layouts.dashboard>
