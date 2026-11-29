<dialog class="client-dialog campaign-detail-dialog campaign-whatsapp-add-dialog" id="campaign-number-progress-dialog" aria-labelledby="number-progress-title">
    <section class="campaign-number-progress-shell">
        <button type="button" class="dialog-close" data-dialog-close aria-label="{{ __('common.close') }}">×</button>
        <header><h2 id="number-progress-title">{{ __('campaigns.number_distribution.progress_title') }}</h2><p>{{ __('campaigns.number_distribution.progress_description') }}</p></header>
        <div class="campaign-whatsapp-add-body">
            <p data-number-progress-count aria-live="polite">0 / —</p>
            <progress data-number-progress-bar max="100" value="0" aria-label="{{ __('campaigns.number_distribution.progress_title') }}"></progress>
            <ol class="campaign-number-progress-steps">
                <li data-number-step="intent">{{ __('campaigns.number_distribution.step_intent') }}</li>
                <li data-number-step="destinations" aria-current="step">{{ __('campaigns.number_distribution.step_destinations') }}</li>
                <li data-number-step="final">{{ __('campaigns.number_distribution.step_final') }}</li>
            </ol>
            <p data-number-progress-message role="status">{{ __('campaigns.number_distribution.progress_wait') }}</p>
        </div>
        <footer class="dialog-actions"><button type="button" class="confirm-cancel" data-dialog-close>{{ __('campaigns.number_distribution.background') }}</button><a class="client-add-button" href="?campaign={{ (int) ($campaignId ?? 0) }}" data-number-progress-done hidden>{{ __('campaigns.number_distribution.return_campaign') }}</a></footer>
    </section>
</dialog>
@php
    $activeCount = count($activeCampaignWhatsappAccounts);
    $isSingleActive = $activeCount === 1;
    $hasMultipleActive = $activeCount >= 2;
    $isEqualMode = $hasMultipleActive && $campaignWhatsappDistributionMode === 'equal';
    $equalIsExact = $activeCount > 0 && 100 % $activeCount === 0;
    $equalRoundedPercent = $activeCount > 0 ? (int) round(100 / $activeCount) : 0;
    $equalShareText = $equalIsExact ? ($equalRoundedPercent . '%') : ('≈ ' . $equalRoundedPercent . '%');
    $initialTotal = (int) $campaignWhatsappWeightTotal;
    $initialStatusState = 'is-valid';
    $initialStatusText = '';
    if ($isEqualMode) {
        $initialStatusText = $equalIsExact
            ? __('campaigns.number_distribution.status_equal_exact', ['percent' => $equalRoundedPercent])
            : __('campaigns.number_distribution.status_equal_approx', ['percent' => $equalRoundedPercent]);
    } elseif ($hasMultipleActive) {
        if ($initialTotal === 100) {
            $initialStatusState = 'is-valid';
            $initialStatusText = __('campaigns.number_distribution.status_complete');
        } elseif ($initialTotal < 100) {
            $initialStatusState = 'is-warning';
            $initialStatusText = __('campaigns.number_distribution.status_remaining', ['percent' => 100 - $initialTotal]);
        } else {
            $initialStatusState = 'is-invalid';
            $initialStatusText = __('campaigns.number_distribution.status_exceeded', ['percent' => $initialTotal - 100]);
        }
    }
@endphp
<dialog class="client-dialog campaign-detail-dialog campaign-whatsapp-accounts-dialog" id="campaign-whatsapp-accounts-dialog" aria-labelledby="campaign-whatsapp-title" aria-describedby="campaign-whatsapp-description">
    <section class="campaign-whatsapp-accounts-shell">
        <button class="dialog-close" type="button" data-dialog-close aria-label="{{ __('common.close') }}">×</button>
        <header class="campaign-whatsapp-accounts-header">
            <h2 id="campaign-whatsapp-title">{{ __('campaigns.number_distribution.title') }}</h2>
            <p id="campaign-whatsapp-description">{{ __('campaigns.number_distribution.description') }}</p>
        </header>
        <div class="campaign-whatsapp-accounts-body">
        <p class="campaign-whatsapp-refresh-note" role="status" data-number-distribution-refresh hidden></p>
        @if ($hasMultipleActive)
            <form id="campaign-whatsapp-weights-form" class="campaign-whatsapp-weights-form" method="post" data-campaign-whatsapp-weights>
                <div class="campaign-whatsapp-weight-summary">
                    <h3>{{ __('campaigns.number_distribution.section') }}</h3>
                    <div class="campaign-whatsapp-section-actions">
                        <button type="button" class="campaign-whatsapp-add-trigger" data-whatsapp-add-open><x-lucide-plus aria-hidden="true" />{{ __('campaigns.number_distribution.add') }}</button>
                    </div>
                </div>
                <fieldset class="campaign-whatsapp-mode-fieldset">
                    <legend>{{ __('campaigns.number_distribution.mode') }}</legend>
                    <div class="campaign-whatsapp-mode-switch">
                        <label class="campaign-whatsapp-mode-option{{ $isEqualMode ? ' is-selected' : '' }}">
                            <input type="radio" name="distribution_mode" value="equal" data-campaign-whatsapp-distribution-mode{{ $isEqualMode ? ' checked' : '' }}>
                            <span>{{ __('campaigns.number_distribution.equal') }}</span>
                        </label>
                        <label class="campaign-whatsapp-mode-option{{ !$isEqualMode ? ' is-selected' : '' }}">
                            <input type="radio" name="distribution_mode" value="custom" data-campaign-whatsapp-distribution-mode{{ !$isEqualMode ? ' checked' : '' }}>
                            <span>{{ __('campaigns.number_distribution.custom') }}</span>
                        </label>
                    </div>
                </fieldset>
                <div class="campaign-whatsapp-account-list" data-mode="{{ $isEqualMode ? 'equal' : 'custom' }}">
                    @foreach ($activeCampaignWhatsappAccounts as $index => $account)
                        @php
                            $campaignAccountName = trim((string) ($account['display_name'] ?? '')) ?: \App\Domain\Phone\PhoneFormatter::display((string) ($account['phone_number'] ?? ''));
                            $campaignAccountConnectionId = (string) ($account['connection_id'] ?? '');
                            $campaignAccountPictureUrl = $profilePictures->publicUrl($campaignAccountConnectionId)
                                ?? '/assets/images/whatsapp-default-avatar.png';
                            $defaultCustomWeight = $isEqualMode
                                ? intdiv(100, $activeCount) + ($index < (100 % $activeCount) ? 1 : 0)
                                : (int) $account['execution_weight'];
                        @endphp
                        <div class="campaign-whatsapp-account-row">
                            <span class="campaign-whatsapp-account-avatar"><img src="{{ $campaignAccountPictureUrl }}" alt="{{ __('campaigns.detail.aria.photo_of', ['name' => $campaignAccountName]) }}" data-campaign-whatsapp-account-avatar data-default-avatar-url="/assets/images/whatsapp-default-avatar.png"></span>
                            <span class="campaign-whatsapp-account-copy"><strong>{{ $campaignAccountName }}@if ((int) ($account['is_primary'] ?? 0) === 1)<em>{{ __('campaigns.detail.interface.principal') }}</em>@endif</strong><small>{{ \App\Domain\Phone\PhoneFormatter::display((string) ($account['phone_number'] ?? '')) }} · {{ (string) ($account['connection_status'] ?? '') === 'connected' ? __('campaigns.detail.interaction.conectado') : __('campaigns.detail.feedback.offline_sera_ignorado_temporariamente') }}</small></span>
                            <span class="campaign-whatsapp-share-pill" data-campaign-whatsapp-equal-share{!! $isEqualMode ? '' : ' hidden' !!}>{{ $equalShareText }}</span>
                            <span class="campaign-whatsapp-account-weight" data-campaign-whatsapp-weight-field{!! $isEqualMode ? ' hidden' : '' !!}><input type="number" name="execution_weights[{{ (int) $account['whatsapp_account_id'] }}]" min="0" max="100" step="1" value="{{ $isEqualMode ? 1 : (int) $account['execution_weight'] }}" data-custom-weight="{{ $defaultCustomWeight }}"{{ $isEqualMode ? ' readonly tabindex="-1"' : '' }} inputmode="numeric" data-campaign-whatsapp-weight aria-label="{{ __('campaigns.detail.aria.percent_of', ['name' => $campaignAccountName]) }}"><b>%</b></span>
                            <button class="campaign-whatsapp-account-remove" type="button" data-campaign-whatsapp-remove-open data-account-id="{{ (int) $account['whatsapp_account_id'] }}" data-account-name="{{ $campaignAccountName }}" aria-label="{{ __('campaigns.detail.aria.remove_account', ['name' => $campaignAccountName]) }}"><x-lucide-trash-2 aria-hidden="true" /></button>
                        </div>
                    @endforeach
                </div>
                <div class="campaign-whatsapp-status-bar {{ $initialStatusState }}" data-campaign-whatsapp-weight-status role="status" aria-live="polite" aria-atomic="true">
                    <span class="campaign-whatsapp-status-dot" aria-hidden="true"></span>
                    <span class="campaign-whatsapp-status-message" data-campaign-whatsapp-status-message>{{ $initialStatusText }}</span>
                    <strong class="campaign-whatsapp-status-total" data-campaign-whatsapp-weight-total{!! $isEqualMode ? ' hidden' : '' !!}>{{ $initialTotal }}%</strong>
                </div>
                <p class="campaign-whatsapp-weight-help"><span aria-hidden="true"><x-lucide-info class="note-icon" /></span>{{ __('campaigns.number_distribution.help') }}</p>
                <input type="hidden" name="action" value="update_campaign_whatsapp_weights">@csrf
            </form>
        @elseif ($isSingleActive)
            @php
                $singleAccount = $activeCampaignWhatsappAccounts[0];
                $campaignAccountName = trim((string) ($singleAccount['display_name'] ?? '')) ?: \App\Domain\Phone\PhoneFormatter::display((string) ($singleAccount['phone_number'] ?? ''));
                $campaignAccountConnectionId = (string) ($singleAccount['connection_id'] ?? '');
                $campaignAccountPictureUrl = $profilePictures->publicUrl($campaignAccountConnectionId)
                    ?? '/assets/images/whatsapp-default-avatar.png';
            @endphp
            <div class="campaign-whatsapp-single-state" data-campaign-whatsapp-single>
                <div class="campaign-whatsapp-weight-summary">
                    <h3>{{ __('campaigns.number_distribution.section') }}</h3>
                    <div class="campaign-whatsapp-section-actions">
                        <button type="button" class="campaign-whatsapp-add-trigger" data-whatsapp-add-open><x-lucide-plus aria-hidden="true" />{{ __('campaigns.number_distribution.add') }}</button>
                    </div>
                </div>
                <div class="campaign-whatsapp-account-list is-single">
                    <div class="campaign-whatsapp-account-row is-single">
                        <span class="campaign-whatsapp-account-avatar"><img src="{{ $campaignAccountPictureUrl }}" alt="{{ __('campaigns.detail.aria.photo_of', ['name' => $campaignAccountName]) }}" data-campaign-whatsapp-account-avatar data-default-avatar-url="/assets/images/whatsapp-default-avatar.png"></span>
                        <span class="campaign-whatsapp-account-copy"><strong>{{ $campaignAccountName }}@if ((int) ($singleAccount['is_primary'] ?? 0) === 1)<em>{{ __('campaigns.detail.interface.principal') }}</em>@endif</strong><small>{{ \App\Domain\Phone\PhoneFormatter::display((string) ($singleAccount['phone_number'] ?? '')) }} · {{ (string) ($singleAccount['connection_status'] ?? '') === 'connected' ? __('campaigns.detail.interaction.conectado') : __('campaigns.detail.feedback.offline_sera_ignorado_temporariamente') }}</small></span>
                        <span class="campaign-whatsapp-share-pill is-single" data-campaign-whatsapp-single-share>100%</span>
                    </div>
                </div>
                <p class="campaign-whatsapp-weight-help"><span aria-hidden="true"><x-lucide-info class="note-icon" /></span>{{ __('campaigns.number_distribution.single_number_note') }}</p>
            </div>
        @else
            <div class="campaign-whatsapp-empty-state" data-campaign-whatsapp-empty>
                <div class="campaign-whatsapp-weight-summary">
                    <h3>{{ __('campaigns.number_distribution.section') }}</h3>
                    <div class="campaign-whatsapp-section-actions">
                        <button type="button" class="campaign-whatsapp-add-trigger" data-whatsapp-add-open><x-lucide-plus aria-hidden="true" />{{ __('campaigns.number_distribution.add') }}</button>
                    </div>
                </div>
                <p class="campaign-whatsapp-empty-copy">{{ __('campaigns.number_distribution.no_active_numbers') }}</p>
            </div>
        @endif

        @php $failedCampaignAccounts = array_values(array_filter($campaignWhatsappAccounts, static fn (array $account): bool => (string) ($account['provisioning_status'] ?? '') === 'failed')); @endphp
        @if ($failedCampaignAccounts !== [])
            <div class="campaign-whatsapp-failed-list">
                @foreach ($failedCampaignAccounts as $account)
                    <form method="post" data-campaign-whatsapp-provisioning-form><span><strong>{{ (string) (($account['display_name'] ?? '') ?: \App\Domain\Phone\PhoneFormatter::display((string) ($account['phone_number'] ?? ''))) }}</strong><small>{{ (string) (($account['last_error'] ?? '') ?: __('campaigns.detail.feedback.a_inclusao_nao_foi_confirmada_em_todos_os_destinos')) }}</small></span><input type="hidden" name="whatsapp_account_id" value="{{ (int) $account['whatsapp_account_id'] }}"><input type="hidden" name="action" value="retry_campaign_whatsapp_account">@csrf<button data-busy-label="{{ __('common.feedback.actions.retrying') }}" type="submit" data-campaign-whatsapp-provisioning-submit>{{ __('campaigns.detail.interface.tentar_novamente') }}</button><div class="campaign-whatsapp-provision-progress" data-campaign-whatsapp-provision-progress hidden><span><strong>{{ __('campaigns.detail.interface.tentando_incluir_e_promover_o_numero') }}</strong><small>{{ __('campaigns.detail.interface.o_whatsapp_esta_verificando_todos_os_destinos_nao_feche_esta') }}</small></span><div class="campaign-whatsapp-provision-track" role="progressbar" aria-label="{{ __('campaigns.detail.interface.inclusao_do_numero_no_whatsapp') }}" aria-valuetext="{{ __('campaigns.detail.interface.processing') }}"><i></i></div></div></form>
                @endforeach
            </div>
        @endif

        </div>
        <footer class="campaign-whatsapp-accounts-footer dialog-actions">
            <button class="confirm-cancel" type="button" data-dialog-close>{{ $hasMultipleActive ? __('common.cancel') : __('common.close') }}</button>
            @if ($hasMultipleActive)
                <button data-busy-label="{{ __('common.feedback.actions.saving') }}" class="client-add-button" type="submit" form="campaign-whatsapp-weights-form" data-campaign-whatsapp-weight-submit{{ $isEqualMode || $initialTotal === 100 ? '' : ' disabled' }}>{{ __('campaigns.detail.interface.salvar_distribuicao') }}</button>
            @endif
        </footer>
    </section>
</dialog>
<dialog class="client-dialog campaign-detail-dialog campaign-whatsapp-add-dialog" id="campaign-whatsapp-add-dialog" aria-labelledby="campaign-whatsapp-add-title" aria-describedby="campaign-whatsapp-add-description" data-add-failed="{{ $errors->has('action') && in_array((string) old('action'), ['add_campaign_whatsapp_account', 'retry_campaign_whatsapp_account'], true) ? 'true' : 'false' }}">
    <form method="post" data-campaign-whatsapp-provisioning-form data-whatsapp-add-form>
        <button class="dialog-close" type="button" data-dialog-close aria-label="{{ __('common.close') }}">×</button>
        <header><h2 id="campaign-whatsapp-add-title">{{ __('campaigns.number_distribution.add') }}</h2><p id="campaign-whatsapp-add-description">{{ __('campaigns.number_distribution.select_description') }}</p></header>
        <div class="campaign-whatsapp-add-body">
            <div class="campaign-whatsapp-add-error" role="alert" data-whatsapp-add-error hidden>{{ __('campaigns.number_distribution.add_error') }}</div>
            <fieldset class="campaign-whatsapp-choices"><legend class="sr-only">{{ __('campaigns.number_distribution.add') }}</legend>
            @php $eligibleAccounts = array_filter($availableCampaignWhatsappAccounts, static fn (array $account): bool => (string) ($account['connection_status'] ?? '') === 'connected'); @endphp
            @foreach ($eligibleAccounts as $account)
                <label class="campaign-whatsapp-choice">
                    <input type="radio" name="whatsapp_account_id" value="{{ (int) $account['id'] }}" required>
                    <span class="campaign-whatsapp-account-avatar"><img src="{{ $profilePictures->publicUrl((string) ($account['connection_id'] ?? '')) ?? '/assets/images/whatsapp-default-avatar.png' }}" alt=""></span>
                    <span><strong>{{ (string) (($account['display_name'] ?? '') ?: \App\Domain\Phone\PhoneFormatter::display((string) ($account['phone_number'] ?? ''))) }}</strong><small>{{ \App\Domain\Phone\PhoneFormatter::display((string) ($account['phone_number'] ?? '')) }} · {{ __('campaigns.detail.interaction.conectado') }}</small></span>
                    <em>{{ __('campaigns.number_distribution.available') }}</em>
                </label>
            @endforeach
            @if ($eligibleAccounts === [])<p class="campaign-whatsapp-choice-empty">{{ __('campaigns.number_distribution.empty') }}</p>@endif
            </fieldset>
            <p class="campaign-whatsapp-admin-note"><span aria-hidden="true"><x-lucide-info class="note-icon" /></span>{{ __('campaigns.number_distribution.admin_note') }}</p>
            <input type="hidden" name="action" value="add_campaign_whatsapp_account">@csrf
            <div class="campaign-whatsapp-provision-progress" data-campaign-whatsapp-provision-progress hidden role="status"><strong>{{ __('campaigns.detail.interface.incluindo_o_numero_na_campanha') }}</strong><small>{{ __('campaigns.detail.interface.o_whatsapp_esta_verificando_os_destinos_e_as_permissoes_de_a') }}</small></div>
        </div>
        <footer class="dialog-actions"><button class="confirm-cancel" type="button" data-dialog-close>{{ __('common.cancel') }}</button><button data-busy-label="{{ __('common.feedback.actions.adding') }}" class="client-add-button" type="submit" disabled data-campaign-whatsapp-provisioning-submit>{{ __('campaigns.number_distribution.add_confirm') }}</button></footer>
    </form>
</dialog>
