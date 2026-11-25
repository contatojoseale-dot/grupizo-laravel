<section class="graph-editor-view" data-editor-view>
    <div class="graph-canvas" data-graph-canvas>
        <header class="graph-execution-viewer-bar" data-execution-viewer-bar hidden>
            <button type="button" data-execution-viewer-back><span>{{ __('automations.editor.ui.execucoes') }}</span></button>
            <div><strong data-execution-viewer-title>{{ __('automations.editor.ui.execucao') }}</strong><span data-execution-viewer-meta>{{ __('automations.editor.ui.somente_leitura') }}</span></div>
            <button type="button" class="graph-execution-copy" data-execution-copy-editor>{{ __('automations.editor.ui.copiar_para_o_editor') }}</button>
            <span class="graph-execution-viewer-status" data-execution-viewer-status>{{ __('automations.editor.ui.na_fila') }}</span>
            <span class="graph-execution-viewer-time" data-execution-viewer-time></span>
            <button type="button" class="graph-execution-cancel" data-execution-viewer-cancel hidden>{{ __('automations.editor.ui.cancelar_execucao') }}</button>
            <em>{{ __('automations.editor.ui.somente_leitura') }}</em>
        </header>
        <div class="graph-world" data-graph-world>
            <svg class="graph-edges" data-graph-edges aria-hidden="true">
                <defs>
                    <marker id="graph-edge-arrow" viewBox="0 0 10 10" refX="9" refY="5" markerWidth="9" markerHeight="9" markerUnits="userSpaceOnUse" orient="auto"><path d="M1 1 9 5 1 9Z"></path></marker>
                    <marker id="graph-edge-arrow-highlight" viewBox="0 0 10 10" refX="9" refY="5" markerWidth="9" markerHeight="9" markerUnits="userSpaceOnUse" orient="auto"><path d="M1 1 9 5 1 9Z"></path></marker>
                    <marker id="graph-edge-arrow-active" viewBox="0 0 10 10" refX="9" refY="5" markerWidth="9" markerHeight="9" markerUnits="userSpaceOnUse" orient="auto"><path d="M1 1 9 5 1 9Z"></path></marker>
                    <marker id="graph-edge-arrow-skipped" viewBox="0 0 10 10" refX="9" refY="5" markerWidth="9" markerHeight="9" markerUnits="userSpaceOnUse" orient="auto"><path d="M1 1 9 5 1 9Z"></path></marker>
                    <marker id="graph-edge-arrow-temp" viewBox="0 0 10 10" refX="9" refY="5" markerWidth="9" markerHeight="9" markerUnits="userSpaceOnUse" orient="auto"><path d="M1 1 9 5 1 9Z"></path></marker>
                </defs>
                <path class="graph-temp-edge" data-graph-temp-edge hidden></path>
            </svg>
            <div class="graph-nodes" data-graph-nodes></div>
        </div>
        <div class="graph-canvas-toolbar"><button type="button" data-add-node-main><span>+</span> {{ __('automations.editor.ui.adicionar_no') }}</button></div>
        <div class="graph-canvas-execute">
            <button type="button" data-execute-workflow title="{{ __('automations.editor.ui.executar_o_workflow_completo_e_acompanhar_pelo_canvas') }}">
                <svg viewBox="0 0 24 24" aria-hidden="true"><path d="m8 5 11 7-11 7z"></path></svg>
                <span>{{ __('automations.editor.ui.executar_workflow') }}</span>
            </button>
            <button type="button" class="is-stop" data-stop-workflow title="{{ __('automations.editor.ui.parar_a_execucao_atual') }}" hidden>
                <svg viewBox="0 0 24 24" aria-hidden="true"><rect x="7" y="7" width="10" height="10" rx="1"></rect></svg>
                <span>{{ __('automations.editor.ui.parar_execucao') }}</span>
            </button>
            <span class="graph-awaiting-trigger" data-awaiting-trigger role="status" hidden>{{ __('automations.editor.execution.waiting_for_event') }}</span>
        </div>
        <div class="graph-zoom-controls"><button type="button" data-zoom-out aria-label="{{ __('automations.editor.ui.diminuir_zoom') }}">−</button><span data-zoom-label>100%</span><button type="button" data-zoom-in aria-label="{{ __('automations.editor.ui.aumentar_zoom') }}">+</button><button type="button" data-fit-graph>{{ __('automations.editor.ui.encaixar') }}</button></div>
        <div class="graph-canvas-hint">{{ __('automations.editor.ui.arraste_com_o_botao_esquerdo_para_selecionar_botao_direito_para_n') }}</div>
    </div>
</section>
