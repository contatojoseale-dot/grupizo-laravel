@php
    $domainTranslationKeys = [
        'settings.domains.domain_for_client',
        'settings.domains.unknown_client',
    ];
    $statusLabels = [
        'provisioning' => __('settings.domains.status.provisioning'),
        'pending_dns' => __('settings.domains.status.pending_dns'),
        'verifying' => __('settings.domains.status.verifying'),
        'pending_ssl' => __('settings.domains.status.pending_ssl'),
        'active' => __('settings.domains.status.active'),
        'error' => __('settings.domains.status.error'),
        'removing' => __('settings.domains.status.removing'),
        'removed' => __('settings.domains.status.removed'),
    ];
@endphp
<x-layouts.dashboard :page-title="__('settings.domains.title')" active-page="Configurações" body-class="dashboard-body settings-page" :page-styles="['pages/settings.css', 'pages/settings-domains.css']" :page-translation-keys="$domainTranslationKeys">
    <main class="settings-main">
        <x-settings-nav section="domains" />
        <section class="settings-content domains-content">
            <header class="domains-hero">
                <div>
                    <p class="dashboard-kicker">{{ __('settings.domains.kicker') }}</p>
                    <h2>{{ __('settings.domains.title') }}</h2>
                    <p>{{ __('settings.domains.description') }}</p>
                </div>
                <span class="domains-owner-note"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M12 3 5 6v5c0 4.6 2.6 8 7 10 4.4-2 7-5.4 7-10V6Z"></path><path d="m9 12 2 2 4-5"></path></svg>{{ __('settings.domains.owners_only') }}</span>
            </header>

            @if (is_string($flashSuccess) && $flashSuccess !== '')
                <div class="settings-alert is-success" role="status">{{ $flashSuccess }}</div>
            @endif
            @foreach ($errorsList as $error)
                <div class="settings-alert is-error" role="alert">{{ $error }}</div>
            @endforeach

            <section class="domain-guide" aria-labelledby="domain-guide-title">
                <span class="domain-guide-icon" aria-hidden="true"><svg viewBox="0 0 24 24"><path d="M10 13a5 5 0 0 0 7.5.5l2-2a5 5 0 0 0-7-7l-1.2 1.2"></path><path d="M14 11a5 5 0 0 0-7.5-.5l-2 2a5 5 0 0 0 7 7l1.2-1.2"></path></svg></span>
                <div>
                    <h3 id="domain-guide-title">{{ __('settings.domains.one_per_client') }}</h3>
                    <p>{{ __('settings.domains.guide') }} <strong>CNAME</strong> {{ __('settings.domains.guide_after_cname') }}</p>
                </div>
                <code>{{ $cnameTarget }}</code>
            </section>

            <section class="domain-client-list" aria-label="{{ __('settings.domains.by_client') }}">
                @if ($clients === [])
                    <article class="settings-card domains-empty">
                        <h3>{{ __('settings.domains.no_clients') }}</h3>
                        <p>{{ __('settings.domains.no_clients_hint') }}</p>
                    </article>
                @endif
                @foreach ($clients as $client)
                    @php
                        $domainId = (int) ($client['domain_id'] ?? 0);
                        $hostname = trim((string) ($client['hostname'] ?? ''));
                        $status = (string) ($client['domain_status'] ?? '');
                        $replacementId = (int) ($client['replacement_id'] ?? 0);
                        $replacementHostname = trim((string) ($client['replacement_hostname'] ?? ''));
                        $replacementStatus = (string) ($client['replacement_status'] ?? '');
                        $providerError = trim((string) ($client['provider_error_message'] ?? ''));
                    @endphp
                    <article class="settings-card domain-client-card{{ $status === 'active' ? ' is-active' : '' }}">
                        <header>
                            <span class="domain-client-avatar" aria-hidden="true">{{ mb_strtoupper(mb_substr($client['name'], 0, 1, 'UTF-8'), 'UTF-8') }}</span>
                            <div><small>{{ __('settings.domains.client') }}</small><h3>{{ $client['name'] }}</h3></div>
                            @if ($hostname !== '')
                                <span class="domain-status is-{{ $status }}"><i aria-hidden="true"></i>{{ $statusLabels[$status] ?? __('settings.domains.reviewing') }}</span>
                            @else
                                <span class="domain-status is-empty">{{ __('settings.domains.not_configured') }}</span>
                            @endif
                        </header>
                        <div class="domain-client-body">
                            @if ($hostname === '')
                                <div class="domain-empty-copy"><strong>{{ __('settings.domains.add_address') }}</strong><p>{{ __('settings.domains.example') }} <code>comunidade.empresa.com.br</code></p></div>
                                <button class="settings-primary" type="button" data-domain-open data-client-id="{{ $client['id'] }}" data-client-name="{{ $client['name'] }}">{{ __('settings.domains.configure') }}</button>
                            @else
                                <div class="domain-address"><small>{{ __('settings.domains.primary_domain') }}</small><strong>{{ $hostname }}</strong><p>{{ __('settings.domains.cname_for') }} <code>{{ $cnameTarget }}</code></p></div>
                                <div class="domain-card-actions">
                                    @if ($status !== 'active')
                                        <form method="post" action="{{ route('settings.domains.update') }}">
                                            @csrf
                                            <input type="hidden" name="action" value="verify_domain">
                                            <input type="hidden" name="domain_id" value="{{ $domainId }}">
                                            <button class="settings-secondary" type="submit">{{ __('settings.domains.verify_now') }}</button>
                                        </form>
                                    @endif
                                    <button class="settings-secondary" type="button" data-domain-open data-client-id="{{ $client['id'] }}" data-client-name="{{ $client['name'] }}" data-current-hostname="{{ $hostname }}">{{ $status === 'active' ? __('settings.domains.change') : __('settings.domains.correct') }}</button>
                                    <button class="domain-more" type="button" data-domain-remove-open data-domain-id="{{ $domainId }}" data-domain-hostname="{{ $hostname }}" aria-label="{{ __('settings.domains.remove_named', ['domain' => $hostname]) }}">⋯</button>
                                </div>
                            @endif
                        </div>
                        @if ($status === 'error' && $providerError !== '')
                            <p class="domain-error-copy">{{ $providerError }}</p>
                        @endif
                        @if ($replacementId > 0)
                            <footer class="domain-replacement">
                                <span>{{ __('settings.domains.change_in_progress') }}</span>
                                <strong>{{ $replacementHostname }}</strong>
                                <em class="domain-status is-{{ $replacementStatus }}">{{ $statusLabels[$replacementStatus] ?? __('settings.domains.reviewing') }}</em>
                                <div>
                                    <form method="post" action="{{ route('settings.domains.update') }}">
                                        @csrf
                                        <input type="hidden" name="action" value="verify_domain">
                                        <input type="hidden" name="domain_id" value="{{ $replacementId }}">
                                        <button type="submit">{{ __('settings.domains.verify') }}</button>
                                    </form>
                                    <button type="button" data-domain-remove-open data-domain-id="{{ $replacementId }}" data-domain-hostname="{{ $replacementHostname }}">{{ __('common.cancel') }}</button>
                                </div>
                            </footer>
                        @endif
                    </article>
                @endforeach
            </section>
        </section>
    </main>

    <dialog class="settings-dialog domain-dialog" id="domain-dialog">
        <form method="post" action="{{ route('settings.domains.update') }}">
            @csrf
            <header>
                <p class="dashboard-kicker">{{ __('settings.domains.client_domain') }}</p>
                <h2 data-domain-dialog-title>{{ __('settings.domains.configure') }}</h2>
                <p>{{ __('settings.domains.address_instruction_before') }} <strong>https://</strong> {{ __('settings.domains.address_instruction_after') }}</p>
                <button type="button" data-domain-dialog-close aria-label="{{ __('common.close') }}">×</button>
            </header>
            <div class="settings-dialog-body">
                <label>{{ __('settings.domains.domain_or_subdomain') }}<input type="text" name="hostname" required maxlength="253" autocomplete="off" spellcheck="false" placeholder="comunidade.empresa.com.br" data-domain-hostname-input><small>{{ __('settings.domains.create_cname', ['target' => $cnameTarget]) }}</small></label>
                <section class="domain-dns-preview"><span>{{ __('settings.domains.type') }}<strong>CNAME</strong></span><span>{{ __('settings.domains.destination') }}<code>{{ $cnameTarget }}</code></span></section>
            </div>
            <input type="hidden" name="client_id" value="" data-domain-client-id>
            <input type="hidden" name="action" value="save_domain">
            <footer>
                <button class="settings-secondary" type="button" data-domain-dialog-close>{{ __('common.cancel') }}</button>
                <button class="settings-primary" type="submit">{{ __('settings.domains.save_and_verify') }}</button>
            </footer>
        </form>
    </dialog>

    <dialog class="settings-dialog domain-remove-dialog" id="domain-remove-dialog">
        <form method="post" action="{{ route('settings.domains.update') }}">
            @csrf
            <header>
                <p class="dashboard-kicker">{{ __('settings.domains.remove_domain') }}</p>
                <h2>{{ __('settings.domains.deactivate_address') }}</h2>
                <p>{{ __('settings.domains.remove_warning') }}</p>
                <button type="button" data-domain-remove-close aria-label="{{ __('common.close') }}">×</button>
            </header>
            <div class="settings-dialog-body"><strong class="domain-remove-host" data-domain-remove-host></strong></div>
            <input type="hidden" name="domain_id" value="" data-domain-remove-id>
            <input type="hidden" name="action" value="remove_domain">
            <footer>
                <button class="settings-secondary" type="button" data-domain-remove-close>{{ __('common.cancel') }}</button>
                <button class="settings-danger" type="submit">{{ __('settings.domains.remove_domain') }}</button>
            </footer>
        </form>
    </dialog>

    @push('scripts')
        <script src="{{ \App\Support\AssetVersion::scriptUrl('settings-domains.js') }}" defer></script>
    @endpush
</x-layouts.dashboard>
