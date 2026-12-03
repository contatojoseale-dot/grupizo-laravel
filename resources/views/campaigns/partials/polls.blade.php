<dialog
    class="client-dialog campaign-detail-dialog campaign-polls-dialog"
    id="campaign-polls-dialog"
    data-polls-url="{{ route('campaigns.polls', ['campaign' => $campaignId]) }}"
    data-poll-details-url="{{ route('campaigns.poll', ['campaign' => $campaignId]) }}"
    data-poll-export-url="{{ route('campaigns.poll-export', ['campaign' => $campaignId]) }}"
>
    <section class="campaign-polls-shell">
        <button class="dialog-close" type="button" data-dialog-close aria-label="{{ __('common.close') }}">×</button>
        <div data-polls-list-view>
            <header class="campaign-polls-header">
                <div><h2>{{ __('campaigns.detail.interface.enquetes_da_campanha') }}</h2><p>{{ __('campaigns.detail.interface.consulte_as_enquetes_enviadas_as_comunidades_e_acompanhe_a_p') }}</p></div>
                <button class="client-add-button campaign-polls-create" type="button" data-poll-create><span aria-hidden="true">＋</span>{{ __('campaigns.detail.interface.nova_enquete') }}</button>
            </header>
            <div class="campaign-polls-summary" data-polls-summary aria-live="polite"></div>
            <div class="campaign-polls-list" data-polls-list></div>
            <div class="campaign-polls-state" data-polls-state role="status" aria-live="polite">{{ __('campaigns.detail.interface.carregando_enquetes') }}</div>
            <nav class="campaign-polls-pagination" data-polls-pagination aria-label="{{ __('campaigns.detail.interface.paginas_de_enquetes') }}" hidden></nav>
        </div>
        <div data-poll-detail-view hidden>
            <header class="campaign-poll-detail-header">
                <button class="campaign-poll-back" type="button" data-poll-detail-back><span aria-hidden="true">←</span>{{ __('campaigns.detail.interface.voltar_para_enquetes') }}</button>
                <div class="campaign-poll-detail-actions">
                    <button class="profile-number-button campaign-broadcast-retry" type="button" data-poll-retry hidden>{{ __('campaigns.detail.interface.broadcast_retry') }}</button>
                    <button class="confirm-cancel campaign-broadcast-revoke" type="button" data-poll-revoke hidden>{{ __('campaigns.detail.interface.broadcast_revoke') }}</button>
                    <a class="profile-number-button" href="#" download data-poll-export="csv">{{ __('campaigns.detail.interface.exportar_csv') }}</a>
                    <a class="client-add-button" href="#" download data-poll-export="xls">{{ __('campaigns.detail.interface.exportar_excel') }}</a>
                </div>
            </header>
            <div class="campaign-poll-detail-body" data-poll-detail-body></div>
            <div class="campaign-polls-state" data-poll-detail-state role="status" aria-live="polite">{{ __('campaigns.detail.interface.carregando_resultados') }}</div>
        </div>
    </section>
</dialog>

<dialog class="client-dialog campaign-detail-dialog campaign-broadcast-dialog campaign-poll-dialog" id="campaign-poll-dialog">
    <form method="post" data-poll-form>
        <button class="dialog-close" type="button" data-dialog-close aria-label="{{ __('common.close') }}">×</button>
        <header class="campaign-broadcast-header is-progress-only">
            <ol class="campaign-broadcast-progress" aria-label="{{ __('campaigns.detail.interface.etapas_da_enquete') }}"><li class="is-active" data-poll-progress="1"><span>1</span><small>{{ __('campaigns.detail.interface.destinos') }}</small></li><li data-poll-progress="2"><span>2</span><small>{{ __('campaigns.detail.interface.enquete') }}</small></li><li data-poll-progress="3"><span>3</span><small>{{ __('campaigns.detail.interface.entrega') }}</small></li></ol>
        </header>

        <section data-poll-step="1">
            <div class="campaign-broadcast-step-heading"><div><span>{{ __('campaigns.detail.interface.etapa_1_de_3') }}</span><h3>{{ __('campaigns.detail.interface.selecione_as_comunidades') }}</h3><p>{{ __('campaigns.detail.interface.a_enquete_sera_publicada_no_grupo_padrao_de_avisos_de_cada_c') }}</p></div><strong data-poll-selection-count>{{ __('campaigns.detail.interface.t_0_selecionadas') }}</strong></div>
            <div class="campaign-broadcast-tools"><label class="campaign-broadcast-search floating-field" data-floating-field data-filled="false"><input class="floating-field__input" type="search" placeholder=" " aria-label="{{ __('campaigns.detail.interface.buscar_por_nome_ou_numero') }}" autocomplete="off" data-poll-search data-floating-field-input><span class="floating-field__label"><span class="floating-field__glyph" aria-hidden="true">⌕</span><span>{{ __('campaigns.detail.interface.buscar_por_nome_ou_numero') }}</span></span></label><label class="campaign-broadcast-filter"><span>{{ __('campaigns.filters.status') }}</span><select data-poll-filter><option value="all">{{ __('campaigns.detail.interface.todas') }}</option><option value="active">{{ __('campaigns.detail.interface.disponiveis') }}</option><option value="full">{{ __('campaigns.detail.interface.lotadas') }}</option></select></label><div class="campaign-broadcast-bulk-actions"><button type="button" data-poll-select-all>{{ __('campaigns.detail.interface.marcar_todas') }}</button><button type="button" data-poll-clear-all>{{ __('campaigns.detail.interface.desmarcar_todas') }}</button></div></div>
            <div class="campaign-broadcast-community-list" data-poll-community-list>
                @foreach ($communityInstances as $communityInstance)
                    @php $pollInstanceId = (int) ($communityInstance['id'] ?? 0);
                    $pollStatus = (string) ($communityInstance['status'] ?? '');
                    $pollJid = is_string($communityInstance['community_jid'] ?? null) ? $communityInstance['community_jid'] : '';
                    $pollImagePath = is_string($communityInstance['community_image_path'] ?? null) ? $communityInstance['community_image_path'] : null;
                    $pollImageUrl = $pollInstanceId > 0 && $pollImagePath !== null && $pollImagePath !== ''
                        ? route('campaigns.community-instance-image', ['campaign' => $campaignId, 'community' => $pollInstanceId, 'v' => (string) ($communityInstance['updated_at'] ?? '1')])
                        : null; @endphp
                    @if ($pollInstanceId > 0 && $pollJid !== '' && in_array($pollStatus, ['active', 'full'], true))
                        <label class="campaign-broadcast-community-option" data-poll-community-option data-community-status="{{ $pollStatus }}" data-community-search="{{ (string) $communityInstance['community_name'] . ' ' . $communityInstance['community_sequence'] }}"><input type="checkbox" name="poll_community_ids[]" value="{{ $pollInstanceId }}" data-poll-community-checkbox><span class="campaign-broadcast-community-check" aria-hidden="true">✓</span><span class="campaign-broadcast-community-avatar {{ $pollImageUrl === null ? 'is-placeholder' : '' }}">@if ($pollImageUrl !== null)<img src="{{ $pollImageUrl }}" alt="" loading="lazy" decoding="async">@else#{{ (int) $communityInstance['community_sequence'] }}@endif</span><span class="campaign-broadcast-community-copy"><strong>{{ (string) $communityInstance['community_name'] }}</strong><small>{{ __('campaigns.detail.community.numbered', ['sequence' => (int) $communityInstance['community_sequence']]) }}</small></span><span class="campaign-broadcast-community-status is-{{ $pollStatus }}">{{ $pollStatus === 'full' ? __('campaigns.detail.interaction.lotada') : __('campaigns.detail.feedback.disponivel') }}</span></label>
                    @endif
                @endforeach
            </div>
            <p class="campaign-broadcast-empty" data-poll-empty hidden>{{ __('campaigns.detail.interface.nenhuma_comunidade_encontrada_com_estes_filtros') }}</p>
            <div class="campaign-broadcast-footer"><div><button class="confirm-cancel" type="button" data-dialog-close>{{ __('common.cancel') }}</button><button class="client-add-button" type="button" data-poll-next="2">{{ __('common.continue') }}</button></div></div>
        </section>

        <section data-poll-step="2" hidden>
            <div class="campaign-broadcast-step-heading"><div><span>{{ __('campaigns.detail.interface.etapa_2_de_3') }}</span><h3>{{ __('campaigns.detail.interface.monte_a_sua_enquete') }}</h3><p data-poll-selected-summary>{{ __('campaigns.detail.interface.t_0_comunidades_receberao_esta_enquete') }}</p><small>{{ __('campaigns.detail.interface.crie_de_2_a_12_respostas_possiveis') }}</small></div><strong data-poll-question-count>0 / 255</strong></div>
            <div class="campaign-broadcast-composer-layout campaign-poll-composer-layout">
                <div class="campaign-broadcast-composer campaign-poll-composer">
                    <label class="field campaign-poll-question-field"><span>{{ __('campaigns.detail.interface.pergunta') }}</span><textarea name="poll_question" maxlength="255" rows="3" required placeholder="{{ __('campaigns.detail.interface.ex_qual_tema_voce_quer_ver_na_proxima_semana') }}" data-poll-question></textarea></label>
                    <section class="campaign-poll-options-section"><header><div><strong>{{ __('campaigns.detail.interface.opcoes_de_resposta') }}</strong><small>{{ __('campaigns.detail.interface.as_opcoes_precisam_ser_diferentes') }}</small></div><span data-poll-option-count>{{ __('campaigns.detail.interface.t_2_de_12') }}</span></header><div class="campaign-poll-options" data-poll-options></div><button class="campaign-poll-add-option" type="button" data-poll-add-option><span aria-hidden="true">＋</span>{{ __('campaigns.detail.interface.adicionar_opcao') }}</button></section>
                    <label class="campaign-consent campaign-poll-multiple"><input type="checkbox" name="poll_allow_multiple" value="1" data-poll-allow-multiple><span><strong>{{ __('campaigns.detail.interface.permitir_varias_respostas') }}</strong><small>{{ __('campaigns.detail.interface.cada_pessoa_podera_marcar_mais_de_uma_opcao') }}</small></span></label>
                    <p class="campaign-poll-validation" data-poll-validation aria-live="polite"></p>
                </div>
                @php $whatsappPreview = [
                    'prefix' => 'campaign-broadcast-phone',
                    'label' => __('campaigns.detail.feedback.previa_da_enquete_no_whatsapp'),
                    'avatar' => 'G',
                    'title' => __('campaigns.detail.feedback.comunidades_grupizo'),
                    'subtitle' => __('campaigns.detail.preview.online'),
                    'placeholder' => __('campaigns.detail.feedback.sua_enquete_aparecera_aqui'),
                    'time' => '12:00',
                    'day' => __('campaigns.detail.preview.today'),
                    'footer' => __('campaigns.detail.preview.message'),
                    'textAttributes' => ['data-poll-preview' => true],
                    'timeAttributes' => ['data-poll-preview-time' => true],
                ]; @endphp
<x-whatsapp-preview :config="$whatsappPreview" />
            </div>
            <div class="campaign-broadcast-footer"><p><span aria-hidden="true">◉</span> {{ __('campaigns.detail.interface.a_previa_representa_a_enquete_nativa_do_whatsapp') }}</p><div><button class="confirm-cancel" type="button" data-poll-back="1">{{ __('common.back') }}</button><button class="client-add-button" type="button" data-poll-next="3">{{ __('common.continue') }}</button></div></div>
        </section>

        <section data-poll-step="3" hidden>
            <div class="campaign-broadcast-step-heading"><div><span>{{ __('campaigns.detail.interface.etapa_3_de_3') }}</span><h3>{{ __('campaigns.detail.interface.defina_a_entrega') }}</h3><p>{{ __('campaigns.detail.interface.envie_a_enquete_agora_ou_programe_uma_data_e_horario') }}</p></div><strong data-poll-final-count>{{ __('campaigns.detail.interface.t_0_destinos') }}</strong></div>
            <div class="campaign-broadcast-delivery-options campaign-poll-delivery-options"><label class="campaign-broadcast-delivery-option is-selected"><input type="radio" name="poll_delivery_mode" value="now" checked data-poll-delivery><span class="campaign-broadcast-delivery-icon" aria-hidden="true">↗</span><span><strong>{{ __('campaigns.detail.interface.enviar_agora') }}</strong><small>{{ __('campaigns.detail.interface.entra_na_fila_assim_que_voce_confirmar') }}</small></span><b>{{ __('campaigns.detail.interface.imediato') }}</b></label><label class="campaign-broadcast-delivery-option"><input type="radio" name="poll_delivery_mode" value="scheduled" data-poll-delivery><span class="campaign-broadcast-delivery-icon is-scheduled" aria-hidden="true"><x-lucide-clock width="14" height="14" /></span><span><strong>{{ __('campaigns.detail.interface.agendar_enquete') }}</strong><small>{{ __('campaigns.detail.interface.escolha_data_hora_minuto_e_segundo') }}</small></span><b>{{ __('campaigns.detail.interface.programado') }}</b></label></div>
            <section class="campaign-poll-delivery-note"><span aria-hidden="true">◉</span><div><strong>{{ __('campaigns.detail.interface.enquete_interativa_do_whatsapp') }}</strong><small>{{ __('campaigns.detail.interface.os_participantes_votam_na_publicacao_e_as_respostas_aparecem') }}</small></div></section>
            <section class="campaign-broadcast-schedule" data-poll-schedule-panel hidden><div><strong>{{ __('campaigns.detail.interface.quando_enviar') }}</strong><small>{{ __('campaigns.detail.interface.horario_de_brasilia_gmt_3') }}</small></div><label class="field"><span>{{ __('campaigns.detail.interface.data_e_horario') }}</span><input type="datetime-local" name="poll_scheduled_at" step="1" data-poll-scheduled-at disabled required></label></section>
            <input type="hidden" name="action" value="create_campaign_poll"><input type="hidden" name="poll_schedule_id" value="" data-poll-schedule-id><input type="hidden" name="schedule_edit_intent" value="0" data-poll-schedule-edit-intent>@csrf
            <div class="campaign-broadcast-footer"><div><button class="confirm-cancel" type="button" data-poll-back="2">{{ __('common.back') }}</button><button data-busy-label="{{ __('common.feedback.actions.sending') }}" class="client-add-button" type="submit" data-poll-submit>{{ __('campaigns.detail.interface.enviar_agora') }}</button></div></div>
        </section>
    </form>
</dialog>
