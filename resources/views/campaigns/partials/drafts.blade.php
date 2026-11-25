<dialog class="client-dialog campaign-detail-dialog campaign-drafts-dialog" id="campaign-drafts-dialog" aria-labelledby="campaign-drafts-title">
    <section>
        <button class="dialog-close" type="button" data-dialog-close aria-label="{{ __('common.close') }}">×</button>
        <header class="campaign-drafts-header">
            <div>
                <p class="dashboard-kicker">{{ __('campaigns.detail.interface.central_de_rascunhos') }}</p>
                <span class="campaign-drafts-count">{{ trans_choice('campaigns.detail.counts.saved_items', count($draftEntries)) }}</span>
            </div>
            <h2 id="campaign-drafts-title">{{ __('campaigns.detail.interface.continue_de_onde_parou') }}</h2>
            <p>{{ __('campaigns.detail.interface.revise_o_conteudo_e_escolha_quando_ele_deve_seguir_para_o_wh') }}</p>
        </header>
        @if ($draftEntries === [])
            <div class="campaign-schedules-empty"><span aria-hidden="true">□</span><strong>{{ __('campaigns.detail.interface.nenhum_rascunho_salvo') }}</strong><p>{{ __('campaigns.detail.interface.salve_um_disparo_ou_uma_atualizacao_do_modelo_para_revisar_e') }}</p></div>
        @else
            <ol class="campaign-draft-list">
                @foreach ($draftEntries as $draftEntry)
                    @php $draftType = (string) ($draftEntry['type'] ?? 'broadcast');
                    $draft = is_array($draftEntry['draft'] ?? null) ? $draftEntry['draft'] : [];
                    $isModelDraft = $draftType === 'model_update';
                    $draftId = (int) ($draft['id'] ?? 0);
                    $draftTargets = max(0, (int) ($draft['target_count'] ?? 0));
                    $draftMessage = trim((string) ($isModelDraft ? ($draft['model_description'] ?? '') : ($draft['message_text'] ?? '')));
                    $draftHasAudio = !$isModelDraft && is_string($draft['audio_path'] ?? null) && $draft['audio_path'] !== '';
                    $draftTitle = $isModelDraft ? trim((string) ($draft['model_name'] ?? __('campaigns.detail.feedback.modelo_de_comunidade'))) : ($draftMessage !== '' ? $draftMessage : ($draftHasAudio ? __('campaigns.detail.feedback.mensagem_de_voz') : __('campaigns.detail.feedback.imagem_sem_legenda')));
                    $draftHasImage = is_string($isModelDraft ? ($draft['model_image_path'] ?? null) : ($draft['image_path'] ?? null)) && ($isModelDraft ? ($draft['model_image_path'] ?? '') : ($draft['image_path'] ?? '')) !== '';
                    $draftCreatedAt = $scheduleDates->campaignScheduleDate((string) ($draft['created_at'] ?? ''), 'd/m/Y · H:i');
                    $draftInteractionsBlocked = (int) ($draft['disable_replies'] ?? 0) === 1;
                    $draftTargetIds = !$isModelDraft && is_array($draft['community_instance_ids'] ?? null)
                        ? implode(',', array_map('intval', $draft['community_instance_ids']))
                        : '';
                    $draftState = $isModelDraft
                        ? ((int) ($draft['general_chat_enabled'] ?? 0) === 1 ? __('campaigns.detail.feedback.chat_geral_ativado') : __('campaigns.detail.feedback.chat_geral_desativado'))
                        : ($draftInteractionsBlocked ? __('campaigns.detail.feedback.interacoes_bloqueadas') : __('campaigns.detail.feedback.interacoes_liberadas')); @endphp
                    <li class="campaign-draft-card{{ $isModelDraft ? ' is-model' : ' is-broadcast' }}">
                        <span class="campaign-draft-icon{{ ($draftHasImage || $draftHasAudio) ? ' is-media' : '' }}" aria-hidden="true"><svg viewBox="0 0 24 24"><path d="M7 3.8h7l3.2 3.2v13.2H7z"></path><path d="M14 3.8V7h3.2M9.5 11.2h5M9.5 14.5h5M9.5 17.8h3"></path></svg></span>
                        <div class="campaign-draft-content">
                            <div class="campaign-draft-eyebrow"><small>{{ $isModelDraft ? __('campaigns.detail.feedback.modelo_de_comunidade') : __('campaigns.detail.feedback.disparo_em_massa') }}</small><time datetime="{{ (string) ($draft['created_at'] ?? '') }}">{{ __('campaigns.detail.drafts.saved_at', ['date' => $draftCreatedAt !== '' ? $draftCreatedAt : __('campaigns.detail.feedback.data_indisponivel')]) }}</time></div>
                            <h3>{{ $draftTitle }}</h3>
                            @if ($isModelDraft && $draftMessage !== '')<p>{{ $draftMessage }}</p>@endif
                            <div class="campaign-draft-meta">
                                <span><svg viewBox="0 0 24 24" aria-hidden="true"><circle cx="9" cy="8" r="3"></circle><path d="M3.8 19c.5-3.4 2.2-5.2 5.2-5.2s4.7 1.8 5.2 5.2M16 8.8a2.5 2.5 0 0 1 0 4.7M16.7 14.2c2.1.5 3.2 2.1 3.5 4.8"></path></svg>{{ trans_choice('campaigns.detail.counts.communities', $draftTargets) }}</span>
                                <span><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M12 3.5 19 6v5.2c0 4.45-2.92 7.98-7 9.3-4.08-1.32-7-4.85-7-9.3V6l7-2.5Z"></path><path d="m9.4 11.9 1.65 1.65 3.55-3.7"></path></svg>{{ $draftState }}</span>
                                @if ($draftHasImage)<span><svg viewBox="0 0 24 24" aria-hidden="true"><rect x="3.5" y="5" width="17" height="14" rx="2"></rect><circle cx="9" cy="10" r="1.5"></circle><path d="m5.5 17 4.5-4 3 2.5 2.5-2 3 3.5"></path></svg>{{ __('campaigns.detail.interface.com_imagem') }}</span>@endif
                                @if ($draftHasAudio)<span><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M9 18V6l10-2v12"></path><circle cx="6.5" cy="18" r="2.5"></circle><circle cx="16.5" cy="16" r="2.5"></circle></svg>{{ __('campaigns.detail.feedback.mensagem_de_voz') }}</span>@endif
                            </div>
                        </div>
                        <div class="campaign-draft-actions">
                            @if ($isModelDraft)
                                <button class="campaign-draft-edit" type="button" data-model-edit-draft data-draft-id="{{ $draftId }}" data-draft-name="{{ (string) ($draft['model_name'] ?? '') }}" data-draft-description="{{ (string) ($draft['model_description'] ?? '') }}" data-draft-has-image="{{ $draftHasImage ? 'true' : 'false' }}" data-draft-general-chat="{{ (int) ($draft['general_chat_enabled'] ?? 0) === 1 ? 'true' : 'false' }}"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="m4 16.5-.5 4 4-.5L18.7 8.8l-3.5-3.5Z"></path><path d="m13.8 6.7 3.5 3.5"></path></svg>{{ __('common.edit') }}</button>
                            @else
                                <button class="campaign-draft-edit" type="button" data-broadcast-load-draft data-open-from-draft-center data-draft-id="{{ $draftId }}" data-draft-has-image="{{ $draftHasImage ? 'true' : 'false' }}" data-draft-has-audio="{{ $draftHasAudio ? 'true' : 'false' }}" data-draft-audio-url="{{ $draftHasAudio ? route('campaigns.broadcast-audio', ['campaign' => $campaignId, 'broadcast' => $draftId]) : '' }}" data-draft-disable-replies="{{ $draftInteractionsBlocked ? 'true' : 'false' }}" data-draft-message="{{ (string) ($draft['message_text'] ?? '') }}" data-draft-targets="{{ $draftTargetIds }}"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="m4 16.5-.5 4 4-.5L18.7 8.8l-3.5-3.5Z"></path><path d="m13.8 6.7 3.5 3.5"></path></svg>{{ __('common.edit') }}</button>
                            @endif
                            <form method="post"><input type="hidden" name="draft_id" value="{{ $draftId }}"><input type="hidden" name="action" value="{{ $isModelDraft ? 'execute_community_model_draft' : 'execute_campaign_broadcast_draft' }}">@csrf<button class="campaign-draft-run" type="submit"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="m8 5 10 7-10 7Z"></path></svg>{{ __('campaigns.detail.interface.executar_agora') }}</button></form>
                            <button class="campaign-draft-remove" type="button" data-draft-delete data-draft-type="{{ $isModelDraft ? 'model_update' : 'broadcast' }}" data-draft-id="{{ $draftId }}" data-draft-title="{{ $draftTitle }}"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M4 7h16M9 7V4h6v3M7 7l1 13h8l1-13M10 11v5M14 11v5"></path></svg>{{ __('campaigns.detail.interface.remover') }}</button>
                        </div>
                    </li>
                @endforeach
            </ol>
        @endif
    </section>
</dialog>

<dialog class="confirm-dialog campaign-detail-dialog campaign-draft-delete-dialog" id="campaign-draft-delete-dialog" aria-labelledby="campaign-draft-delete-title">
    <form method="post"><p class="dashboard-kicker">{{ __('campaigns.detail.interface.remover_rascunho') }}</p><h2 id="campaign-draft-delete-title">{{ __('campaigns.detail.interface.remover_este_rascunho') }}</h2><p>{{ __('campaigns.detail.interface.ele_sera_apagado_somente_do_painel_e_nao_podera_ser_recupera') }}</p><section class="campaign-safe-note is-warning"><span aria-hidden="true">!</span><p><strong data-draft-delete-name>{{ __('campaigns.detail.interface.rascunho_selecionado') }}</strong><small>{{ __('campaigns.detail.interface.nenhuma_alteracao_sera_enviada_ao_whatsapp') }}</small></p></section><input type="hidden" name="draft_id" value="" data-draft-delete-id><input type="hidden" name="action" value="delete_campaign_broadcast_draft" data-draft-delete-action>@csrf<div class="confirm-actions"><button class="confirm-cancel" type="button" data-dialog-close>{{ __('common.cancel') }}</button><button class="confirm-delete" type="submit">{{ __('campaigns.detail.interface.remover_rascunho') }}</button></div></form>
</dialog>
