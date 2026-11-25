<dialog class="client-dialog campaign-detail-dialog campaign-contacts-manager" id="campaign-contact-sync-dialog" aria-labelledby="campaign-contacts-title" aria-describedby="campaign-contacts-description"{{ session('contact_manager_return') ? ' data-contact-manager-return' : '' }}>
 <section class="campaign-contacts-shell">
  <button class="dialog-close" type="button" data-dialog-close aria-label="{{ __('common.close') }}">×</button>
  <header><h2 id="campaign-contacts-title">{{ __('campaigns.contacts_manager.title') }}</h2><p id="campaign-contacts-description">{{ __('campaigns.contacts_manager.description') }}</p></header>
  <div class="campaign-contacts-body">
   @if ($errors->has('action') && in_array(old('action'), ['sync_campaign_contacts','save_campaign_contact_configuration'], true))<div class="alert alert-error" role="alert">@foreach ($errors->get('action') as $contactError)<p>{{ $contactError }}</p>@endforeach</div>@endif
   @if (is_array($contactSyncResult ?? null))<div class="alert alert-success" role="status"><p>{{ __('campaigns.contacts_manager.result', ['new' => (int)$contactSyncResult['new'],'existing' => (int)$contactSyncResult['updated'],'skipped' => (int)$contactSyncResult['skipped']]) }}</p></div>@endif
   <div class="campaign-contacts-summary">
    <article><span aria-hidden="true"><svg viewBox="0 0 24 24"><circle cx="9" cy="8" r="3"/><path d="M3 20c0-7 12-7 12 0M17 6a3 3 0 0 1 0 6m1 3c3 0 4 3 4 5"/></svg></span><h3>{{ __('campaigns.detail.interface.contatos_salvos') }}</h3><strong>{{ number_format((int)$contactSummary['count'], 0, ',', '.') }}</strong><p>{{ __('campaigns.contacts_manager.in_campaign') }}</p></article>
    <article><span aria-hidden="true"><svg viewBox="0 0 24 24"><path d="M20 7v5h-5M4 17v-5h5M6 8a7 7 0 0 1 12-2l2 3M4 15l2 3a7 7 0 0 0 12-2"/></svg></span><h3>{{ __('campaigns.contacts_manager.automatic') }}</h3><strong class="{{ $contactSummary['automatic_capture'] ? 'is-active' : '' }}">{{ ($contactSummary['automatic_capture'] ? __('campaigns.contacts_manager.active') : __('campaigns.contacts_manager.inactive')) }}</strong><p>{{ ($contactSummary['automatic_capture'] ? __('campaigns.contacts_manager.automatic_on') : __('campaigns.contacts_manager.automatic_off')) }}</p></article>
   </div>
   <p class="campaign-contacts-last-sync">{{ is_string($contactSummary['last_sync_at']) ? __('campaigns.detail.contacts.last_sync', ['date' => date('d/m/Y H:i', strtotime($contactSummary['last_sync_at']))]) : __('campaigns.contacts_manager.never') }}</p>
   <section class="campaign-contacts-manual"><h3>{{ __('campaigns.contacts_manager.save') }}</h3><p>{{ __('campaigns.contacts_manager.manual_description') }}</p>
    <button class="client-add-button" type="button" data-dialog-open="campaign-contact-tag-dialog">{{ __('campaigns.contacts_manager.save') }}</button>
   </section>
   <section class="campaign-contacts-automatic"><div><h3>{{ __('campaigns.contacts_manager.automatic') }}</h3><p>{{ __('campaigns.contacts_manager.configure_description') }}</p></div><button type="button" class="campaign-whatsapp-add-trigger" data-dialog-open="campaign-contact-settings-dialog">⚙ {{ __('campaigns.detail.interface.configurar') }}</button></section>
  </div>
  <footer class="dialog-actions"><button type="button" class="confirm-cancel" data-dialog-close>{{ __('common.close') }}</button></footer>
 </section>
</dialog>
<dialog class="client-dialog campaign-detail-dialog campaign-contacts-manager campaign-contact-tag-dialog" id="campaign-contact-tag-dialog" aria-labelledby="campaign-contact-tag-title">
 <section class="campaign-contacts-shell">
  <button class="dialog-close" type="button" data-dialog-close aria-label="{{ __('common.close') }}">×</button>
  <header><h2 id="campaign-contact-tag-title">{{ __('campaigns.contacts_manager.save') }}</h2></header>
    <form method="post" data-campaign-contact-manual>
        <label class="field"><span>{{ __('campaigns.detail.interface.tag') }} <em>{{ __('campaigns.image.optional') }}</em></span><select name="contact_tag_id"><option value="">{{ __('campaigns.detail.interface.sem_tag') }}</option>@foreach ($contactTags as $contactTag)<option value="{{ (int) $contactTag['id'] }}">{{ (string) $contactTag['name'] }}</option>@endforeach</select></label>
        <button class="campaign-contact-new-tag-toggle" type="button" data-contact-new-tag-toggle>{{ __('campaigns.detail.interface.criar_nova_tag') }}</button>
        <label class="field" data-contact-new-tag-field hidden><span>{{ __('campaigns.detail.interface.nome_da_nova_tag') }}</span><input type="text" name="new_tag_name" maxlength="60" autocomplete="off" placeholder="{{ __('campaigns.detail.interface.ex_lancamento_agosto') }}"></label>
        <input type="hidden" name="action" value="sync_campaign_contacts">@csrf

     <footer class="dialog-actions"><button class="confirm-cancel" type="button" data-dialog-close>{{ __('common.close') }}</button><button class="client-add-button" type="submit" data-contact-sync-submit>{{ __('campaigns.contacts_manager.save') }}</button></footer>
     <p role="status" data-contact-manual-progress hidden>{{ __('campaigns.contacts_manager.processing') }}</p>
    </form>
 </section>
</dialog>
