<dialog class="client-dialog campaign-detail-dialog community-instance-dialog" id="community-instance-dialog">
    <form method="post" enctype="multipart/form-data"><button class="dialog-close" type="button" data-dialog-close aria-label="{{ __('common.close') }}">×</button><header class="community-instance-dialog-header"><p class="dashboard-kicker">{{ __('campaigns.detail.interface.comunidade_individual') }}</p><h2><span>{{ __('common.edit') }}</span><strong data-community-instance-title-name></strong><em data-community-instance-sequence></em></h2><p>{{ __('campaigns.detail.interface.personalize_esta_comunidade_no_whatsapp_sem_alterar_o_modelo') }}</p></header><section class="community-instance-scope"><span aria-hidden="true">◎</span><div><strong>{{ __('campaigns.detail.interface.alteracao_isolada') }}</strong><small>{{ __('campaigns.detail.interface.as_configuracoes_do_modelo_e_das_outras_comunidades_permanec') }}</small></div></section><div class="community-instance-fields"><label class="field"><span>{{ __('campaigns.detail.interface.nome_da_comunidade') }}</span><input type="text" name="community_name" required minlength="2" maxlength="120" autocomplete="off" data-community-instance-name><small>{{ __('campaigns.detail.interface.o_numero_desta_comunidade_e_preservado_automaticamente') }}</small></label><label class="field community-instance-description"><span>{{ __('campaigns.detail.interface.descricao') }} <em>{{ __('campaigns.image.optional') }}</em></span><textarea name="community_description" maxlength="1000" placeholder="{{ __('campaigns.detail.interface.explique_o_proposito_desta_comunidade') }}" data-community-instance-description></textarea><small>{{ __('campaigns.detail.interface.ate_1_000_caracteres') }}</small></label></div><section class="profile-photo-field campaign-photo-field community-instance-upload" aria-labelledby="community-instance-image-label"><div><strong id="community-instance-image-label">{{ __('campaigns.detail.interface.capa_da_comunidade') }} <em>{{ __('campaigns.image.optional') }}</em></strong><small>{{ __('campaigns.detail.interface.envie_uma_imagem_apenas_se_quiser_substituir_a_capa_atual_de') }}</small></div><input id="campaign-community-instance-image-input" class="profile-picture-input" type="file" name="community_image" accept="image/jpeg,image/png,image/webp" data-community-image-input><label class="profile-upload-dropzone" for="campaign-community-instance-image-input" data-community-image-dropzone><span class="profile-upload-icon" aria-hidden="true">↑</span><span class="profile-upload-copy"><strong data-community-image-title>{{ __('campaigns.detail.interface.substituir_capa_desta_comunidade') }}</strong><small data-community-image-name>{{ __('campaigns.image.types') }}</small></span><span class="profile-upload-action">{{ __('campaigns.actions.choose') }}</span></label></section><input type="hidden" name="community_instance_id" value="" data-community-instance-id><input type="hidden" name="action" value="save_community_instance">@csrf<div class="dialog-actions"><button class="confirm-cancel" type="button" data-dialog-close>{{ __('common.cancel') }}</button><button class="client-add-button" type="submit">{{ __('common.save_changes') }}</button></div></form>
</dialog>

<dialog class="confirm-dialog campaign-detail-dialog community-instance-remove-dialog" id="community-instance-remove-dialog" aria-labelledby="community-instance-remove-title">
    <form method="post">
        <button class="dialog-close" type="button" data-dialog-close aria-label="{{ __('common.close') }}">×</button>
        <p class="dashboard-kicker">{{ __('campaigns.detail.interface.remover_da_campanha') }}</p>
        <h2 id="community-instance-remove-title">{{ __('campaigns.detail.interface.remover_esta_comunidade') }}</h2>
        <p>{{ __('campaigns.detail.interface.esta_acao_remove_somente_o_vinculo_desta_comunidade_com_a_ca') }}</p>
        <section class="community-instance-remove-note"><span aria-hidden="true"><svg viewBox="0 0 24 24"><path d="M12 8v4M12 16h.01"></path><circle cx="12" cy="12" r="9"></circle></svg></span><div><strong data-community-instance-remove-name>{{ __('campaigns.detail.feedback.comunidade_selecionada_2') }}</strong><small>{{ __('campaigns.detail.interface.a_comunidade_continuara_existindo_no_whatsapp_para_apaga_la') }}</small></div></section>
        <div class="field" data-primary-replacement hidden>
            <label for="primary-community-replacement">{{ __('campaigns.detail.interface.primary_replacement_label') }}</label>
            <select id="primary-community-replacement" name="replacement_community_instance_id" data-primary-replacement-select disabled>
                <option value="">{{ __('campaigns.detail.interface.primary_replacement_choose') }}</option>
                @foreach ($communityInstances as $candidate)
                    @if (in_array((string) ($candidate['status'] ?? ''), ['active', 'full'], true) && (string) ($candidate['community_jid'] ?? '') !== '')
                        <option value="{{ (int) $candidate['id'] }}">{{ (string) $candidate['community_name'] }}</option>
                    @endif
                @endforeach
            </select>
            <small>{{ __('campaigns.detail.interface.primary_replacement_help') }}</small>
            <small data-primary-replacement-empty hidden>{{ __('campaigns.detail.interface.primary_replacement_none') }}</small>
        </div>
        <input type="hidden" name="community_instance_id" value="" data-community-instance-remove-id>
        <input type="hidden" name="action" value="remove_community_from_campaign">
        @csrf
        <div class="confirm-actions"><button class="confirm-cancel" type="button" data-dialog-close>{{ __('common.cancel') }}</button><button class="confirm-danger" type="submit" data-primary-replacement-submit>{{ __('campaigns.detail.interface.confirmar_remocao_da_campanha') }}</button></div>
    </form>
</dialog>
