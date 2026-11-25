<section class="graph-executions-view" data-executions-view hidden>
    <header>
        <div><small>{{ __('automations.editor.ui.historico_de_execucoes') }}</small><h2>{{ __('automations.editor.ui.execucoes') }}</h2><p>{{ __('automations.editor.ui.abra_qualquer_execucao_para_auditar_o_input_e_o_output_json_de_ca') }}</p></div>
        <label class="floating-field" data-floating-field data-filled="false"><input class="floating-field__input" type="search" placeholder=" " aria-label="{{ __('automations.editor.ui.buscar_execucao') }}" data-run-search data-floating-field-input><span class="floating-field__label"><svg class="floating-field__icon" viewBox="0 0 24 24" aria-hidden="true"><circle cx="11" cy="11" r="7"></circle><path d="m16 16 5 5"></path></svg><span>{{ __('automations.editor.ui.buscar_execucao') }}</span></span></label>
    </header>
    <div class="graph-run-filters">
        <button type="button" class="is-active" data-run-filter="all">{{ __('automations.editor.ui.todas') }}</button><button type="button" data-run-filter="success">{{ __('automations.editor.ui.sucesso') }}</button><button type="button" data-run-filter="error">{{ __('automations.editor.ui.erro') }}</button><button type="button" data-run-filter="running">{{ __('automations.editor.ui.em_execucao') }}</button><button type="button" data-run-filter="waiting">{{ __('automations.editor.ui.aguardando') }}</button><button type="button" data-run-filter="cancelled">{{ __('automations.editor.ui.canceladas') }}</button><span></span>
        <select data-run-trigger aria-label="{{ __('automations.editor.ui.modo_da_execucao') }}"><option value="all">{{ __('automations.editor.ui.todos_os_modos') }}</option><option value="manual">{{ __('automations.editor.ui.manual') }}</option><option value="production">{{ __('automations.editor.ui.producao') }}</option><option value="node_test">{{ __('automations.editor.ui.teste_de_node') }}</option><option value="webhook_test">{{ __('automations.editor.ui.webhook_de_teste') }}</option><option value="retry">{{ __('automations.editor.ui.reexecucao') }}</option></select><select data-run-period aria-label="{{ __('automations.editor.ui.periodo') }}"><option value="all">{{ __('automations.editor.ui.todo_o_periodo') }}</option><option value="today">{{ __('automations.editor.ui.hoje') }}</option><option value="7">{{ __('automations.editor.ui.x_7_dias') }}</option><option value="30">{{ __('automations.editor.ui.x_30_dias') }}</option></select>
    </div>
    @if ($executions === [])
        <div class="graph-runs-empty">{{ __('automations.editor.ui.nenhuma_execucao_registrada_nesta_automacao') }}</div>
    @else
        <div class="graph-run-table" data-run-list>
            @foreach ($executions as $execution)
            @php
                $storageStatus = (string) $execution['status'];
                $status = $executionStore->canonicalStatus($storageStatus);
                $startedValue = (string) ($execution['started_at'] ?: $execution['created_at']);
                $startedDate = (new DateTimeImmutable($startedValue, new DateTimeZone('UTC')))->setTimezone(new DateTimeZone('America/Sao_Paulo'));
                $started = $startedDate->getTimestamp();
                $finished = $execution['finished_at'] ? strtotime((string) $execution['finished_at']) : null;
                $durationMs = $execution['duration_ms'] ?? null;
                $duration = is_numeric($durationMs) ? ((int) $durationMs / 1000) : ($finished && $started ? max(0, $finished - $started) : null);
                $executionMode = (string) ($execution['execution_mode'] ?? (str_starts_with((string) $execution['trigger_type'], 'manual') ? 'manual' : 'production'));
                $modeLabel = match ($executionMode) {
                    'manual' => __('automations.editor.execution.manual_test'), 'node_test' => __('automations.editor.execution.node_test'), 'webhook_test' => __('automations.editor.execution.webhook_test'), 'retry' => __('automations.editor.execution.retry'), default => __('automations.editor.execution.production')
                };
                $triggerLabel = match ((string) $execution['trigger_type']) {
                    'manual', 'manual.node' => __('automations.editor.execution.manual_trigger'), 'webhook.received' => __('automations.editor.execution.webhook'), 'schedule' => __('automations.editor.execution.schedule'), 'whatsapp.message.received' => __('automations.editor.execution.message_received'), 'community.member.joined' => __('automations.editor.execution.member_joined'), 'community.member.left' => __('automations.editor.execution.member_left'), default => (string) $execution['trigger_type']
                }; @endphp
                <article data-run-status="{{ $status }}" data-run-trigger="{{ $executionMode }}" data-run-timestamp="{{ (int) $started }}" data-run-search-text="#{{ (int) $execution['id'] }} {{ strtolower($modeLabel . ' ' . $triggerLabel . ' ' . (string) ($execution['error_summary'] ?? '')) }}">
                    <span class="graph-run-indicator is-{{ $status }}">{{ match ($status) {
                        'success' => '✓', 'error' => '×', 'waiting' => '⏸', 'running' => '↻', 'cancelled' => '–', default => '·'
                    } }}</span>
                    <strong>{{ (string) ($execution['public_id'] ?: '#' . (int) $execution['id']) }}</strong>
                    <span>{{ match ($status) {
                        'queued' => __('automations.status.queued'), 'running' => __('automations.editor.execution.running'), 'waiting' => __('automations.editor.execution.waiting'), 'success' => __('automations.editor.execution.success'), 'error' => __('automations.editor.execution.error'), 'cancelled' => __('automations.status.cancelled'), default => $status
                    } }}</span>
                    <time>{{ $startedDate->format('d/m/Y H:i:s') }}</time>
                    <span>{{ $duration === null ? '—' : ($duration < 1 ? number_format($duration * 1000, 0, ',', '.') . ' ms' : number_format($duration, 2, ',', '.') . ' s') }}</span>
                    <span>{{ trans_choice('automations.editor.execution.node_count', (int) $execution['node_execution_count']) }}</span>
                    <p>{{ (string) ($execution['error_summary'] ?: $modeLabel . ' · ' . $triggerLabel) }}{{ $execution['retry_of_execution_id'] ? __('automations.editor.execution.origin', ['id' => (int) $execution['retry_of_execution_id']]) : '' }}</p>
                    <div class="graph-run-actions">
                        <button type="button" data-run-open data-execution-id="{{ (int) $execution['id'] }}">{{ __('automations.editor.ui.abrir_execucao') }}</button>
                        @if (in_array($status, ['queued', 'running', 'waiting'], true))<form method="post"><input type="hidden" name="action" value="cancel_execution"><input type="hidden" name="automation_id" value="{{ (int) $automationId }}"><input type="hidden" name="execution_id" value="{{ (int) $execution['id'] }}">@csrf<button type="submit" class="is-cancel">{{ __('common.cancel') }}</button></form>@endif
                    </div>
                </article>
            @endforeach
        </div>
    @endif
</section>
