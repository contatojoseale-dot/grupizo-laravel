@php /** @var array<string,mixed> $automation */
/** @var int $automationId */ @endphp
<header class="graph-editor-topbar">
    <div class="graph-editor-identity">
        <a href="{{ route('automations.index') }}" aria-label="{{ __('automations.editor.ui.voltar_para_automacoes') }}"><x-lucide-chevron-left /></a>
        <div><input type="text" name="name" value="{{ (string) $automation['name'] }}" minlength="2" maxlength="120" required aria-label="{{ __('automations.editor.ui.nome_da_automacao') }}"><input type="text" name="description" value="{{ (string) ($automation['description'] ?? '') }}" maxlength="240" placeholder="{{ __('automations.editor.ui.descreva_o_objetivo_desta_automacao') }}" aria-label="{{ __('automations.editor.ui.descricao_da_automacao') }}"></div>
    </div>
    <nav class="graph-editor-tabs" aria-label="{{ __('automations.editor.ui.visualizacao_da_automacao') }}"><button type="button" class="is-active" data-editor-tab="editor">{{ __('automations.editor.ui.editor') }}</button><button type="button" data-editor-tab="executions">{{ __('automations.editor.ui.execucoes') }}</button></nav>
    <div class="graph-editor-actions">
        <span class="graph-save-state" data-save-state>{{ __('automations.editor.ui.salvo') }}</span>
        <button type="button" class="graph-icon-action" data-undo title="{{ __('automations.editor.ui.desfazer') }}" aria-label="{{ __('automations.editor.ui.desfazer') }}">↶</button><button type="button" class="graph-icon-action" data-redo title="{{ __('automations.editor.ui.refazer') }}" aria-label="{{ __('automations.editor.ui.refazer') }}">↷</button>
        <button data-busy-label="{{ __('common.feedback.actions.publishing') }}" type="submit" name="action" value="publish" class="graph-publish-action">{{ __('automations.editor.ui.publicar') }}</button>
        <button type="button" role="switch" aria-checked="{{ (string) $automation['status'] === 'active' ? 'true' : 'false' }}" class="graph-status-toggle{{ (string) $automation['status'] === 'active' ? ' is-active' : '' }}" data-automation-toggle data-active="{{ (string) $automation['status'] === 'active' ? 'true' : 'false' }}"{!! (int) $automation['published_version'] < 1 ? ' title="' . e(__('automations.editor.ui.publique_uma_versao_antes_de_ativar')) . '"' : '' !!}><i></i><span>{{ (string) $automation['status'] === 'active' ? __('automations.status.active') : __('automations.editor.ui.desativado') }}</span></button>
    </div>
</header>
