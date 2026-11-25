@php
    $automationsTranslationKeys = ['automations.js_fallback.automation', 'automations.js_fallback.folder', 'automations.js_fallback.workflow'];
    $paginationUrl = static function (int $targetPage) use ($queryParameters): string {
        $parameters = $queryParameters;
        unset($parameters['page']);
        if ($targetPage > 1) {
            $parameters['page'] = $targetPage;
        }

        return route('automations.index', $parameters);
    };
    $successMessage = session('success');
    $errorMessage = session('error');
@endphp
<x-layouts.dashboard :page-title="__('automations.title')" active-page="Automações" :page-styles="['pages/automations.css', 'pages/automations-overview.css']" :page-translation-keys="$automationsTranslationKeys" :body-class="'dashboard-body automation-page'">
<main class="automations-main">
    <header class="automations-hero">
        <div>
            <p class="dashboard-kicker">{{ __('automations.hero.workspace', ['client' => (string) $activeClient['name']]) }}</p>
            <h1>{{ __('automations.ui.visao_geral') }}</h1>
            <p>{{ __('automations.ui.crie_organize_e_acompanhe_as_automacoes_deste_cliente_em_um_so_lugar') }}</p>
        </div>
        <div class="automations-hero-actions">
            <button class="automation-folder-top-button" type="button" data-folder-create-open><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M4 6h5l2 2h9v10H4zM12 13h5M14.5 10.5v5"></path></svg> {{ __('automations.ui.nova_pasta') }}</button>
            <button class="automation-new-button" type="button" data-automation-create-open><span aria-hidden="true">+</span> {{ __('automations.ui.nova_automacao') }}</button>
        </div>
    </header>

    @if (is_string($successMessage) && $successMessage !== '')<div class="alert alert-success" role="status"><span aria-hidden="true">✓</span>{{ $successMessage }}</div>@endif
    @if (is_string($errorMessage) && $errorMessage !== '')<div class="alert alert-error" role="alert">{{ $errorMessage }}</div>@endif
    @foreach ($errors->get('action') as $error)<div class="alert alert-error" role="alert">{{ $error }}</div>@endforeach

    <section class="automation-summary" aria-label="{{ __('automations.access.summary') }}">
        <article><span>{{ __('automations.ui.execucoes_feitas') }}</span><strong>{{ number_format($summary['executions'], 0, ',', '.') }}</strong><small>{{ __('automations.ui.mes_atual') }}</small></article>
        <article><span>{{ __('automations.ui.execucoes_com_falha') }}</span><strong>{{ number_format($summary['failed_executions'], 0, ',', '.') }}</strong><small>{{ __('automations.ui.mes_atual') }}</small></article>
        <article><span>{{ __('automations.ui.taxa_de_falha') }}</span><strong>{{ number_format((float) $summary['failure_rate'], 1, ',', '.') }}%</strong><small>{{ (int) $summary['executions'] > 0 ? __('automations.summary.failure_executions') : __('automations.summary.no_executions') }}</small></article>
        <article><span>{{ __('automations.ui.tempo_medio') }}</span><strong>{{ $averageDuration }}</strong><small>{{ __('automations.ui.por_execucao_concluida') }}</small></article>
        <article class="automation-usage-card">
            <div class="automation-usage-heading"><span>{{ __('installation.access') }}</span><strong>{{ number_format($summary['used'], 0, ',', '.') }}</strong></div>
            <small>{{ __('installation.unlimited') }}</small>
        </article>
    </section>

    <section class="automation-library">
        @php $allFolderQuery = $queryParameters;
unset($allFolderQuery['folder'], $allFolderQuery['page']); @endphp
        <header class="automation-library-heading">
            <div>
                <h2>{{ $activeFolderName === null ? (__('automations.title')) : ($activeFolderName) }}</h2>
                <p>{{ trans_choice('automations.library.found', $automationTotal, ['count' => number_format($automationTotal, 0, ',', '.')]) . ' · ' . trans_choice('automations.library.active_total', (int) $summary['active'], ['count' => number_format($summary['active'], 0, ',', '.')]) }}</p>
            </div>
            @if ($folderFilter !== null)<a class="automation-folder-back" href="{{ route('automations.index', $allFolderQuery) }}"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="m14 6-6 6 6 6"></path></svg><span>{{ __('automations.ui.voltar_para_todos_os_workflows') }}</span></a>@endif
        </header>
        <div class="automation-library-content">
            <form class="automation-toolbar" method="get" role="search">
                @if ($folderFilter === 0)<input type="hidden" name="folder" value="none">@elseif (is_int($folderFilter))<input type="hidden" name="folder" value="{{ $folderFilter }}">@endif
                <label class="floating-field" data-floating-field data-filled="{{ $search !== '' ? 'true' : 'false' }}"><input class="floating-field__input" type="search" name="q" value="{{ $search }}" placeholder=" " aria-label="{{ __('automations.access.search') }}" data-floating-field-input><span class="floating-field__label"><svg class="floating-field__icon" viewBox="0 0 24 24" aria-hidden="true"><circle cx="11" cy="11" r="7"></circle><path d="m16 16 5 5"></path></svg><span>{{ __('automations.access.search') }}</span></span></label>
                <select name="status" aria-label="{{ __('automations.access.status_filter') }}"><option value="">{{ __('automations.ui.todos_os_status') }}</option><option value="active"{{ $status === 'active' ? ' selected' : '' }}>{{ __('automations.ui.ativo') }}</option><option value="inactive"{{ $status === 'inactive' ? ' selected' : '' }}>{{ __('automations.ui.inativo') }}</option><option value="draft"{{ $status === 'draft' ? ' selected' : '' }}>{{ __('automations.ui.rascunho') }}</option><option value="error"{{ $status === 'error' ? ' selected' : '' }}>{{ __('automations.ui.com_atencao') }}</option></select>
                <select name="sort" aria-label="{{ __('automations.access.sort') }}"><option value="updated"{{ $sort === 'updated' ? ' selected' : '' }}>{{ __('automations.ui.atualizadas_recentemente') }}</option><option value="name"{{ $sort === 'name' ? ' selected' : '' }}>{{ __('automations.ui.nome_a_z') }}</option><option value="executions"{{ $sort === 'executions' ? ' selected' : '' }}>{{ __('automations.ui.mais_executadas') }}</option><option value="created"{{ $sort === 'created' ? ' selected' : '' }}>{{ __('automations.ui.mais_novas') }}</option></select>
                <button type="submit">{{ __('automations.ui.aplicar') }}</button>
                @if ($search !== '' || $status !== '' || $sort !== 'updated')@php $clearQuery = [];
                    if ($folderFilter === 0) {
                        $clearQuery['folder'] = 'none';
                    } elseif (is_int($folderFilter)) {
                        $clearQuery['folder'] = $folderFilter;
                    } @endphp<a href="{{ route('automations.index', $clearQuery) }}">{{ __('automations.ui.limpar') }}</a>@endif
            </form>

            <div class="automation-inline-list" aria-label="{{ __('automations.access.folders') }}" data-automation-total="{{ $automationTotal }}" data-automation-page="{{ $currentPage }}" data-automation-pages="{{ $totalPages }}">
                @if ($folderFilter === null && $folders !== [])<p class="automation-list-label">{{ __('automations.ui.pastas') }} <small>{{ __('automations.ui.arraste_um_workflow_e_solte_sobre_uma_pasta') }}</small></p>@endif
                @if ($folderFilter === null)
                @foreach ($folders as $folder)
                    @php $folderQuery = $allFolderQuery;
                    $folderQuery['folder'] = (string) (int) $folder['id']; @endphp
                    <article class="automation-folder-entry" data-folder-drop data-folder-id="{{ (int) $folder['id'] }}">
                        <a href="{{ route('automations.index', $folderQuery) }}"><span class="automation-folder-icon" aria-hidden="true"><svg viewBox="0 0 24 24"><path d="M4 6h5l2 2h9v10H4z"></path></svg></span><span><strong>{{ (string) $folder['name'] }}</strong><small>{{ number_format((int) $folder['automation_count'], 0, ',', '.') }} {{ trans_choice('automations.folder.workflows', (int) $folder['automation_count']) }} {{ __('automations.folder.created_at', ['date' => date('d/m/Y', strtotime((string) $folder['created_at']))]) }}</small></span></a>
                        <div class="automation-folder-actions"><button class="automation-folder-more" type="button" aria-label="{{ __('automations.folder.options', ['name' => (string) $folder['name']]) }}" data-automation-menu-button>⋯</button><div class="automation-menu automation-folder-menu" hidden><button type="button" data-folder-rename data-folder-id="{{ (int) $folder['id'] }}" data-folder-name="{{ (string) $folder['name'] }}">{{ __('automations.ui.renomear') }}</button><button class="is-danger" type="button" data-folder-delete data-folder-id="{{ (int) $folder['id'] }}" data-folder-name="{{ (string) $folder['name'] }}">{{ __('automations.ui.remover_pasta') }}</button></div></div>
                    </article>
                @endforeach
                @endif

                <p class="automation-list-label automation-workflows-label">{{ __('automations.ui.workflows') }} <small>{{ $automationTotal === 0 ? trans_choice('automations.library.items', 0) : __('automations.library.showing', ['first' => number_format($firstAutomation, 0, ',', '.'), 'last' => number_format($lastAutomation, 0, ',', '.'), 'total' => number_format($automationTotal, 0, ',', '.')]) }}</small></p>
                @if ($automations === [])
                <div class="automation-empty"><h2>{{ __('automations.ui.nenhuma_automacao_aqui') }}</h2><p>{{ $search !== '' || $status !== '' ? (__('automations.library.empty_filtered')) : (__('automations.library.empty_folder')) }}</p><button type="button" data-automation-create-open>{{ __('automations.ui.criar_automacao') }}</button></div>
                @else
                <div class="automation-list">
            @foreach ($automations as $automation)
            @php
                $card = $automation['card'];
                $storedStatus = (string) $automation['status'];
                $currentStatus = $card['status'];
                $statusLabel = match ($currentStatus) {
                    'active' => __('automations.status.active'), 'inactive' => __('automations.status.inactive'), 'error' => __('automations.status.attention'), default => __('automations.status.draft')
                };
                $lastLabel = match ((string) ($automation['last_execution_status'] ?? '')) {
                    'queued' => __('automations.status.queued'), 'running' => __('automations.status.running'), 'waiting' => __('automations.status.waiting'), 'succeeded' => __('automations.status.succeeded'), 'failed' => __('automations.status.failed'), 'cancelled' => __('automations.status.cancelled'), 'blocked_quota' => __('automations.status.quota'), default => __('automations.status.never')
                };
            @endphp
            <article class="automation-card" draggable="true" data-automation-drag data-automation-id="{{ (int) $automation['id'] }}" data-automation-name="{{ (string) $automation['name'] }}">
                <a class="automation-card-main" href="{{ route('automations.show', ['automation' => (int) $automation['id']]) }}">
                    <span class="automation-card-title"><span class="automation-status is-{{ $currentStatus }}"><i></i>{{ $statusLabel }}</span><strong>{{ (string) $automation['name'] }}</strong><small>{{ (string) ($automation['description'] ?: __('automations.library.no_description')) }}</small><em>{{ $automation['folder_name'] ? ((string) $automation['folder_name']) . ' · ' : '' }}{{ __('automations.library.updated_at', ['date' => date('d/m/Y', strtotime((string) $automation['updated_at']))]) }}</em></span>
                    <span class="automation-card-facts"><span><small>{{ __('automations.ui.gatilho') }}</small><strong>{{ (string) $card['trigger_label'] }}</strong></span><span><small>{{ __('automations.ui.etapas') }}</small><strong>{{ $card['node_count'] }}</strong></span><span><small>{{ __('automations.ui.ultima_execucao') }}</small><strong>{{ $lastLabel }}</strong></span><span><small>{{ __('automations.ui.execucoes') }}</small><strong>{{ number_format((int) $automation['execution_count'], 0, ',', '.') }}</strong></span></span>
                </a>
                <div class="automation-card-actions">
                    @if (!$card['invalid'] && (string) $automation['trigger_type'] === 'manual' && $currentStatus === 'active')<form class="automation-run-slot" method="post"><input type="hidden" name="action" value="execute"><input type="hidden" name="automation_id" value="{{ (int) $automation['id'] }}"><input type="hidden" name="return_to" value="{{ $returnUrl }}">@csrf<button class="is-run" type="submit" title="{{ __('automations.access.run_now') }}"><svg viewBox="0 0 24 24"><path d="m8 5 11 7-11 7z"></path></svg><span>{{ __('automations.ui.executar') }}</span></button></form>@else<span class="automation-run-slot automation-run-placeholder" aria-hidden="true"></span>@endif
                    <form method="post"><input type="hidden" name="action" value="toggle"><input type="hidden" name="automation_id" value="{{ (int) $automation['id'] }}"><input type="hidden" name="return_to" value="{{ $returnUrl }}"><input type="hidden" name="active" value="{{ $storedStatus === 'active' ? '0' : '1' }}">@csrf<button class="automation-list-toggle{{ $storedStatus === 'active' ? ' is-active' : '' }}" type="submit"{!! $card['invalid'] || $storedStatus === 'draft' ? ' disabled title="' . e(__('automations.status.review_before_active')) . '"' : '' !!}><i aria-hidden="true"></i><span>{{ $card['invalid'] ? __('automations.status.review') : ($storedStatus === 'active' ? __('automations.status.active') : __('automations.status.inactive')) }}</span></button></form>
                    <a href="{{ route('automations.show', ['automation' => (int) $automation['id']]) }}">{{ __('common.edit') }}</a>
                    <button class="automation-more" type="button" aria-label="{{ __('automations.access.more_options') }}" aria-haspopup="menu" data-automation-menu-button>⋯</button>
                    <div class="automation-menu" role="menu" hidden><button type="button" role="menuitem" data-automation-move-open data-automation-id="{{ (int) $automation['id'] }}" data-automation-name="{{ (string) $automation['name'] }}" data-folder-id="{{ (int) ($automation['folder_id'] ?? 0) }}">{{ $automation['folder_id'] ? (__('automations.folder.move_other')) : (__('automations.folder.move_to')) }}</button>@if ($automation['folder_id'])<form method="post"><input type="hidden" name="action" value="move"><input type="hidden" name="automation_id" value="{{ (int) $automation['id'] }}"><input type="hidden" name="folder_id" value=""><input type="hidden" name="return_to" value="{{ $returnUrl }}">@csrf<button type="submit" role="menuitem">{{ __('automations.ui.remover_da_pasta') }}</button></form>@endif<form method="post"><input type="hidden" name="action" value="duplicate"><input type="hidden" name="automation_id" value="{{ (int) $automation['id'] }}"><input type="hidden" name="return_to" value="{{ $returnUrl }}">@csrf<button type="submit" role="menuitem">{{ __('automations.ui.duplicar') }}</button></form><button class="is-danger" type="button" role="menuitem" data-automation-delete data-automation-id="{{ (int) $automation['id'] }}" data-automation-name="{{ (string) $automation['name'] }}">{{ __('automations.ui.remover') }}</button></div>
                </div>
            </article>
            @endforeach
            </div>
            @endif
            @if ($totalPages > 1)
            <nav class="automation-pagination" aria-label="{{ __('automations.access.pagination') }}">
                <p>{{ __('automations.pagination.page_label') }} <strong>{{ $currentPage }}</strong> {{ __('automations.pagination.of') }} <strong>{{ $totalPages }}</strong></p>
                <div class="automation-pagination-links">
                    @if ($currentPage > 1)<a class="automation-pagination-direction" href="{{ $paginationUrl($currentPage - 1) }}" aria-label="{{ __('automations.access.previous') }}"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="m14 6-6 6 6 6"></path></svg><span>{{ __('automations.ui.anterior') }}</span></a>@endif
                    @foreach ($paginationSlots as $paginationPage)
                        @if ($paginationPage === null)<span class="automation-pagination-ellipsis" aria-hidden="true">…</span>@else<a href="{{ $paginationUrl($paginationPage) }}"@if ($paginationPage === $currentPage) class="is-current" aria-current="page"@endif aria-label="{{ __('automations.pagination.page_number', ['page' => $paginationPage]) }}">{{ $paginationPage }}</a>@endif
                    @endforeach
                    @if ($currentPage < $totalPages)<a class="automation-pagination-direction" href="{{ $paginationUrl($currentPage + 1) }}" aria-label="{{ __('automations.access.next') }}"><span>{{ __('automations.ui.proxima') }}</span><svg viewBox="0 0 24 24" aria-hidden="true"><path d="m10 6 6 6-6 6"></path></svg></a>@endif
                </div>
            </nav>
            @endif
            </div>
            <form class="automation-drag-form" method="post" data-automation-drag-form><input type="hidden" name="action" value="move"><input type="hidden" name="automation_id" data-drag-automation-id><input type="hidden" name="folder_id" data-drag-folder-id><input type="hidden" name="return_to" value="{{ $returnUrl }}">@csrf</form>
        </div>
    </section>
</main>

<dialog class="automation-create-dialog" data-automation-create-dialog aria-labelledby="automation-create-title">
    <form method="post">
        <button class="dialog-close" type="button" data-automation-dialog-close aria-label="{{ __('common.close') }}">×</button>
        <p class="dashboard-kicker">{{ __('automations.ui.nova_automacao') }}</p><h2 id="automation-create-title">{{ __('automations.ui.comece_com_uma_base_confiavel') }}</h2><p>{{ __('automations.ui.escolha_um_modelo_voce_podera_revisar_todas_as_etapas_antes_de_publica') }}</p>
        <div class="automation-template-grid">
            @foreach ($templates as $key => $template)<label class="automation-template{{ ($template['available'] ?? false) ? '' : ' is-disabled' }}"><input type="radio" name="template" value="{{ $key }}"{{ $key === 'blank' ? ' checked' : '' }}{{ ($template['available'] ?? false) ? '' : ' disabled' }}><span><i aria-hidden="true"><svg viewBox="0 0 24 24"><path d="M5 4h14v16H5zM9 9h6M9 13h6"></path></svg></i><strong>{{ (string) $template['name'] }}</strong><small>{{ (string) $template['description'] }}</small>@if (!($template['available'] ?? false))<em>{{ __('automations.ui.em_breve') }}</em>@endif</span></label>@endforeach
        </div>
        <label class="field"><span>{{ __('automations.ui.nome_da_automacao') }}</span><input type="text" name="name" minlength="2" maxlength="120" required placeholder="{{ __('automations.access.example_welcome') }}"></label>
        <label class="field"><span>{{ __('automations.ui.descricao') }} <small>{{ mb_strtolower(__('common.optional')) }}</small></span><input type="text" name="description" maxlength="240" placeholder="{{ __('automations.access.describe_workflow') }}"></label>
        <label class="field"><span>{{ __('automations.ui.pasta') }} <small>{{ mb_strtolower(__('common.optional')) }}</small></span><select name="folder_id"><option value="">{{ __('automations.ui.nenhuma_pasta') }}</option>@foreach ($folders as $folder)<option value="{{ (int) $folder['id'] }}"{{ $folderFilter === (int) $folder['id'] ? ' selected' : '' }}>{{ (string) $folder['name'] }}</option>@endforeach</select></label>
        <input type="hidden" name="action" value="create">@csrf
        <div class="dialog-actions"><button class="confirm-cancel" type="button" data-automation-dialog-close>{{ __('common.cancel') }}</button><button class="automation-new-button" type="submit">{{ __('automations.ui.abrir_editor') }}</button></div>
    </form>
</dialog>

<dialog class="confirm-dialog automation-delete-dialog" data-automation-delete-dialog aria-labelledby="automation-delete-title"><form method="post"><p class="dashboard-kicker">{{ __('automations.ui.remover_fluxo') }}</p><h2 id="automation-delete-title">{{ __('automations.ui.remover_esta_automacao') }}</h2><p><strong data-automation-delete-name></strong> {{ __('automations.delete.description_after_name') }}</p><input type="hidden" name="action" value="delete"><input type="hidden" name="automation_id" data-automation-delete-id><input type="hidden" name="return_to" value="{{ $returnUrl }}">@csrf<div class="confirm-actions"><button class="confirm-cancel" type="button" data-automation-dialog-close>{{ __('common.cancel') }}</button><button class="confirm-delete" type="submit">{{ __('automations.ui.remover_automacao') }}</button></div></form></dialog>

<dialog class="automation-folder-dialog" data-folder-create-dialog aria-labelledby="folder-create-title"><form method="post"><button class="dialog-close" type="button" data-automation-dialog-close aria-label="{{ __('common.close') }}">×</button><p class="dashboard-kicker">{{ __('automations.ui.organizacao') }}</p><h2 id="folder-create-title">{{ __('automations.ui.criar_nova_pasta') }}</h2><p>{{ __('automations.ui.a_pasta_ficara_disponivel_somente_para_o_cliente_ativo') }}</p><label class="field"><span>{{ __('automations.ui.nome_da_pasta') }}</span><input type="text" name="folder_name" minlength="2" maxlength="80" required placeholder="{{ __('automations.access.example_leads') }}"></label><input type="hidden" name="action" value="create_folder">@csrf<div class="dialog-actions"><button class="confirm-cancel" type="button" data-automation-dialog-close>{{ __('common.cancel') }}</button><button class="automation-new-button" type="submit">{{ __('automations.ui.criar_pasta') }}</button></div></form></dialog>

<dialog class="automation-folder-dialog" data-folder-rename-dialog aria-labelledby="folder-rename-title"><form method="post"><button class="dialog-close" type="button" data-automation-dialog-close aria-label="{{ __('common.close') }}">×</button><p class="dashboard-kicker">{{ __('automations.ui.organizacao') }}</p><h2 id="folder-rename-title">{{ __('automations.ui.renomear_pasta') }}</h2><label class="field"><span>{{ __('automations.ui.novo_nome') }}</span><input type="text" name="folder_name" minlength="2" maxlength="80" required data-folder-rename-name></label><input type="hidden" name="folder_id" data-folder-rename-id><input type="hidden" name="action" value="rename_folder"><input type="hidden" name="return_to" value="{{ $returnUrl }}">@csrf<div class="dialog-actions"><button class="confirm-cancel" type="button" data-automation-dialog-close>{{ __('common.cancel') }}</button><button class="automation-new-button" type="submit">{{ __('automations.ui.salvar_nome') }}</button></div></form></dialog>

<dialog class="automation-folder-dialog" data-automation-move-dialog aria-labelledby="automation-move-title"><form method="post"><button class="dialog-close" type="button" data-automation-dialog-close aria-label="{{ __('common.close') }}">×</button><p class="dashboard-kicker">{{ __('automations.ui.organizacao') }}</p><h2 id="automation-move-title">{{ __('automations.ui.mover_workflow') }}</h2><p>{{ __('automations.folder.move_before_name') }} <strong data-automation-move-name></strong>.</p><label class="field"><span>{{ __('automations.ui.pasta_de_destino') }}</span><select name="folder_id" data-automation-move-folder><option value="">{{ __('automations.ui.nenhuma_pasta') }}</option>@foreach ($folders as $folder)<option value="{{ (int) $folder['id'] }}">{{ (string) $folder['name'] }}</option>@endforeach</select></label><input type="hidden" name="automation_id" data-automation-move-id><input type="hidden" name="action" value="move"><input type="hidden" name="return_to" value="{{ $returnUrl }}">@csrf<div class="dialog-actions"><button class="confirm-cancel" type="button" data-automation-dialog-close>{{ __('common.cancel') }}</button><button class="automation-new-button" type="submit">{{ __('automations.ui.mover_workflow') }}</button></div></form></dialog>

<dialog class="confirm-dialog automation-delete-dialog" data-folder-delete-dialog aria-labelledby="folder-delete-title"><form method="post"><p class="dashboard-kicker">{{ __('automations.ui.remover_pasta') }}</p><h2 id="folder-delete-title">{{ __('automations.ui.remover_esta_pasta') }}</h2><p>{{ __('automations.folder.delete_before_name') }} <strong data-folder-delete-name></strong> {{ __('automations.folder.delete_after_name') }}</p><input type="hidden" name="folder_id" data-folder-delete-id><input type="hidden" name="action" value="delete_folder"><input type="hidden" name="return_to" value="{{ $returnUrl }}">@csrf<div class="confirm-actions"><button class="confirm-cancel" type="button" data-automation-dialog-close>{{ __('common.cancel') }}</button><button class="confirm-delete" type="submit">{{ __('automations.ui.remover_pasta') }}</button></div></form></dialog>

@push('scripts')
    <script src="{{ \App\Support\AssetVersion::scriptUrl('automations.js') }}" defer></script>
@endpush
</x-layouts.dashboard>
