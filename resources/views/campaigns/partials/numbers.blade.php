<dialog class="confirm-dialog campaign-whatsapp-remove-dialog" data-campaign-whatsapp-remove-dialog aria-labelledby="campaign-whatsapp-remove-title">
    <form method="post">
        <h2 id="campaign-whatsapp-remove-title">{{ __('campaigns.detail.interface.remover_este_numero') }}</h2>
        <p><strong data-campaign-whatsapp-remove-name></strong> {{ __('campaigns.detail.interface.deixara_de_executar_as_acoes_desta_campanha_a_conta_continua') }}</p>
        <input type="hidden" name="action" value="remove_campaign_whatsapp_account">
        <input type="hidden" name="whatsapp_account_id" data-campaign-whatsapp-remove-id>
        @csrf
        <div class="confirm-actions"><button class="confirm-cancel" type="button" data-campaign-whatsapp-remove-cancel>{{ __('common.cancel') }}</button><button data-busy-label="{{ __('common.feedback.actions.removing') }}" class="confirm-delete" type="submit">{{ __('campaigns.detail.interface.remover_da_campanha') }}</button></div>
    </form>
</dialog>

@include('campaigns.partials.contacts-manager')
