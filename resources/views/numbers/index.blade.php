@php
    $numbersTranslationKeys = [
        'accounts.client_fallback', 'accounts.profile.file_click_hint', 'accounts.profile.removing', 'accounts.profile.selected',
        'accounts.profile.upload', 'accounts.profile.removing_hint', 'accounts.profile.name_example', 'accounts.profile.name_current',
        'accounts.profile.name_unknown', 'accounts.profile.name_failed', 'accounts.profile.name_loading', 'accounts.profile.name_fetching',
        'accounts.number_count.one', 'accounts.number_count.other', 'accounts.bulk.none_selected', 'accounts.bulk.selected_count.one',
        'accounts.bulk.selected_count.other', 'accounts.bulk.removing', 'accounts.bulk.removing_hint', 'accounts.qr.expired',
        'accounts.qr.expires', 'accounts.qr.registered_title', 'accounts.qr.registered_copy', 'accounts.qr.registered_state',
        'accounts.qr.preparing_title', 'accounts.qr.preparing_copy', 'accounts.status.connecting', 'accounts.qr.scan_title',
        'accounts.qr.scan_copy', 'accounts.qr.scan_state', 'accounts.qr.connected_title', 'accounts.qr.connected_copy',
        'accounts.status.connected', 'accounts.qr.disconnected_title', 'accounts.qr.disconnected_copy', 'accounts.status.disconnected',
        'accounts.qr.unavailable_title', 'accounts.qr.unavailable_copy', 'accounts.qr.unavailable_state',
        'accounts.qr.preparing_placeholder', 'accounts.qr.registered_placeholder', 'accounts.qr.connected_placeholder',
        'accounts.qr.disconnected_placeholder', 'accounts.qr.unavailable_placeholder', 'accounts.qr.awaiting_placeholder',
    ];
    $statusLabels = [
        'registered' => __('accounts.status.registered'),
        'connecting' => __('accounts.status.connecting'),
        'awaiting_qr' => __('accounts.status.awaiting_qr'),
        'connected' => __('accounts.status.connected'),
        'disconnected' => __('accounts.status.disconnected'),
    ];
    $defaultAvatar = '/assets/images/whatsapp-default-avatar.png';
    $split = static fn (string $text, string $token): array => array_pad(explode($token, $text, 2), 2, '');
    $successMessage = session('success');
    $isQrInstruction = in_array($successMessage, [__('accounts.success.scan_qr'), __('accounts.success.qr_requested')], true);
@endphp
<x-layouts.dashboard
    :page-title="__('accounts.title')"
    active-page="Contas"
    :page-styles="['components/account-management.css', 'pages/numbers.css']"
    :page-translation-keys="$numbersTranslationKeys"
>
<main class="numbers-main" data-connection-status-endpoint="{{ route('numbers.connection-status') }}">
    <header class="numbers-header">
        <div>
            <p class="dashboard-kicker">{{ __('accounts.client_numbers') }}</p>
            <h1>{{ $client['name'] }}</h1>
            <p>{{ __('accounts.subtitle') }}</p>
        </div>
        <div class="client-limit">
            <span>{{ __('installation.access') }}</span>
            <strong>{{ trans_choice('accounts.number_count', count($accounts)) }}</strong>
        </div>
    </header>

    @if (is_string($successMessage) && $successMessage !== '')<div class="alert {{ $isQrInstruction ? 'alert-info' : 'alert-success' }}" role="status">
        <span aria-hidden="true">{{ $isQrInstruction ? 'i' : '✓' }}</span>{{ $successMessage }}</div>@endif
    @foreach ($errors->get('action') as $error)<div class="alert alert-error" role="alert">{{ $error }}</div>@endforeach

    @if ($selectedConnection !== null)
        @php [$copyBefore, $copyAfter] = $split(__('accounts.qr.initial_copy'), ':name'); @endphp
        <section
            class="whatsapp-connect-panel"
            data-connection-status
            data-status-url="{{ route('numbers.connection-status', ['connection' => $selectedConnection['connection_id']]) }}"
        >
            <div>
                <p class="dashboard-kicker">{{ __('accounts.connect_whatsapp') }}</p>
                <h2 data-connection-title>{{ __('accounts.qr.preparing_title') }}</h2>
                <p data-connection-copy>{{ $copyBefore }}<strong>{{ (string) ($selectedConnection['display_name'] ?: $selectedConnection['phone_number']) }}</strong>{{ $copyAfter }}</p>
                <p class="connection-state" data-connection-state>{{ __('accounts.status.connecting') }}</p>
            </div>
            <div class="qr-column">
                <p class="qr-expiry" data-qr-expiry hidden></p>
                <div class="qr-frame" data-qr-frame>
                    <img data-whatsapp-qr alt="{{ __('accounts.qr.alt') }}" hidden>
                    <span data-qr-placeholder>{{ __('accounts.qr.initial') }}</span>
                </div>
                <form class="refresh-qr-form" method="post" action="{{ route('numbers.update') }}" data-refresh-qr-form><input type="hidden" name="action" value="refresh_qr"><input type="hidden" name="connection_id" value="{{ $selectedConnection['connection_id'] }}">@csrf<button class="refresh-qr-button" type="submit">{{ __('accounts.qr.refresh') }}</button></form>
            </div>
        </section>
    @endif

    <section class="clients-toolbar" aria-label="{{ __('accounts.actions_label') }}">
        <div><h2>{{ __('accounts.registered_numbers') }}</h2><p>{{ __('accounts.register_hint') }}</p></div>
        <div class="numbers-toolbar-actions">
            @if ($bulkAllowed && $connectedAccounts !== [])
            <button class="bulk-profile-button" type="button" data-bulk-profile-open>{{ __('accounts.bulk.title') }} <span aria-hidden="true">⚙</span></button>
            @endif
            @if (!$numberLimitReached)
            <button
                class="client-add-button"
                type="button"
                data-number-modal-open
                data-client-id="{{ (int) $client['id'] }}"
                data-client-name="{{ $client['name'] }}"
            >{{ __('accounts.register') }} <span aria-hidden="true">+</span></button>
            @else
            <span
                class="feature-lock"
                tabindex="0"
                role="note"
                aria-label="{{ __('accounts.limit_label') }}"
                data-lock-message="{{ __('accounts.limit_message') }}"
            ><button class="client-add-button is-locked" type="button" disabled>{{ __('accounts.register') }} <span aria-hidden="true">+</span></button></span>
            @endif
        </div>
    </section>

    @if ($accounts === [])
        <section class="clients-empty">
            <span aria-hidden="true">+</span>
            <h2>{{ __('accounts.empty.title') }}</h2>
            <p>{{ __('accounts.empty.description', ['name' => (string) $client['name']]) }}</p>
            <button
                class="client-add-button"
                type="button"
                data-number-modal-open
                data-client-id="{{ (int) $client['id'] }}"
                data-client-name="{{ $client['name'] }}"
            >{{ __('accounts.register') }}</button>
        </section>
    @else
        <section class="number-grid" aria-label="{{ __('accounts.registered_numbers') }}">
            @foreach ($accounts as $account)
                @php
                    $accountConnectionId = (string) $account['connection_id'];
                    $pictureUrl = $pictureUrls[$accountConnectionId] ?? null;
                    $stats = $usageStats[(int) $account['id']] ?? ['community_count' => 0, 'campaign_count' => 0, 'message_count' => 0];
                    $accountName = (string) ($account['display_name'] ?: __('accounts.unnamed'));
                    $accountLabel = (string) ($account['display_name'] ?: $account['phone_number']);
                    $status = (string) $account['connection_status'];
                @endphp
                <article class="number-card">
                    <div class="number-card-header">
                        <div class="number-identity">
                            <span
                                class="number-avatar"
                                data-number-avatar
                                data-connection-id="{{ $accountConnectionId }}"
                                data-connected="{{ $status === 'connected' ? 'true' : 'false' }}"
                                data-default-avatar-url="{{ $defaultAvatar }}"
                            ><img
                                data-number-avatar-image
                                src="{{ $pictureUrl ?? $defaultAvatar }}"
                                alt="{{ __('accounts.profile.alt', ['name' => (string) ($account['display_name'] ?: __('accounts.profile.default_name'))]) }}"
                            ></span>
                            <div class="number-details">
                                <div class="number-name-row">
                                    <h2>{{ $accountName }}</h2>
                                    <button
                                        class="number-name-edit-button"
                                        type="button"
                                        data-rename-number-open
                                        data-connection-id="{{ $accountConnectionId }}"
                                        data-number-name="{{ $accountName }}"
                                        aria-label="{{ __('accounts.rename.named', ['name' => $accountLabel]) }}"
                                    ><svg viewBox="0 0 24 24" aria-hidden="true">
                                            <path d="M21.17 6.81a2.82 2.82 0 0 0-3.98-3.98L3.84 16.17a2 2 0 0 0-.5.83l-1.32 4.36a.5.5 0 0 0 .62.62L7 20.66a2 2 0 0 0 .83-.5L21.17 6.81Z"/>
                                            <path d="m15 5 4 4"/>
                                        </svg></button>
                                </div>
                                <p>{{ \App\Domain\Phone\PhoneFormatter::display($account['phone_number'] ?? null, __('accounts.phone_missing')) }}</p>
                            </div>
                        </div>
                        <div class="number-card-menu" data-number-card-menu>
                            <button
                                class="number-card-menu-trigger"
                                type="button"
                                data-number-card-menu-trigger
                                aria-haspopup="menu"
                                aria-expanded="false"
                                aria-controls="number-card-menu-{{ (int) $account['id'] }}"
                                aria-label="{{ __('accounts.card_actions.open') }}"
                            ><svg viewBox="0 0 24 24" aria-hidden="true">
                                    <circle cx="5" cy="12" r="1.5"/>
                                    <circle cx="12" cy="12" r="1.5"/>
                                    <circle cx="19" cy="12" r="1.5"/>
                                </svg></button>
                            <div
                                class="number-card-menu-popover"
                                id="number-card-menu-{{ (int) $account['id'] }}"
                                data-number-card-menu-popover
                                role="menu"
                                hidden
                            >
                                <button
                                    type="button"
                                    role="menuitem"
                                    data-whatsapp-profile-open
                                    data-connection-id="{{ $accountConnectionId }}"
                                    data-number-name="{{ $accountName }}"
                                    data-number-phone="{{ (string) ($account['phone_number'] ?: '') }}"
                                ><span class="number-card-menu-icon number-settings-icon" aria-hidden="true"></span>{{ __('accounts.card_actions.settings') }}</button>
                                <button
                                    class="is-danger"
                                    type="button"
                                    role="menuitem"
                                    data-delete-number-open
                                    data-connection-id="{{ $accountConnectionId }}"
                                    data-number-name="{{ $accountLabel }}"
                                ><svg class="number-card-menu-icon" viewBox="0 0 24 24" aria-hidden="true">
                                        <path d="M4 7h16M9 7V4h6v3"/>
                                        <path d="m18 7-1 13H7L6 7m4 4v5m4-5v5"/>
                                    </svg>{{ __('accounts.card_actions.remove') }}</button>
                            </div>
                        </div>
                    </div>
                    <dl class="number-card-metrics" aria-label="{{ __('accounts.metrics.label') }}">
                        <div>
                            <span class="number-card-metric-icon" aria-hidden="true"><svg viewBox="0 0 24 24">
                                    <rect x="4" y="4" width="6" height="6" rx="1"></rect>
                                    <rect x="14" y="4" width="6" height="6" rx="1"></rect>
                                    <rect x="4" y="14" width="6" height="6" rx="1"></rect>
                                    <rect x="14" y="14" width="6" height="6" rx="1"></rect>
                                </svg></span>
                            <dt>{{ __('accounts.metrics.communities') }}</dt>
                            <dd>{{ number_format((int) $stats['community_count'], 0, ',', '.') }}</dd>
                        </div>
                        <div>
                            <span class="number-card-metric-icon" aria-hidden="true"><svg viewBox="0 0 24 24">
                                    <path d="M4 14h4l8 4V6l-8 4H4z"></path>
                                    <path d="m8 14 1.5 4.5H12M19 9.5a4 4 0 0 1 0 5"></path>
                                </svg></span>
                            <dt>{{ __('accounts.metrics.campaigns') }}</dt>
                            <dd>{{ number_format((int) $stats['campaign_count'], 0, ',', '.') }}</dd>
                        </div>
                        <div>
                            <span class="number-card-metric-icon" aria-hidden="true"><svg viewBox="0 0 24 24">
                                    <path d="M5 5h14v11H9l-4 3z"></path>
                                    <path d="M8 9h8M8 12h5"></path>
                                </svg></span>
                            <dt>{{ __('accounts.metrics.messages') }}</dt>
                            <dd>{{ number_format((int) $stats['message_count'], 0, ',', '.') }}</dd>
                        </div>
                    </dl>
                    <div class="number-card-actions">
                        @if (in_array($status, ['connecting', 'awaiting_qr'], true))
                            <a
                                class="whatsapp-connect-button is-pending"
                                href="{{ route('numbers.index', ['connection' => $accountConnectionId]) }}"
                            >{{ __('accounts.qr.open') }} <span aria-hidden="true">↗</span></a>
                        @endif
                        <div class="number-card-footer">
                            <span class="number-connection-status is-{{ $status }}">{{ $statusLabels[$status] ?? __('accounts.status.undefined') }}</span>
                            @if ($status === 'connected')
                                <form method="post" action="{{ route('numbers.update') }}"><input type="hidden" name="action" value="disconnect_whatsapp"><input type="hidden" name="connection_id" value="{{ $accountConnectionId }}">@csrf<button class="number-connection-action is-disconnect" type="submit">{{ __('accounts.disconnect') }}</button></form>
                            @elseif (in_array($status, ['registered', 'disconnected'], true))
                                <form method="post" action="{{ route('numbers.update') }}"><input type="hidden" name="action" value="connect_whatsapp"><input type="hidden" name="connection_id" value="{{ $accountConnectionId }}">@csrf<button class="number-connection-action is-connect" type="submit">{{ __('accounts.connect') }}</button></form>
                            @endif
                        </div>
                    </div>
                </article>
            @endforeach
        </section>
    @endif
</main>

@php
    [$registerBefore, $registerAfter] = $split(__('accounts.register_description'), ':name');
    [$bulkConfigureBefore, $bulkConfigureAfter] = $split(__('accounts.bulk.configure_description'), ':count');
    [$bulkConfirmBefore, $bulkConfirmAfter] = $split(__('accounts.bulk.confirm_description'), ':count');
    [$deleteBefore, $deleteAfter] = $split(__('accounts.delete.description'), ':name');
@endphp
<dialog class="client-dialog" data-number-dialog aria-labelledby="number-dialog-title">
    <form method="post" action="{{ route('numbers.update') }}">
        <button class="dialog-close" type="button" data-number-modal-close aria-label="{{ __('common.close') }}">×</button>
        <p class="dashboard-kicker">{{ __('accounts.register_kicker') }}</p>
        <h2 id="number-dialog-title">{{ __('accounts.register') }}</h2>
        <p>{{ $registerBefore }}<strong data-number-client-name></strong>{{ $registerAfter }}</p>
        <label class="field">
            <span>{{ __('accounts.name_label') }}</span>
            <input
                type="text"
                name="display_name"
                required
                minlength="2"
                maxlength="100"
                autocomplete="off"
                placeholder="{{ __('accounts.name_example') }}"
            >
        </label>
        <label class="field">
            <span>{{ __('accounts.phone_label') }}</span>
            <input
                type="tel"
                name="phone_number"
                required
                minlength="10"
                maxlength="22"
                inputmode="tel"
                autocomplete="tel"
                placeholder="+55 (11) 99999-9999"
                data-phone-input
            >
        </label>
        <input type="hidden" name="action" value="register_number">
        @csrf
        <button class="client-add-button" type="submit">{{ __('accounts.register') }}</button>
    </form>
</dialog>
<dialog
    class="client-dialog rename-number-dialog"
    data-rename-number-dialog
    aria-labelledby="rename-number-title"
>
    <form method="post" action="{{ route('numbers.update') }}">
        <button class="dialog-close" type="button" data-rename-number-close aria-label="{{ __('common.close') }}">×</button>
        <p class="dashboard-kicker">{{ __('accounts.rename.kicker') }}</p>
        <h2 id="rename-number-title">{{ __('accounts.rename.title') }}</h2>
        <p>{{ __('accounts.rename.description') }}</p>
        <label class="field">
            <span>{{ __('accounts.rename.label') }}</span>
            <input
                type="text"
                name="display_name"
                required
                minlength="2"
                maxlength="100"
                autocomplete="off"
                data-rename-number-name
            >
        </label>
        <input type="hidden" name="action" value="rename_number">
        <input type="hidden" name="connection_id" data-rename-number-id>
        @csrf
        <div class="dialog-actions">
            <button class="confirm-cancel" type="button" data-rename-number-close>{{ __('common.cancel') }}</button>
            <button class="client-add-button" type="submit">{{ __('accounts.rename.save') }}</button>
        </div>
    </form>
</dialog>
<dialog class="client-dialog whatsapp-profile-dialog" data-whatsapp-profile-dialog aria-labelledby="whatsapp-profile-title">
    <form method="post" action="{{ route('numbers.update') }}" enctype="multipart/form-data">
        <button class="dialog-close" type="button" data-whatsapp-profile-close aria-label="{{ __('common.close') }}">×</button>
        <header class="whatsapp-profile-header">
            <div class="whatsapp-profile-header-copy">
                <p class="dashboard-kicker">{{ __('accounts.profile.configure') }}</p>
                <h2 id="whatsapp-profile-title">{{ __('accounts.profile.title') }}</h2>
                <p>{{ __('accounts.profile.description') }}</p>
            </div>
        </header>
        <input type="hidden" name="display_name" data-whatsapp-profile-number-name>
        <section class="number-settings-section">
            <div class="whatsapp-profile-fields">
                <label class="field">
                    <span>{{ __('accounts.profile.name_label') }}</span>
                    <input
                        type="text"
                        name="whatsapp_name"
                        maxlength="25"
                        autocomplete="off"
                        placeholder="{{ __('accounts.profile.name_loading') }}"
                        data-whatsapp-profile-name
                    >
                    <small class="profile-preserve-hint" data-whatsapp-profile-name-hint>{{ __('accounts.profile.name_fetching') }}</small>
                </label>
                <label class="field">
                    <span>{{ __('accounts.phone_label') }}</span>
                    <input
                        type="tel"
                        name="phone_number"
                        required
                        minlength="10"
                        maxlength="22"
                        inputmode="tel"
                        autocomplete="tel"
                        placeholder="+55 (11) 99999-9999"
                        data-whatsapp-profile-number-phone
                        data-phone-input
                    >
                    <small class="profile-preserve-hint">{{ __('accounts.profile.phone_hint') }}</small>
                </label>
            </div>
        <section class="profile-photo-field" aria-labelledby="profile-photo-label">
            <div><strong id="profile-photo-label">{{ __('accounts.profile.photo') }}</strong><small>{{ __('accounts.profile.preserve_photo') }}</small></div>
            <input
                id="profile-picture-input"
                class="profile-picture-input"
                type="file"
                name="profile_picture"
                accept="image/jpeg,image/png,image/webp"
                data-profile-picture-input
            >
            <div class="whatsapp-profile-photo-actions">
                <label class="profile-upload-dropzone" for="profile-picture-input" data-profile-picture-dropzone>
                    <span class="profile-upload-icon" aria-hidden="true">↑</span>
                    <span class="profile-upload-copy"><strong data-profile-picture-title>{{ __('accounts.profile.upload') }}</strong><small data-profile-picture-name>{{ __('accounts.profile.file_hint') }}</small></span>
                    <span class="profile-upload-action">{{ __('accounts.profile.choose') }}</span>
                </label>
                <label class="profile-remove-option"><input type="checkbox" name="remove_profile_picture" value="1" data-profile-picture-remove><span><strong>{{ __('accounts.profile.remove') }}</strong><small>{{ __('accounts.profile.remove_hint') }}</small></span></label>
            </div>
        </section>
        </section>
        <input type="hidden" name="action" value="configure_whatsapp"><input type="hidden" name="connection_id" data-whatsapp-profile-id>@csrf
        <div class="dialog-actions">
            <button class="confirm-cancel" type="button" data-whatsapp-profile-close>{{ __('common.cancel') }}</button>
            <button class="client-add-button" type="submit">{{ __('common.save_changes') }}</button>
        </div>
    </form>
</dialog>
<dialog class="client-dialog bulk-profile-dialog" data-bulk-profile-dialog aria-labelledby="bulk-profile-title">
    <form method="post" action="{{ route('numbers.update') }}" enctype="multipart/form-data" data-bulk-profile-form>
        <button class="dialog-close" type="button" data-bulk-profile-close aria-label="{{ __('common.close') }}">×</button>
        <section data-bulk-profile-step="select">
            <p class="dashboard-kicker">{{ __('accounts.bulk.title') }}</p>
            <h2 id="bulk-profile-title">{{ __('accounts.bulk.choose') }}</h2>
            <p>{{ __('accounts.bulk.description') }}</p>
            <label class="field bulk-search-field">
                <span>{{ __('accounts.bulk.search') }}</span>
                <input
                    type="search"
                    data-bulk-number-search
                    autocomplete="off"
                    spellcheck="false"
                    placeholder="{{ __('accounts.bulk.search_placeholder') }}"
                    aria-label="{{ __('accounts.bulk.search_label') }}"
                >
            </label>
            <div class="bulk-selection-toolbar">
                <span data-bulk-selection-count aria-live="polite">{{ __('accounts.bulk.none_selected') }}</span>
                <div>
                    <button type="button" class="bulk-selection-control" data-bulk-select-all>{{ __('accounts.bulk.select_all') }}</button>
                    <button type="button" class="bulk-selection-control" data-bulk-clear-all>{{ __('accounts.bulk.clear_all') }}</button>
                </div>
            </div>
            <div class="bulk-number-list" data-bulk-number-list>
                @foreach ($connectedAccounts as $connectedAccount)
                    <label class="bulk-number-option">
                        <input
                            type="checkbox"
                            name="connection_ids[]"
                            value="{{ (string) $connectedAccount['connection_id'] }}"
                            data-bulk-selection-input
                        >
                        <span class="bulk-option-check" aria-hidden="true">✓</span>
                        <span class="bulk-option-identity">
                            <strong>{{ (string) ($connectedAccount['display_name'] ?: __('accounts.unnamed')) }}</strong>
                            <small>{{ \App\Domain\Phone\PhoneFormatter::display($connectedAccount['phone_number'] ?? null, __('accounts.phone_missing')) }}</small>
                        </span>
                        <span class="bulk-option-status">{{ __('accounts.status.connected') }}</span>
                    </label>
                @endforeach
            </div>
            <p class="bulk-search-empty" data-bulk-number-search-empty hidden>{{ __('accounts.bulk.search_empty') }}</p>
            <div class="dialog-actions">
                <button class="confirm-cancel" type="button" data-bulk-profile-close>{{ __('common.cancel') }}</button>
                <button class="client-add-button" type="button" data-bulk-profile-next disabled>{{ __('common.continue') }}</button>
            </div>
        </section>
        <section data-bulk-profile-step="configure" hidden>
            <p class="dashboard-kicker">{{ __('accounts.bulk.step') }}</p>
            <h2>{{ __('accounts.bulk.configure') }}</h2>
            <p>{{ $bulkConfigureBefore }}<strong data-bulk-config-count>{{ trans_choice('accounts.number_count', 0) }}</strong>{{ $bulkConfigureAfter }}</p>
            <label class="field">
                <span>{{ __('accounts.profile.name_label') }}</span>
                <input
                    type="text"
                    name="whatsapp_name"
                    maxlength="25"
                    autocomplete="off"
                    placeholder="{{ __('accounts.bulk.name_example') }}"
                >
                <small class="profile-preserve-hint">{{ __('accounts.bulk.preserve_name') }}</small>
            </label>
            <section class="profile-photo-field" aria-labelledby="bulk-profile-photo-label">
                <div><strong id="bulk-profile-photo-label">{{ __('accounts.profile.photo') }}</strong><small>{{ __('accounts.bulk.preserve_photo') }}</small></div>
                <input
                    id="bulk-profile-picture-input"
                    class="profile-picture-input"
                    type="file"
                    name="profile_picture"
                    accept="image/jpeg,image/png,image/webp"
                    data-bulk-profile-picture-input
                >
                <label class="profile-upload-dropzone" for="bulk-profile-picture-input" data-bulk-profile-picture-dropzone><span class="profile-upload-icon" aria-hidden="true">↑</span><span class="profile-upload-copy"><strong data-bulk-profile-picture-title>{{ __('accounts.profile.upload') }}</strong><small data-bulk-profile-picture-name>{{ __('accounts.profile.file_click_hint') }}</small></span><span class="profile-upload-action">{{ __('accounts.profile.choose') }}</span></label>
                <label class="profile-remove-option"><input type="checkbox" name="remove_profile_picture" value="1" data-bulk-profile-picture-remove><span><strong>{{ __('accounts.profile.remove') }}</strong><small>{{ __('accounts.bulk.remove_hint') }}</small></span></label>
            </section>
            <input type="hidden" name="action" value="bulk_configure_whatsapp"><input type="hidden" name="bulk_confirmed" value="0" data-bulk-confirmed>@csrf
            <div class="dialog-actions">
                <button class="confirm-cancel" type="button" data-bulk-profile-back>{{ __('common.back') }}</button>
                <button class="client-add-button" type="submit">{{ __('accounts.bulk.finish') }}</button>
            </div>
        </section>
    </form>
</dialog>
<dialog
    class="confirm-dialog bulk-confirm-dialog"
    data-bulk-confirm-dialog
    aria-labelledby="bulk-confirm-title"
>
    <form method="dialog">
        <p class="dashboard-kicker">{{ __('accounts.bulk.confirm_kicker') }}</p>
        <h2 id="bulk-confirm-title">{{ __('accounts.bulk.confirm_title') }}</h2>
        <p>{{ $bulkConfirmBefore }}<strong data-bulk-confirm-count>{{ trans_choice('accounts.number_count', 0) }}</strong>{{ $bulkConfirmAfter }}</p>
        <div class="confirm-actions">
            <button type="button" class="confirm-cancel" data-bulk-confirm-cancel>{{ __('common.cancel') }}</button>
            <button type="button" class="confirm-delete bulk-confirm-button" data-bulk-confirm-apply>{{ __('accounts.bulk.confirm_apply') }}</button>
        </div>
    </form>
</dialog>
<dialog class="confirm-dialog" data-delete-number-dialog aria-labelledby="delete-number-title">
    <form method="post" action="{{ route('numbers.update') }}">
        <p class="dashboard-kicker">{{ __('accounts.delete.kicker') }}</p>
        <h2 id="delete-number-title">{{ __('accounts.delete.title') }}</h2>
        <p>{{ $deleteBefore }}<strong data-delete-number-name></strong>{{ $deleteAfter }}</p>
        <input type="hidden" name="action" value="delete_number">
        <input type="hidden" name="connection_id" data-delete-number-id>
        @csrf
        <div class="confirm-actions">
            <button type="button" class="confirm-cancel" data-delete-number-close>{{ __('common.cancel') }}</button>
            <button type="submit" class="confirm-delete">{{ __('accounts.delete.action') }}</button>
        </div>
    </form>
</dialog>

    @push('scripts')
        <script src="{{ \App\Support\AssetVersion::scriptUrl('accounts.js') }}" defer></script>
    @endpush
</x-layouts.dashboard>
