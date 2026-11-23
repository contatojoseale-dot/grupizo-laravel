<!-- Shell única para todos os nodes; os campos centrais vêm do schema. -->
<div class="node-editor-overlay" data-node-inspector hidden role="dialog" aria-modal="true" aria-labelledby="node-editor-title">
    <button type="button" class="node-editor-back" data-inspector-close><span aria-hidden="true">←</span> {{ __('automations.editor.ui.voltar_ao_canvas') }}</button>
    <section class="node-editor-modal">
        <header class="node-editor-header">
            <div class="node-editor-identity"><span class="node-editor-icon" data-inspector-icon aria-hidden="true"></span><span><small data-inspector-subtitle>{{ __('automations.editor.ui.grupizo') }}</small><h2 id="node-editor-title" data-inspector-title>{{ __('automations.editor.ui.node') }}</h2></span></div>
            <div class="node-editor-header-actions"><button type="button" class="node-editor-test" data-inspector-run><span aria-hidden="true">▷</span> {{ __('automations.editor.ui.testar_etapa') }}</button><button type="button" class="node-editor-close" data-inspector-close aria-label="{{ __('automations.editor.ui.fechar_editor') }}">×</button></div>
        </header>
        <nav class="node-editor-mobile-tabs" aria-label="{{ __('automations.editor.ui.paineis_do_node') }}">
            <button type="button" data-node-mobile-panel="input">{{ __('automations.editor.ui.input_tab') }}</button>
            <button type="button" class="is-active" data-node-mobile-panel="parameters">{{ __('automations.editor.ui.parametros') }}</button>
            <button type="button" data-node-mobile-panel="output">{{ __('automations.editor.ui.output_tab') }}</button>
        </nav>
        <div class="node-editor-workspace">
            <aside class="node-editor-data-panel is-input" aria-label="{{ __('automations.editor.ui.dados_de_entrada') }}">
                <header><div><strong>{{ __('automations.editor.ui.input_upper') }}</strong><small data-node-input-count>{{ __('automations.editor.ui.sem_dados') }}</small></div></header>
                <label class="node-editor-data-search floating-field" data-floating-field data-filled="false"><input class="floating-field__input" type="search" placeholder=" " aria-label="{{ __('automations.editor.ui.buscar_campos_do_input') }}" data-node-input-search data-floating-field-input><span class="floating-field__label"><span class="floating-field__glyph" aria-hidden="true">⌕</span><span>{{ __('automations.editor.ui.buscar_campos') }}</span></span></label>
                <nav class="node-editor-data-tabs" aria-label="{{ __('automations.editor.ui.formato_dos_dados_de_entrada') }}">
                    <button type="button" class="is-active" data-node-input-mode="schema">{{ __('automations.editor.ui.schema') }}</button>
                    <button type="button" data-node-input-mode="table">{{ __('automations.editor.ui.tabela') }}</button>
                    <button type="button" data-node-input-mode="json">{{ __('automations.editor.ui.json') }}</button>
                </nav>
                <div class="node-editor-data-content" data-node-input-panel></div>
                <div class="node-editor-empty" data-node-input-empty><strong>{{ __('automations.editor.ui.execute_as_etapas_anteriores_para_carregar_o_input') }}</strong><button type="button" data-inspector-run-previous>{{ __('automations.editor.ui.executar_etapas_anteriores') }}</button></div>
                <footer>{{ __('automations.editor.ui.arraste_um_campo_para_o_centro_ou_clique_para_adiciona_lo') }}</footer>
            </aside>
            <section class="node-editor-config-panel">
                <nav class="node-editor-tabs" aria-label="{{ __('automations.editor.ui.secoes_da_configuracao') }}"><button type="button" class="is-active" data-node-config-tab="parameters">{{ __('automations.editor.ui.parametros') }}</button><button type="button" data-node-config-tab="settings">{{ __('automations.editor.ui.configuracoes') }}</button></nav>
                <div class="node-editor-config-scroll">
                    <div data-node-config-view="parameters">
                        <section class="node-inspector-section"><div data-inspector-fields></div></section>
                    </div>
                    <div data-node-config-view="settings" hidden>
                        <section class="node-inspector-section node-settings-section">
                            <h3>{{ __('automations.editor.ui.geral') }}</h3>
                            <label class="graph-field"><span>{{ __('automations.editor.ui.nome_personalizado') }}</span><div class="graph-field-control"><input type="text" maxlength="120" data-inspector-name></div></label>
                            <label class="node-settings-toggle"><input type="checkbox" data-inspector-retry><span>{{ __('automations.editor.ui.retry_on_fail') }}</span></label>
                            <label class="node-settings-toggle"><input type="checkbox" data-inspector-continue><span>{{ __('automations.editor.ui.continue_on_error') }}</span></label>
                            <label class="graph-field"><span>{{ __('automations.editor.ui.timeout') }}</span><div class="graph-field-control"><select data-inspector-timeout><option value="">{{ __('automations.editor.ui.padrao') }}</option><option value="5">{{ __('automations.editor.ui.x_5_segundos') }}</option><option value="10">{{ __('automations.editor.ui.x_10_segundos') }}</option><option value="30">{{ __('automations.editor.ui.x_30_segundos') }}</option><option value="60">{{ __('automations.editor.ui.x_60_segundos') }}</option><option value="custom">{{ __('automations.editor.ui.personalizado') }}</option></select></div></label>
                            <div class="node-settings-inline" data-inspector-timeout-custom hidden>
                                <label class="graph-field"><span>{{ __('automations.editor.ui.valor') }}</span><div class="graph-field-control"><input type="number" min="1" max="3600" data-inspector-timeout-value></div></label>
                                <label class="graph-field"><span>{{ __('automations.editor.ui.unidade') }}</span><div class="graph-field-control"><select data-inspector-timeout-unit><option value="seconds">{{ __('automations.editor.ui.segundos') }}</option><option value="minutes">{{ __('automations.editor.ui.minutos') }}</option></select></div></label>
                            </div>
                            <label class="graph-field"><span>{{ __('automations.editor.ui.observacoes') }}</span><div class="graph-field-control"><textarea maxlength="2000" placeholder="{{ __('automations.editor.ui.adicione_uma_observacao_sobre_este_node') }}" data-inspector-notes></textarea></div></label>
                            <label class="node-settings-toggle"><input type="checkbox" data-inspector-disabled><span>{{ __('automations.editor.ui.desativar_temporariamente') }}</span></label>
                        </section>
                        <section class="node-inspector-section node-settings-section" data-inspector-retry-options hidden>
                            <h3>{{ __('automations.editor.ui.avancado') }}</h3>
                            <label class="graph-field"><span>{{ __('automations.editor.ui.tentativas_maximas') }}</span><div class="graph-field-control"><input type="number" min="2" max="10" data-inspector-retry-attempts></div></label>
                            <div class="node-settings-inline">
                                <label class="graph-field"><span>{{ __('automations.editor.ui.intervalo_entre_tentativas') }}</span><div class="graph-field-control"><input type="number" min="1" max="3600" data-inspector-retry-delay></div></label>
                                <label class="graph-field"><span>{{ __('automations.editor.ui.unidade') }}</span><div class="graph-field-control"><select data-inspector-retry-unit><option value="seconds">{{ __('automations.editor.ui.segundos') }}</option><option value="minutes">{{ __('automations.editor.ui.minutos') }}</option></select></div></label>
                            </div>
                        </section>
                    </div>
                </div>
            </section>
            <aside class="node-editor-data-panel is-output" aria-label="{{ __('automations.editor.ui.dados_de_saida') }}">
                <header><div><strong>{{ __('automations.editor.ui.output_upper') }}</strong><small data-node-output-count>{{ __('automations.editor.ui.sem_teste') }}</small></div></header>
                <div class="node-editor-data-content" data-node-output-panel></div>
                <div class="node-editor-empty" data-node-output-empty><strong>{{ __('automations.editor.ui.execute_esta_etapa_para_visualizar_os_dados') }}</strong><button type="button" data-inspector-run>{{ __('automations.editor.ui.testar_etapa') }}</button></div>
                <div class="node-editor-output-error" data-node-output-error hidden><strong>{{ __('automations.editor.ui.nao_foi_possivel_executar_esta_etapa') }}</strong><p data-node-output-error-message></p><details><summary>{{ __('automations.editor.ui.detalhes_do_erro') }}</summary><pre data-node-output-error-details></pre></details></div>
            </aside>
        </div>
        <aside class="node-variable-picker" data-variable-picker hidden aria-label="{{ __('automations.editor.ui.selecionar_dado') }}">
            <header><div><strong>{{ __('automations.editor.ui.selecionar_dado') }}</strong><small>{{ __('automations.editor.ui.insira_um_valor_dinamico_no_campo_ativo') }}</small></div><button type="button" data-variable-close aria-label="{{ __('automations.editor.ui.fechar_seletor') }}">×</button></header>
            <label class="node-variable-search floating-field" data-floating-field data-filled="false"><input class="floating-field__input" type="search" placeholder=" " aria-label="{{ __('automations.editor.ui.buscar_campo_ou_node') }}" data-variable-search data-floating-field-input><span class="floating-field__label"><span class="floating-field__glyph" aria-hidden="true">⌕</span><span>{{ __('automations.editor.ui.buscar_campo_ou_node') }}</span></span></label>
            <div class="node-variable-picker-scroll">
                <section><h3>{{ __('automations.editor.ui.input_atual') }}</h3><div data-variable-current></div></section>
                <section><h3>{{ __('automations.editor.ui.nodes_anteriores') }}</h3><div class="node-variable-panel" data-variable-panel></div></section>
            </div>
        </aside>
    </section>
</div>
