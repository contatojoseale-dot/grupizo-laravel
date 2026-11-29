@php
    $engagementTranslationKeys = [
        'campaigns.detail.interaction.ainda_nao_ha_interacoes_registradas_para_estes_filtros', 'campaigns.detail.interaction.engajamento_medio',
        'campaigns.detail.interaction.high', 'campaigns.detail.interaction.low',
        'campaigns.detail.interaction.medio', 'campaigns.detail.interaction.nao_foi_possivel_aplicar_a_tag',
        'campaigns.detail.interaction.nao_foi_possivel_carregar_o_engajamento', 'campaigns.detail.interaction.participant',
        'campaigns.detail.interaction.participant_lower', 'campaigns.detail.interaction.participantes_analisados',
        'campaigns.detail.interaction.respostas_em_enquetes', 'campaigns.detail.interaction.select_participant',
        'campaigns.detail.interaction.selected_masculine.one', 'campaigns.detail.interaction.selected_masculine.other',
        'campaigns.detail.interaction.tagged_contacts.one', 'campaigns.detail.interaction.tagged_contacts.other',
        'campaigns.detail.interaction.taxa_media_de_leitura', 'campaigns.detail.interaction.telefone_nao_identificado',
        'campaigns.detail.interaction.total_de_reacoes', 'campaigns.detail.interface.alto_engajamento',
        'campaigns.detail.interface.anterior', 'campaigns.detail.interface.baixo_engajamento',
        'campaigns.detail.interface.medio_engajamento', 'campaigns.detail.interface.proxima',
        'campaigns.metrics.communities.one',
    ];
@endphp
<x-layouts.dashboard :page-title="__('campaigns.detail.interface.engajamento_da_campanha')" active-page="Campanhas" :page-styles="['components/campaign-management.css', 'pages/campaign.css']" :page-translation-keys="$engagementTranslationKeys">
<main class="campaign-detail-main">
    <nav class="campaign-breadcrumb" aria-label="{{ __('campaigns.detail.interface.navegacao_da_campanha') }}"><a href="{{ route('campaigns.index') }}">{{ __('campaigns.title') }}</a><span aria-hidden="true">›</span><a href="{{ route('campaigns.show', ['campaign' => $campaignId]) }}">{{ (string) $campaign['name'] }}</a><span aria-hidden="true">›</span><strong>{{ __('campaigns.detail.interface.engajamento') }}</strong></nav>
    <div class="campaign-engagement-page" data-campaign-engagement
        data-engagement-url="{{ route('campaigns.engagement', ['campaign' => $campaignId]) }}"
        data-engagement-export-url="{{ route('campaigns.engagement-export', ['campaign' => $campaignId]) }}"
        data-engagement-csrf="{{ csrf_token() }}">
    <section class="campaign-engagement-shell">
        <header class="campaign-engagement-header"><div><h1>{{ __('campaigns.detail.interface.engajamento_da_campanha') }}</h1><p>{{ __('campaigns.detail.interface.compare_comunidades_e_transforme_leituras_reacoes_e_resposta') }}</p></div><span>{{ __('campaigns.detail.interface.atualizacao_automatica') }}</span></header>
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
            <button class="client-add-button" type="button" data-engagement-apply-tag data-busy-label="{{ __('common.feedback.actions.applying') }}" disabled>{{ __('campaigns.detail.interface.aplicar_tag') }}</button>
        </div>
        <div class="campaign-engagement-table-wrap">
            <table class="campaign-engagement-table"><thead><tr><th aria-label="{{ __('campaigns.detail.interface.selecionar') }}"></th><th>{{ __('campaigns.detail.interface.participante') }}</th><th>{{ __('campaigns.metrics.communities.one') }}</th><th>{{ __('campaigns.detail.interface.leitura') }}</th><th>{{ __('campaigns.detail.interface.reacoes') }}</th><th>{{ __('campaigns.detail.interface.enquetes') }}</th><th>{{ __('campaigns.detail.interface.pontuacao') }}</th><th>{{ __('campaigns.detail.interface.classificacao') }}</th></tr></thead><tbody data-engagement-rows></tbody></table>
            <div class="campaign-engagement-state" data-engagement-state role="status" aria-live="polite">{{ __('campaigns.detail.interface.carregando_engajamento') }}</div>
        </div>
        <nav class="campaign-engagement-pagination" data-engagement-pagination aria-label="{{ __('campaigns.detail.interface.paginas_de_participantes') }}" hidden></nav>
    </section>
    </div>
</main>
@push('scripts')
    <script src="{{ \App\Support\AssetVersion::scriptUrl('campaign-engagement.js') }}" defer></script>
@endpush
</x-layouts.dashboard>
