<dialog class="client-dialog campaign-detail-dialog campaign-engagement-dialog" id="campaign-engagement-dialog"
    data-engagement-url="{{ route('campaigns.engagement', ['campaign' => $campaignId]) }}"
    data-engagement-export-url="{{ route('campaigns.engagement-export', ['campaign' => $campaignId]) }}"
    data-engagement-csrf="{{ csrf_token() }}">
    <section class="campaign-engagement-shell">
        <button class="dialog-close" type="button" data-dialog-close aria-label="{{ __('common.close') }}">×</button>
        <header class="campaign-engagement-header"><div><p class="dashboard-kicker">{{ __('campaigns.detail.interface.engajamento_da_campanha') }}</p><h2>{{ __('campaigns.detail.interface.quem_esta_realmente_engajado') }}</h2><p>{{ __('campaigns.detail.interface.compare_comunidades_e_transforme_leituras_reacoes_e_resposta') }}</p></div><span>{{ __('campaigns.detail.interface.atualizacao_automatica') }}</span></header>
        <div class="campaign-engagement-filters">
            <label><span>{{ __('campaigns.metrics.communities.one') }}</span><select data-engagement-community><option value="">{{ __('campaigns.detail.interface.todas_as_comunidades') }}</option></select></label>
            <label><span>{{ __('campaigns.detail.interface.classificacao') }}</span><select data-engagement-classification><option value="">{{ __('campaigns.detail.interface.todos') }}</option><option value="high">{{ __('campaigns.detail.interface.alto_engajamento') }}</option><option value="medium">{{ __('campaigns.detail.interface.medio_engajamento') }}</option><option value="low">{{ __('campaigns.detail.interface.baixo_engajamento') }}</option></select></label>
            <div class="campaign-engagement-export"><span>{{ __('campaigns.detail.interface.exportar_visao_atual') }}</span><a class="profile-number-button" href="#" data-engagement-export="csv">{{ __('campaigns.detail.interface.csv') }}</a><a class="profile-number-button" href="#" data-engagement-export="xls">{{ __('campaigns.detail.interface.excel') }}</a></div>
        </div>
        <div class="campaign-engagement-summary" data-engagement-summary aria-label="{{ __('campaigns.detail.interface.resumo_de_engajamento') }}"></div>
        <div class="campaign-engagement-actions">
            <label class="campaign-engagement-select-all"><input type="checkbox" data-engagement-select-all><span>{{ __('campaigns.detail.interface.selecionar_participantes_visiveis') }}</span></label>
            <p><strong data-engagement-selection-count>{{ __('campaigns.detail.interface.t_0_selecionados') }}</strong><small>{{ __('campaigns.detail.interface.somente_participantes_com_telefone_podem_receber_tag') }}</small></p>
            <label class="campaign-engagement-tag"><span>{{ __('campaigns.detail.interface.adicionar_tag') }}</span><select data-engagement-tag><option value="">{{ __('campaigns.detail.interface.selecione_uma_tag_existente') }}</option>@foreach ($contactTags as $contactTag)<option value="{{ (int) $contactTag['id'] }}">{{ (string) $contactTag['name'] }}</option>@endforeach</select></label>
            <button class="client-add-button" type="button" data-engagement-apply-tag disabled>{{ __('campaigns.detail.interface.aplicar_tag') }}</button>
        </div>
        <div class="campaign-engagement-table-wrap">
            <table class="campaign-engagement-table"><thead><tr><th aria-label="{{ __('campaigns.detail.interface.selecionar') }}"></th><th>{{ __('campaigns.detail.interface.participante') }}</th><th>{{ __('campaigns.metrics.communities.one') }}</th><th>{{ __('campaigns.detail.interface.leitura') }}</th><th>{{ __('campaigns.detail.interface.reacoes') }}</th><th>{{ __('campaigns.detail.interface.enquetes') }}</th><th>{{ __('campaigns.detail.interface.pontuacao') }}</th><th>{{ __('campaigns.detail.interface.classificacao') }}</th></tr></thead><tbody data-engagement-rows></tbody></table>
            <div class="campaign-engagement-state" data-engagement-state role="status" aria-live="polite">{{ __('campaigns.detail.interface.carregando_engajamento') }}</div>
        </div>
        <nav class="campaign-engagement-pagination" data-engagement-pagination aria-label="{{ __('campaigns.detail.interface.paginas_de_participantes') }}" hidden></nav>
    </section>
</dialog>
