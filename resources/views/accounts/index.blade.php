@php
    $accountsTranslationKeys = [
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
        'registered' => __('accounts.center.status_registered'),
        'connecting' => __('accounts.center.status_connecting'),
        'awaiting_qr' => __('accounts.center.status_qr'),
        'connected' => __('accounts.center.status_connected'),
        'disconnected' => __('accounts.center.status_disconnected'),
    ];
    $split = static fn (string $text, string $token): array => array_pad(explode($token, $text, 2), 2, '');
    $clientCount = count($clients);
    $successMessage = session('success');
    [$deleteBefore, $deleteAfter] = $split(__('accounts.center.delete_description', ['client' => ':client']), ':client');
    [$numberBefore, $numberAfter] = $split(__('accounts.center.number_description', ['client' => ':client']), ':client');
@endphp
<x-layouts.dashboard
    :page-title="__('sidebar.navigation.accounts')"
    active-page="Contas"
    :page-styles="['components/account-management.css', 'pages/accounts.css']"
    :page-translation-keys="$accountsTranslationKeys"
>
<main class="accounts-main" data-connection-status-endpoint="{{ route('numbers.connection-status') }}">
    <header class="accounts-header">
        <div>
            <p class="dashboard-kicker">{{ __('accounts.center.kicker') }}</p>
            <h1>{{ __('accounts.center.heading') }}</h1>
            <p>{{ __('accounts.center.description') }}</p>
        </div>
        <div class="client-limit">
            <span>{{ __('installation.access') }}</span>
            <strong>{{ trans_choice('accounts.center.client_count', $clientCount) }}</strong>
        </div>
    </header>

    @if (is_string($successMessage) && $successMessage !== '')<div class="alert alert-success" role="status"><span aria-hidden="true">✓</span>{{ $successMessage }}</div>@endif
    @foreach ($errors->get('action') as $error)<div class="alert alert-error" role="alert">{{ $error }}</div>@endforeach

    @if ($selectedConnection !== null)
        @php [$copyBefore, $copyAfter] = $split(__('accounts.center.qr_description', ['client' => ':client']), ':client'); @endphp
        <section
            class="whatsapp-connect-panel"
            data-connection-status
            data-status-url="{{ route('numbers.connection-status', ['connection' => $selectedConnection['connection_id']]) }}"
        >
            <div>
                <p class="dashboard-kicker">{{ __('accounts.connect_whatsapp') }}</p>
                <h2 data-connection-title>{{ __('accounts.qr.preparing_title') }}</h2>
                <p data-connection-copy>{{ $copyBefore }}<strong>{{ (string) $selectedConnection['client_name'] }}</strong>{{ $copyAfter }}</p>
                <p class="connection-state" data-connection-state>{{ __('accounts.status.connecting') }}</p>
            </div>
            <div class="qr-frame">
                <img data-whatsapp-qr alt="{{ __('accounts.qr.alt') }}" hidden>
                <span data-qr-placeholder>{{ __('accounts.qr.initial') }}</span>
            </div>
        </section>
    @endif

    <section class="clients-toolbar" aria-label="{{ __('accounts.center.actions') }}">
        <div>
            <h2>{{ __('accounts.center.clients') }}</h2>
            <p>{{ $clientCount === 0 ? __('accounts.center.first_client') : __('accounts.center.cards_description') }}</p>
        </div>
        @if ($canAddClient)
            <button class="client-add-button" type="button" data-client-modal-open>{{ __('sidebar.clients.add') }} <span aria-hidden="true">+</span></button>
        @endif
    </section>

    @if ($clients === [])
        <section class="clients-empty">
            <span aria-hidden="true">+</span>
            <h2>{{ __('accounts.center.empty_title') }}</h2>
            <p>{{ __('accounts.center.empty_description') }}</p>
            <button class="client-add-button" type="button" data-client-modal-open>{{ __('sidebar.clients.add') }}</button>
        </section>
    @else
        <section class="client-grid" aria-label="{{ __('accounts.center.grid') }}">
            @foreach ($clients as $client)
                @php
                    $clientId = (int) $client['id'];
                    $clientAccounts = $accountsByClient[$clientId] ?? [];
                @endphp
                <article class="client-card">
                    <a
                        class="client-card-link"
                        href="{{ route('numbers.index', ['client' => $clientId]) }}"
                        aria-label="{{ __('accounts.center.open_numbers', ['name' => (string) $client['name']]) }}"
                    >
                        <header>
                            <span class="client-monogram" aria-hidden="true">{{ mb_strtoupper(mb_substr((string) $client['name'], 0, 1)) }}</span>
                            <div>
                                <h2>{{ $client['name'] }}</h2>
                                <p>{{ trans_choice('sidebar.clients.registered_numbers', count($clientAccounts)) }}</p>
                            </div>
                        </header>
                        @if ($clientAccounts === [])
                            <p class="client-no-accounts">{{ __('accounts.center.no_accounts') }}</p>
                        @else
                            <ul class="client-account-list">
                                @foreach ($clientAccounts as $account)
                                    <li>
                                        <span class="account-dot is-{{ $account['connection_status'] }}" aria-hidden="true"></span>
                                        <span class="client-account-detail">
                                            <strong>{{ (string) ($account['display_name'] ?: __('accounts.unnamed')) }}</strong>
                                            <small>{{ (string) ($account['phone_number'] ?: __('accounts.phone_missing')) }}</small>
                                        </span>
                                        <small>{{ $statusLabels[(string) $account['connection_status']] ?? __('accounts.center.undefined') }}</small>
                                    </li>
                                @endforeach
                            </ul>
                        @endif
                    </a>
                    <div class="client-actions">
                        @foreach ($clientAccounts as $account)
                            @if (in_array($account['connection_status'], ['registered', 'disconnected'], true))
                                <form method="post" action="{{ route('accounts.update') }}">
                                    @csrf
                                    <input type="hidden" name="action" value="connect_whatsapp">
                                    <input type="hidden" name="connection_id" value="{{ $account['connection_id'] }}">
                                    <button class="connect-whatsapp-button" type="submit">{{ __('accounts.center.connect_number', ['name' => (string) ($account['display_name'] ?: 'WhatsApp')]) }}<span aria-hidden="true">↗</span></button>
                                </form>
                            @endif
                        @endforeach
                        @if (!$numberLimitReached)
                            <button
                                class="register-number-button"
                                type="button"
                                data-number-modal-open
                                data-client-id="{{ $clientId }}"
                                data-client-name="{{ $client['name'] }}"
                            >{{ __('accounts.register') }} <span aria-hidden="true">+</span></button>
                        @else
                            <span class="feature-lock" tabindex="0" role="note" aria-label="{{ __('accounts.limit_label') }}" data-lock-message="{{ __('accounts.limit_message') }}"><button class="register-number-button is-locked" type="button" disabled>{{ __('accounts.register') }} <span aria-hidden="true">+</span></button></span>
                        @endif
                        <button
                            class="delete-client-button"
                            type="button"
                            data-delete-client-open
                            data-client-id="{{ $clientId }}"
                            data-client-name="{{ $client['name'] }}"
                        >{{ __('sidebar.clients.delete') }}</button>
                    </div>
                </article>
            @endforeach
        </section>
    @endif
</main>

<dialog class="client-dialog" data-client-dialog aria-labelledby="client-dialog-title">
    <form method="post" action="{{ route('accounts.update') }}">
        <button class="dialog-close" type="button" data-client-modal-close aria-label="{{ __('common.close') }}">×</button>
        <p class="dashboard-kicker">{{ __('sidebar.clients.new') }}</p>
        <h2 id="client-dialog-title">{{ __('accounts.center.who') }}</h2>
        <p>{{ __('accounts.center.separation') }}</p>
        <label class="field">
            <span>{{ __('sidebar.clients.name') }}</span>
            <input
                type="text"
                name="client_name"
                required
                minlength="2"
                maxlength="120"
                autocomplete="organization"
                placeholder="{{ __('accounts.center.client_placeholder') }}"
            >
        </label>
        <input type="hidden" name="action" value="create_client">
        @csrf
        <button class="client-add-button" type="submit">{{ __('sidebar.clients.add') }}</button>
    </form>
</dialog>
<dialog class="confirm-dialog" data-delete-client-dialog aria-labelledby="delete-client-title">
    <form method="post" action="{{ route('accounts.update') }}">
        <p class="dashboard-kicker">{{ __('accounts.delete.kicker') }}</p>
        <h2 id="delete-client-title">{{ __('sidebar.clients.delete_heading') }}</h2>
        <p>{{ $deleteBefore }}<strong data-delete-client-name></strong>{{ $deleteAfter }}</p>
        <input type="hidden" name="action" value="delete_client">
        <input type="hidden" name="client_id" data-delete-client-id>
        @csrf
        <div class="confirm-actions">
            <button type="button" class="confirm-cancel" data-delete-client-close>{{ __('common.cancel') }}</button>
            <button type="submit" class="confirm-delete">{{ __('sidebar.clients.delete') }}</button>
        </div>
    </form>
</dialog>
<dialog class="client-dialog" data-number-dialog aria-labelledby="number-dialog-title">
    <form method="post" action="{{ route('accounts.update') }}">
        <button class="dialog-close" type="button" data-number-modal-close aria-label="{{ __('common.close') }}">×</button>
        <p class="dashboard-kicker">{{ __('accounts.register_kicker') }}</p>
        <h2 id="number-dialog-title">{{ __('accounts.register') }}</h2>
        <p>{{ $numberBefore }}<strong data-number-client-name></strong>{{ $numberAfter }}</p>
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
        <input type="hidden" name="client_id" data-number-client-id>
        <input type="hidden" name="action" value="register_number">
        @csrf
        <button class="client-add-button" type="submit">{{ __('accounts.register') }}</button>
    </form>
</dialog>

    @push('scripts')
        <script src="{{ \App\Support\AssetVersion::scriptUrl('accounts.js') }}" defer></script>
    @endpush
</x-layouts.dashboard>
