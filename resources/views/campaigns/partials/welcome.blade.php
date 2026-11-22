<dialog class="client-dialog campaign-detail-dialog welcome-automation-dialog" id="welcome-dialog">
    <form method="post" enctype="multipart/form-data" data-welcome-automation-form>
        <button class="dialog-close" type="button" data-dialog-close aria-label="{{ __('common.close') }}">×</button>
        <header class="welcome-automation-header">
            <p class="dashboard-kicker">{{ __('campaigns.detail.interface.automacao_de_boas_vindas') }}</p>
            <h2>{{ __('campaigns.detail.interface.receba_cada_pessoa_no_momento_certo') }}</h2>
            <p>{{ __('campaigns.detail.interface.escolha_os_gatilhos_e_escreva_uma_mensagem_com_previa_fiel_a') }}</p>
        </header>
        <ol class="welcome-automation-progress" aria-label="{{ __('campaigns.detail.interface.etapas_da_automacao') }}">
            <li data-welcome-progress="delivery"><b>1</b><span>{{ __('campaigns.detail.interface.gatilhos') }}</span></li>
            <li data-welcome-progress="private"><b>2</b><span>{{ __('campaigns.detail.interface.privado') }}</span></li>
            <li data-welcome-progress="full"><b>3</b><span>{{ __('campaigns.detail.interface.canal') }}</span></li>
        </ol>

        <section class="welcome-automation-step" data-welcome-step="delivery">
            <div class="welcome-automation-step-heading">
                <div><p data-welcome-stage-copy>{{ __('campaigns.detail.interface.etapa_1_de_2') }}</p><h3>{{ __('campaigns.detail.interface.quando_a_mensagem_deve_ser_enviada') }}</h3></div>
                <span>{{ __('campaigns.detail.interface.voce_pode_ativar_as_duas_opcoes') }}</span>
            </div>
            <div class="welcome-delivery-options">
                <label class="welcome-delivery-option{{ $welcomePrivateEnabled ? ' is-selected' : '' }}">
                    <input type="checkbox" name="welcome_private_enabled" value="1"{{ $welcomePrivateEnabled ? ' checked' : '' }} data-welcome-delivery="private">
                    <span class="welcome-delivery-icon" aria-hidden="true"><svg viewBox="0 0 24 24"><path d="M20 11.5a7.5 7.5 0 0 1-11.3 6.5L4 20l1.8-4.7A7.5 7.5 0 1 1 20 11.5Z"></path><path d="M9 11.5h.01M12 11.5h.01M15 11.5h.01"></path></svg></span>
                    <span><strong>{{ __('campaigns.detail.interface.mensagem_no_privado') }}</strong><small>{{ __('campaigns.detail.interface.envia_assim_que_uma_pessoa_entrar_em_uma_comunidade_da_campa') }}</small></span>
                    <b>{{ __('campaigns.detail.interface.entrada') }}</b>
                </label>
                <label class="welcome-delivery-option{{ $welcomeFullEnabled ? ' is-selected' : '' }}">
                    <input type="checkbox" name="welcome_full_enabled" value="1"{{ $welcomeFullEnabled ? ' checked' : '' }} data-welcome-delivery="full">
                    <span class="welcome-delivery-icon is-channel" aria-hidden="true"><svg viewBox="0 0 24 24"><path d="M5 7.5h14v10H5z"></path><path d="m8 11 4 2.5 4-2.5M8 4.5h8"></path></svg></span>
                    <span><strong>{{ __('campaigns.detail.interface.canal_de_avisos_ao_lotar') }}</strong><small>{{ __('campaigns.detail.welcome.full_capacity', ['count' => $communityCapacity]) }}</small></span>
                    <b>{{ __('campaigns.detail.interface.lotacao') }}</b>
                </label>
            </div>
            <aside class="welcome-automation-note"><span>i</span><p>{{ __('campaigns.detail.interface.o_limite_usado_e_o_definido_nas_configuracoes_da_campanha_de') }}</p></aside>
            <footer class="welcome-automation-footer"><button class="confirm-cancel" type="button" data-dialog-close>{{ __('common.cancel') }}</button><button class="client-add-button" type="button" data-welcome-next>{{ __('common.continue') }}</button></footer>
        </section>

        <section class="welcome-automation-step" data-welcome-step="private" hidden>
            <div class="welcome-automation-step-heading">
                <div><p data-welcome-stage-copy>{{ __('campaigns.detail.interface.etapa_2_de_2') }}</p><h3>{{ __('campaigns.detail.interface.mensagem_para_o_privado') }}</h3><small>{{ __('campaigns.detail.interface.ela_sera_enviada_a_cada_pessoa_que_entrar_em_uma_comunidade') }}</small></div>
                <span class="welcome-character-count"><b data-welcome-message-count="private">{{ mb_strlen($welcomePrivateMessage) }}</b> / 4000</span>
            </div>
            <div class="welcome-automation-composer-layout">
                <div class="welcome-automation-composer">
                    <div class="campaign-broadcast-toolbar" aria-label="{{ __('campaigns.detail.interface.formatacao_da_mensagem') }}">
                        <button type="button" data-welcome-format="bold" aria-label="{{ __('campaigns.detail.interface.negrito') }}"><b>B</b></button><button type="button" data-welcome-format="italic" aria-label="{{ __('campaigns.detail.interface.italico') }}"><i>I</i></button><button type="button" data-welcome-format="strike" aria-label="{{ __('campaigns.detail.interface.tachado') }}"><s>S</s></button><button type="button" data-welcome-format="mono" aria-label="{{ __('campaigns.detail.interface.monoespacado') }}"><code>&lt;/&gt;</code></button><span></span><button type="button" data-welcome-format="bullet">{{ __('campaigns.detail.interface.lista') }}</button>
                    </div>
                    <label class="field welcome-automation-message-field"><span>{{ __('campaigns.detail.interface.mensagem_privada') }} <em>{{ __('campaigns.image.optional') }}</em></span><textarea name="welcome_private_message" maxlength="4000" placeholder="{{ __('campaigns.detail.interface.ex_ola_que_bom_ter_voce_por_aqui_acompanhe_os_avisos_para_na') }}" data-welcome-message="private">{{ $welcomePrivateMessage }}</textarea><small>{{ __('campaigns.detail.interface.use_a_marcacao_do_whatsapp_ou_os_atalhos_acima_para_formatar') }}</small></label>
                    <section class="campaign-message-media-field" aria-labelledby="welcome-private-image-label"><div><strong id="welcome-private-image-label">{{ __('campaigns.detail.interface.imagem') }} <em>{{ __('campaigns.image.optional') }}</em></strong><small>{{ __('campaigns.detail.interface.envie_uma_imagem_sozinha_ou_com_uma_legenda') }}</small></div><input id="welcome-private-image-input" class="profile-picture-input" type="file" name="welcome_private_image" accept="image/jpeg,image/png,image/webp" data-welcome-image-input="private" data-welcome-existing-image="{{ $welcomePrivateImagePath !== null ? 'true' : 'false' }}"><label class="profile-upload-dropzone" for="welcome-private-image-input" data-welcome-image-dropzone="private"><span class="profile-upload-icon" aria-hidden="true">↑</span><span class="profile-upload-copy"><strong data-welcome-image-title="private">{{ $welcomePrivateImagePath !== null ? __('campaigns.image.replace') : __('campaigns.image.add') }}</strong><small data-welcome-image-name="private">{{ $welcomePrivateImagePath !== null ? __('campaigns.detail.feedback.uma_imagem_ja_esta_configurada') : __('campaigns.image.types') }}</small></span><span class="profile-upload-action">{{ __('campaigns.actions.choose') }}</span></label></section>
                </div>
                @php $whatsappPreview = [
                    'prefix' => 'welcome-automation-phone',
                    'label' => __('campaigns.detail.feedback.previa_da_mensagem_privada_no_whatsapp'),
                    'avatar' => 'G',
                    'title' => __('campaigns.detail.preview.you'),
                    'subtitle' => __('campaigns.detail.preview.private_message'),
                    'chatAttributes' => ['data-welcome-preview-chat' => 'private'],
                    'mediaAttributes' => ['data-welcome-preview-image' => 'private'],
                    'textAttributes' => ['data-welcome-preview-text' => 'private'],
                    'timeAttributes' => ['data-welcome-preview-time' => true],
                    'day' => __('campaigns.detail.preview.today'),
                    'footer' => __('campaigns.detail.preview.message'),
                ]; @endphp
<x-whatsapp-preview :config="$whatsappPreview" />
            </div>
            <footer class="welcome-automation-footer"><button class="confirm-cancel" type="button" data-welcome-back>{{ __('common.back') }}</button><button class="client-add-button" type="button" data-welcome-next>{{ __('common.continue') }}</button></footer>
        </section>

        <section class="welcome-automation-step" data-welcome-step="full" hidden>
            <div class="welcome-automation-step-heading">
                <div><p data-welcome-stage-copy>{{ __('campaigns.detail.interface.etapa_2_de_2') }}</p><h3>{{ __('campaigns.detail.interface.mensagem_para_o_canal_de_avisos') }}</h3><small>{{ __('campaigns.detail.welcome.full_description', ['count' => $communityCapacity]) }}</small></div>
                <span class="welcome-character-count"><b data-welcome-message-count="full">{{ mb_strlen($welcomeFullMessage) }}</b> / 4000</span>
            </div>
            <div class="welcome-automation-composer-layout">
                <div class="welcome-automation-composer">
                    <div class="campaign-broadcast-toolbar" aria-label="{{ __('campaigns.detail.interface.formatacao_da_mensagem') }}">
                        <button type="button" data-welcome-format="bold" aria-label="{{ __('campaigns.detail.interface.negrito') }}"><b>B</b></button><button type="button" data-welcome-format="italic" aria-label="{{ __('campaigns.detail.interface.italico') }}"><i>I</i></button><button type="button" data-welcome-format="strike" aria-label="{{ __('campaigns.detail.interface.tachado') }}"><s>S</s></button><button type="button" data-welcome-format="mono" aria-label="{{ __('campaigns.detail.interface.monoespacado') }}"><code>&lt;/&gt;</code></button><span></span><button type="button" data-welcome-format="bullet">{{ __('campaigns.detail.interface.lista') }}</button>
                    </div>
                    <label class="field welcome-automation-message-field"><span>{{ __('campaigns.detail.interface.mensagem_no_canal_de_avisos') }} <em>{{ __('campaigns.image.optional') }}</em></span><textarea name="welcome_full_message" maxlength="4000" placeholder="{{ __('campaigns.detail.interface.ex_esta_comunidade_chegou_ao_limite_em_breve_abriremos_uma_n') }}" data-welcome-message="full">{{ $welcomeFullMessage }}</textarea><small>{{ __('campaigns.detail.interface.use_a_marcacao_do_whatsapp_ou_os_atalhos_acima_para_formatar') }}</small></label>
                    <section class="campaign-message-media-field" aria-labelledby="welcome-full-image-label"><div><strong id="welcome-full-image-label">{{ __('campaigns.detail.interface.imagem') }} <em>{{ __('campaigns.image.optional') }}</em></strong><small>{{ __('campaigns.detail.interface.envie_uma_imagem_sozinha_ou_com_uma_legenda') }}</small></div><input id="welcome-full-image-input" class="profile-picture-input" type="file" name="welcome_full_image" accept="image/jpeg,image/png,image/webp" data-welcome-image-input="full" data-welcome-existing-image="{{ $welcomeFullImagePath !== null ? 'true' : 'false' }}"><label class="profile-upload-dropzone" for="welcome-full-image-input" data-welcome-image-dropzone="full"><span class="profile-upload-icon" aria-hidden="true">↑</span><span class="profile-upload-copy"><strong data-welcome-image-title="full">{{ $welcomeFullImagePath !== null ? __('campaigns.image.replace') : __('campaigns.image.add') }}</strong><small data-welcome-image-name="full">{{ $welcomeFullImagePath !== null ? __('campaigns.detail.feedback.uma_imagem_ja_esta_configurada') : __('campaigns.image.types') }}</small></span><span class="profile-upload-action">{{ __('campaigns.actions.choose') }}</span></label></section>
                    <label class="campaign-consent campaign-broadcast-consent campaign-broadcast-protection"><i class="campaign-broadcast-protection-icon" aria-hidden="true"><svg viewBox="0 0 24 24"><path d="M12 3.5 19 6v5.2c0 4.45-2.92 7.98-7 9.3-4.08-1.32-7-4.85-7-9.3V6l7-2.5Z"></path><path d="m9.4 11.9 1.65 1.65 3.55-3.7"></path></svg></i><span><strong>{{ __('campaigns.detail.interface.bloquear_respostas_e_reacoes') }}</strong><small>{{ __('campaigns.detail.interface.publica_este_aviso_sem_os_recursos_de_interacao_quando_o_wha') }}</small></span><input type="checkbox" name="welcome_full_disable_replies" value="1"{{ $welcomeFullDisableReplies ? ' checked' : '' }}></label>
                </div>
                @php $whatsappPreview = [
            'prefix' => 'welcome-automation-phone',
            'label' => __('campaigns.detail.feedback.previa_da_mensagem_no_canal_de_avisos'),
            'avatar' => 'A',
            'avatarClass' => 'is-channel',
            'title' => __('campaigns.detail.feedback.canal_de_avisos'),
            'subtitle' => __('campaigns.detail.feedback.comunidade_grupizo'),
            'chatAttributes' => ['data-welcome-preview-chat' => 'full'],
            'mediaAttributes' => ['data-welcome-preview-image' => 'full'],
            'textAttributes' => ['data-welcome-preview-text' => 'full'],
            'timeAttributes' => ['data-welcome-preview-time' => true],
            'day' => __('campaigns.detail.preview.today'),
            'footer' => __('campaigns.detail.preview.message'),
        ]; @endphp
<x-whatsapp-preview :config="$whatsappPreview" />
            </div>
            <footer class="welcome-automation-footer"><button class="confirm-cancel" type="button" data-welcome-back>{{ __('common.back') }}</button><button class="client-add-button" type="submit" data-welcome-submit>{{ __('campaigns.detail.interface.salvar_automacao') }}</button></footer>
        </section>
        <input type="hidden" name="action" value="save_welcome_message">
        @csrf
    </form>
</dialog>
