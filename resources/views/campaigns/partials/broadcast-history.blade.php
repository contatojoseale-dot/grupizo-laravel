<dialog
    class="client-dialog campaign-detail-dialog campaign-polls-dialog campaign-broadcasts-dialog"
    id="campaign-broadcasts-dialog"
    data-broadcasts-url="{{ route('campaigns.broadcasts', ['campaign' => $campaignId]) }}"
    data-loading="{{ __('campaigns.detail.interface.broadcasts_loading') }}" data-empty="{{ __('campaigns.detail.interface.broadcasts_empty') }}" data-error="{{ __('campaigns.detail.interface.broadcasts_error') }}"
    data-summary-one="{{ __('campaigns.detail.interface.broadcasts_summary_one') }}" data-summary-other="{{ __('campaigns.detail.interface.broadcasts_summary_other') }}"
    data-type-text="{{ __('campaigns.detail.interface.broadcast_type_text') }}" data-type-image="{{ __('campaigns.detail.interface.broadcast_type_image') }}" data-type-audio="{{ __('campaigns.detail.interface.broadcast_type_audio') }}"
    data-untitled="{{ __('campaigns.detail.interface.broadcast_untitled') }}" data-sent="{{ __('campaigns.detail.interface.broadcast_sent') }}" data-previous="{{ __('campaigns.detail.interface.anterior') }}" data-next="{{ __('campaigns.detail.interface.proxima') }}"
    data-detail-url="{{ route('campaigns.broadcast', ['campaign' => $campaignId]) }}" data-csrf="{{ csrf_token() }}"
    data-broadcast-actions="{{ __('campaigns.detail.interface.broadcast_actions') }}" data-broadcast-audio-label="{{ __('campaigns.detail.interface.broadcast_audio_label') }}" data-broadcast-view="{{ __('campaigns.detail.interface.broadcast_view') }}" data-broadcast-revoke="{{ __('campaigns.detail.interface.broadcast_revoke') }}" data-broadcast-revoke-done="{{ __('campaigns.detail.interface.broadcast_revoke_done') }}" data-broadcast-revoke-partial="{{ __('campaigns.detail.interface.broadcast_revoke_partial') }}" data-broadcast-revoke-unavailable="{{ __('campaigns.detail.interface.broadcast_revoke_unavailable') }}" data-broadcast-revoke-failed="{{ __('campaigns.detail.interface.broadcast_revoke_failed') }}" data-broadcast-revoked="{{ __('campaigns.detail.interface.broadcast_revoked') }}" data-broadcast-loading-detail="{{ __('campaigns.detail.interface.broadcast_loading_detail') }}" data-broadcast-target-sent="{{ __('campaigns.detail.interface.broadcast_target_sent') }}" data-broadcast-target-failed="{{ __('campaigns.detail.interface.broadcast_target_failed') }}" data-broadcast-target-pending="{{ __('campaigns.detail.interface.broadcast_target_pending') }}" data-broadcast-target-revoked="{{ __('campaigns.detail.interface.broadcast_target_revoked') }}" data-broadcast-target-unconfirmed="{{ __('campaigns.detail.interface.broadcast_target_unconfirmed') }}" data-broadcast-retry="{{ __('campaigns.detail.interface.broadcast_retry') }}" data-broadcast-retry-text="{{ __('campaigns.detail.interface.broadcast_retry_text') }}" data-broadcast-retry-unavailable="{{ __('campaigns.detail.interface.broadcast_retry_unavailable') }}" data-broadcast-retry-failed="{{ __('campaigns.detail.interface.broadcast_retry_failed') }}" data-poll-actions="{{ __('campaigns.detail.interface.poll_actions') }}" data-poll-view-results="{{ __('campaigns.detail.interface.poll_view_results') }}" data-poll-revoke-title="{{ __('campaigns.detail.interface.poll_revoke_title') }}" data-poll-revoke-text="{{ __('campaigns.detail.interface.poll_revoke_text') }}" data-poll-revoke-unavailable="{{ __('campaigns.detail.interface.poll_revoke_unavailable') }}" data-broadcast-revoke-title="{{ __('campaigns.detail.interface.broadcast_revoke_title') }}" data-broadcast-revoke-text="{{ __('campaigns.detail.interface.broadcast_revoke_text') }}"
>
    <section class="campaign-polls-shell">
        <button class="dialog-close" type="button" data-dialog-close aria-label="{{ __('common.close') }}">×</button>
        <div data-broadcasts-list-view>
        <header class="campaign-polls-header">
            <div><p class="dashboard-kicker">{{ __('campaigns.detail.interface.broadcasts_kicker') }}</p><h2>{{ __('campaigns.detail.interface.broadcasts_title') }}</h2><p>{{ __('campaigns.detail.interface.broadcasts_description') }}</p></div>
            <button class="client-add-button campaign-polls-create" type="button" data-dialog-open="campaign-broadcast-dialog" data-broadcast-create><span aria-hidden="true">＋</span>{{ __('campaigns.detail.interface.new_broadcast') }}</button>
        </header>
        <div class="campaign-polls-summary" data-broadcasts-summary aria-live="polite"></div>
        <div class="campaign-polls-list" data-broadcasts-list></div>
        <div class="campaign-polls-state" data-broadcasts-state role="status" aria-live="polite">{{ __('campaigns.detail.interface.broadcasts_loading') }}</div>
        <nav class="campaign-polls-pagination" data-broadcasts-pagination hidden></nav>
        </div>
        <div class="campaign-broadcast-detail" data-broadcast-detail-view hidden>
            <header class="campaign-poll-detail-header">
                <button class="campaign-poll-back" type="button" data-broadcast-back><span aria-hidden="true">←</span>{{ __('campaigns.detail.interface.broadcast_back') }}</button>
                <div class="campaign-poll-detail-actions"><button class="profile-number-button campaign-broadcast-retry" type="button" data-broadcast-retry hidden>{{ __('campaigns.detail.interface.broadcast_retry') }}</button><button class="confirm-cancel campaign-broadcast-revoke" type="button" data-broadcast-revoke hidden>{{ __('campaigns.detail.interface.broadcast_revoke') }}</button></div>
            </header>
            <div class="campaign-broadcast-detail-body">
                <div class="campaign-broadcast-detail-info">
                    <div class="campaign-broadcast-detail-meta" data-broadcast-detail-meta></div>
                    <p class="campaign-broadcast-detail-note" data-broadcast-detail-note hidden></p>
                    <audio class="campaign-broadcast-detail-audio" controls preload="none" data-broadcast-detail-audio hidden></audio>
                    <h3>{{ __('campaigns.detail.interface.broadcast_deliveries') }}</h3>
                    <ul class="campaign-broadcast-detail-targets" data-broadcast-detail-targets></ul>
                </div>
                @php $whatsappPreview = [
                    'prefix' => 'campaign-broadcast-phone',
                    'label' => __('campaigns.detail.feedback.previa_da_mensagem_no_whatsapp'),
                    'avatar' => 'G',
                    'title' => __('campaigns.detail.feedback.comunidades_grupizo'),
                    'subtitle' => __('campaigns.detail.preview.online'),
                    'placeholder' => '',
                    'time' => '--:--',
                    'day' => __('campaigns.detail.preview.today'),
                    'footer' => __('campaigns.detail.preview.message'),
                    'mediaAttributes' => ['data-broadcast-detail-image' => true],
                    'voiceAttributes' => ['data-broadcast-detail-voice' => true],
                    'textAttributes' => ['data-broadcast-detail-text' => true],
                    'timeAttributes' => ['data-broadcast-detail-time' => true],
                ]; @endphp
<x-whatsapp-preview :config="$whatsappPreview" />
            </div>
            <div class="campaign-polls-state" data-broadcast-detail-state role="status" aria-live="polite">{{ __('campaigns.detail.interface.broadcast_loading_detail') }}</div>
        </div>
    </section>
</dialog>

<dialog class="confirm-dialog campaign-detail-dialog" id="campaign-broadcast-revoke-dialog" aria-labelledby="campaign-broadcast-revoke-title">
    <form method="dialog">
        <button class="dialog-close" type="button" data-dialog-close aria-label="{{ __('common.close') }}">×</button>
        <p class="dashboard-kicker">{{ __('campaigns.detail.interface.broadcasts_kicker') }}</p>
        <h2 id="campaign-broadcast-revoke-title" data-revoke-title>{{ __('campaigns.detail.interface.broadcast_revoke_title') }}</h2>
        <p data-revoke-text>{{ __('campaigns.detail.interface.broadcast_revoke_text') }}</p>
        <div class="confirm-actions"><button class="confirm-cancel" type="button" data-dialog-close>{{ __('common.cancel') }}</button><button class="client-add-button campaign-broadcast-revoke-confirm" type="button" data-broadcast-revoke-confirm>{{ __('campaigns.detail.interface.broadcast_revoke') }}</button></div>
    </form>
</dialog>

<dialog class="confirm-dialog campaign-detail-dialog" id="campaign-broadcast-retry-dialog" aria-labelledby="campaign-broadcast-retry-title">
    <form method="dialog">
        <button class="dialog-close" type="button" data-dialog-close aria-label="{{ __('common.close') }}">×</button>
        <p class="dashboard-kicker">{{ __('campaigns.detail.interface.broadcasts_kicker') }}</p>
        <h2 id="campaign-broadcast-retry-title">{{ __('campaigns.detail.interface.broadcast_retry_title') }}</h2>
        <p data-retry-text></p>
        <div class="confirm-actions"><button class="confirm-cancel" type="button" data-dialog-close>{{ __('common.cancel') }}</button><button class="client-add-button" type="button" data-broadcast-retry-confirm>{{ __('campaigns.detail.interface.broadcast_retry_confirm') }}</button></div>
    </form>
</dialog>
