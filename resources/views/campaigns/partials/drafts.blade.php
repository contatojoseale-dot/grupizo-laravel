<dialog class="client-dialog campaign-detail-dialog campaign-drafts-dialog" id="campaign-drafts-dialog" aria-labelledby="campaign-drafts-title">
    <section>
        <button class="dialog-close" type="button" data-dialog-close aria-label="{{ __('common.close') }}">×</button>
        <header class="campaign-drafts-header">
            <div>
                <span class="campaign-drafts-count">{{ trans_choice('campaigns.detail.counts.saved_items', count($draftEntries)) }}</span>
            </div>
            <h2 id="campaign-drafts-title">{{ __('campaigns.detail.interface.central_de_rascunhos') }}</h2>
            <p>{{ __('campaigns.detail.interface.revise_o_conteudo_e_escolha_quando_ele_deve_seguir_para_o_wh') }}</p>
        </header>
        @if ($draftEntries === [])
            <div class="campaign-schedules-empty"><strong>{{ __('campaigns.detail.interface.nenhum_rascunho_salvo') }}</strong><p>{{ __('campaigns.detail.interface.salve_um_disparo_ou_uma_atualizacao_do_modelo_para_revisar_e') }}</p></div>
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
                        <span class="campaign-draft-icon{{ ($draftHasImage || $draftHasAudio) ? ' is-media' : '' }}" aria-hidden="true"><x-lucide-file-text /></span>
                        <div class="campaign-draft-content">
                            <div class="campaign-draft-eyebrow"><small>{{ $isModelDraft ? __('campaigns.detail.feedback.modelo_de_comunidade') : __('campaigns.detail.feedback.disparo_em_massa') }}</small><time datetime="{{ (string) ($draft['created_at'] ?? '') }}">{{ __('campaigns.detail.drafts.saved_at', ['date' => $draftCreatedAt !== '' ? $draftCreatedAt : __('campaigns.detail.feedback.data_indisponivel')]) }}</time></div>
                            <h3>{{ $draftTitle }}</h3>
                            @if ($isModelDraft && $draftMessage !== '')<p>{{ $draftMessage }}</p>@endif
                            <div class="campaign-draft-meta">
                                <span><x-lucide-users aria-hidden="true" />{{ trans_choice('campaigns.detail.counts.communities', $draftTargets) }}</span>
                                <span><x-lucide-shield-check aria-hidden="true" />{{ $draftState }}</span>
                                @if ($draftHasImage)<span><x-lucide-image aria-hidden="true" />{{ __('campaigns.detail.interface.com_imagem') }}</span>@endif
                                @if ($draftHasAudio)<span><x-lucide-music aria-hidden="true" />{{ __('campaigns.detail.feedback.mensagem_de_voz') }}</span>@endif
                            </div>
                        </div>
                        <div class="campaign-draft-actions">
                            @if ($isModelDraft)
                                <button class="campaign-draft-edit" type="button" data-model-edit-draft data-draft-id="{{ $draftId }}" data-draft-name="{{ (string) ($draft['model_name'] ?? '') }}" data-draft-description="{{ (string) ($draft['model_description'] ?? '') }}" data-draft-has-image="{{ $draftHasImage ? 'true' : 'false' }}" data-draft-general-chat="{{ (int) ($draft['general_chat_enabled'] ?? 0) === 1 ? 'true' : 'false' }}"><x-lucide-pencil aria-hidden="true" />{{ __('common.edit') }}</button>
                            @else
                                <button class="campaign-draft-edit" type="button" data-broadcast-load-draft data-open-from-draft-center data-draft-id="{{ $draftId }}" data-draft-has-image="{{ $draftHasImage ? 'true' : 'false' }}" data-draft-has-audio="{{ $draftHasAudio ? 'true' : 'false' }}" data-draft-audio-url="{{ $draftHasAudio ? route('campaigns.broadcast-audio', ['campaign' => $campaignId, 'broadcast' => $draftId]) : '' }}" data-draft-disable-replies="{{ $draftInteractionsBlocked ? 'true' : 'false' }}" data-draft-message="{{ (string) ($draft['message_text'] ?? '') }}" data-draft-targets="{{ $draftTargetIds }}"><x-lucide-pencil aria-hidden="true" />{{ __('common.edit') }}</button>
                            @endif
                            <form method="post"><input type="hidden" name="draft_id" value="{{ $draftId }}"><input type="hidden" name="action" value="{{ $isModelDraft ? 'execute_community_model_draft' : 'execute_campaign_broadcast_draft' }}">@csrf<button data-busy-label="{{ __('common.feedback.actions.running') }}" class="campaign-draft-run" type="submit"><x-lucide-play aria-hidden="true" />{{ __('campaigns.detail.interface.executar_agora') }}</button></form>
                            <button class="campaign-draft-remove" type="button" data-draft-delete data-draft-type="{{ $isModelDraft ? 'model_update' : 'broadcast' }}" data-draft-id="{{ $draftId }}" data-draft-title="{{ $draftTitle }}"><x-lucide-trash-2 aria-hidden="true" />{{ __('campaigns.detail.interface.remover') }}</button>
                        </div>
                    </li>
                @endforeach
            </ol>
        @endif
    </section>
</dialog>

<dialog class="confirm-dialog campaign-detail-dialog campaign-draft-delete-dialog" id="campaign-draft-delete-dialog" aria-labelledby="campaign-draft-delete-title">
    <form method="post"><h2 id="campaign-draft-delete-title">{{ __('campaigns.detail.interface.remover_este_rascunho') }}</h2><p>{{ __('campaigns.detail.interface.ele_sera_apagado_somente_do_painel_e_nao_podera_ser_recupera') }}</p><section class="campaign-safe-note is-warning"><span aria-hidden="true"><x-lucide-triangle-alert class="note-icon" /></span><p><strong data-draft-delete-name>{{ __('campaigns.detail.interface.rascunho_selecionado') }}</strong><small>{{ __('campaigns.detail.interface.nenhuma_alteracao_sera_enviada_ao_whatsapp') }}</small></p></section><input type="hidden" name="draft_id" value="" data-draft-delete-id><input type="hidden" name="action" value="delete_campaign_broadcast_draft" data-draft-delete-action>@csrf<div class="confirm-actions"><button class="confirm-cancel" type="button" data-dialog-close>{{ __('common.cancel') }}</button><button data-busy-label="{{ __('common.feedback.actions.removing') }}" class="confirm-delete" type="submit">{{ __('campaigns.detail.interface.remover_rascunho') }}</button></div></form>
</dialog>
