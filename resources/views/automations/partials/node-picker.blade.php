<div class="node-picker-overlay" data-node-picker hidden>
    <aside class="node-picker" role="dialog" aria-modal="true" aria-labelledby="node-picker-title">
        <header><div class="node-picker-heading"><button type="button" class="node-picker-back" data-picker-back hidden aria-label="{{ __('automations.editor.ui.voltar') }}">←</button><h2 id="node-picker-title" data-picker-title>{{ __('automations.editor.ui.adicionar_no') }}</h2></div><button type="button" data-picker-close aria-label="{{ __('common.close') }}">×</button></header>
        <label class="node-picker-search floating-field" data-floating-field data-filled="false"><input class="floating-field__input" type="search" placeholder=" " aria-label="{{ __('automations.editor.ui.buscar_nodes_e_integracoes') }}" data-picker-search data-floating-field-input><span class="floating-field__label"><x-lucide-search class="floating-field__icon" aria-hidden="true" /><span>{{ __('automations.editor.ui.buscar_nodes_e_integracoes') }}</span></span></label>
        <div class="node-picker-list" data-picker-list></div>
    </aside>
</div>
