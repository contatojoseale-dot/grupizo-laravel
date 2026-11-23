@props(['activePage' => ''])
@php
    $appName = (string) config('app.name', 'Grupizo');
    $authUser = auth()->user();
    $context = isset($accountContext) && $accountContext instanceof \App\Domain\Accounts\AccountContext
        ? $accountContext
        : null;

    if ($context === null && $authUser instanceof \App\Models\User) {
        $context = app(\App\Domain\Accounts\AccountService::class)->ensureForUser($authUser);
    }

    $sidebarIsOwner = $context?->isOwner() ?? false;
    $hasFullClientAccess = $context === null || $context->hasFullClientAccess();
    $sidebarClients = $authUser instanceof \App\Models\User
        ? app(\App\Domain\Clients\ClientService::class)->allForUser((int) $authUser->id)
        : [];
    $sidebarActiveClient = $authUser instanceof \App\Models\User
        ? app(\App\Domain\Clients\ClientContext::class)->current((int) $authUser->id)
        : null;
    $sidebarCanAddClient = $sidebarIsOwner && \App\Domain\Accounts\InstallationPolicy::allows('clients');
    $sidebarSelectionRequired = $sidebarActiveClient === null && $sidebarClients !== [];
    $sidebarReturnTo = request()->getRequestUri() !== '' ? request()->getRequestUri() : route('dashboard', [], false);
    $sidebarClientSuccess = session('client_context_success');
    $sidebarClientError = session('client_context_error');
    $isAdministrator = $authUser instanceof \App\Models\User
        && app(\App\Domain\Accounts\InstallationAdministration::class)->isAdministrator((int) $authUser->id);

    $navigation = [
        [route('dashboard'), 'Dashboard', 'dashboard', 'sidebar.navigation.dashboard'],
        [route('numbers.index'), 'Contas', 'accounts', 'sidebar.navigation.accounts'],
        [route('groups.index'), 'Grupos', 'groups', 'sidebar.navigation.groups'],
        [route('campaigns.index'), 'Campanhas', 'campaigns', 'sidebar.navigation.campaigns'],
        [route('contacts.index'), 'Contatos', 'contacts', 'sidebar.navigation.contacts'],
    ];
    if ($hasFullClientAccess) {
        $navigation[] = [route('blacklist.index'), 'Lista de Bloqueio', 'blacklist', 'sidebar.navigation.blacklist'];
    }
    $navigation[] = [route('automations.index'), 'Automações', 'automations', 'sidebar.navigation.automations'];
    $navigation[] = [route('reports.index'), 'Relatórios', 'reports', 'sidebar.navigation.reports'];

    $icons = [
        'dashboard' => '<svg viewBox="0 0 24 24" aria-hidden="true"><rect x="3" y="3" width="7" height="7" rx="1"></rect><rect x="14" y="3" width="7" height="7" rx="1"></rect><rect x="3" y="14" width="7" height="7" rx="1"></rect><rect x="14" y="14" width="7" height="7" rx="1"></rect></svg>',
        'accounts' => '<svg viewBox="0 0 24 24" aria-hidden="true"><circle cx="12" cy="8" r="3.5"></circle><path d="M5 20c.8-3.2 3.1-5 7-5s6.2 1.8 7 5"></path></svg>',
        'groups' => '<svg viewBox="0 0 24 24" aria-hidden="true"><circle cx="9" cy="8" r="3"></circle><circle cx="17" cy="10" r="2.5"></circle><path d="M3.5 20c.6-3.2 2.5-5 5.5-5 3.1 0 5 1.8 5.6 5M15 15.4c3 .1 4.8 1.7 5.5 4.6"></path></svg>',
        'campaigns' => '<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M4 14h4l8 4V6l-8 4H4z"></path><path d="M8 14l1.4 4.5H12M19 9.5a4 4 0 0 1 0 5"></path></svg>',
        'contacts' => '<svg viewBox="0 0 24 24" aria-hidden="true"><rect x="4" y="3" width="16" height="18" rx="2"></rect><path d="M8 3v18M12 8h4M12 12h4M12 16h3"></path></svg>',
        'blacklist' => \App\Support\AssetVersion::projectIconSvg('lista-de-bloqueio.svg'),
        'automations' => \App\Support\AssetVersion::projectIconSvg('automacao.svg'),
        'reports' => '<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M6 3h9l3 3v15H6z"></path><path d="M9 16v-3M12 16V9M15 16v-5"></path></svg>',
        'workspace' => '<svg viewBox="0 0 24 24" aria-hidden="true"><path d="m12 3 9 5-9 5-9-5 9-5Z"></path><path d="m3 12 9 5 9-5"></path><path d="m3 16 9 5 9-5"></path></svg>',
        'client' => '<svg viewBox="0 0 24 24" aria-hidden="true"><rect x="4" y="6" width="16" height="13" rx="3"></rect><path d="M9 6V4h6v2M8 12h8M12 9v6"></path></svg>',
    ];

    $userName = $appName;
    if ($authUser instanceof \App\Models\User) {
        $parts = array_filter([
            trim((string) ($authUser->first_name ?? '')),
            trim((string) ($authUser->last_name ?? '')),
        ], static fn (string $part): bool => $part !== '');
        $userName = trim(implode(' ', $parts));
        if ($userName === '') {
            $userName = trim((string) ($authUser->company_name ?? ''));
        }
        if ($userName === '') {
            $userName = $authUser->email;
        }
    }

    $userInitials = '';
    foreach (array_slice(preg_split('/\s+/u', $userName) ?: [], 0, 2) as $part) {
        $userInitials .= mb_strtoupper(mb_substr($part, 0, 1, 'UTF-8'), 'UTF-8');
    }
    if ($userInitials === '') {
        $userInitials = 'G';
    }

    $sidebarProfileImageUrl = null;
    if ($authUser instanceof \App\Models\User) {
        $sidebarProfile = app(\App\Domain\Accounts\AccountService::class)->profile((int) $authUser->id);
        $resolvedAvatar = app(\App\Domain\Media\ManagedMedia::class)->resolveStoredPath($sidebarProfile['profile_image_path'], 'profile-images');
        if ($resolvedAvatar !== null) {
            $sidebarProfileImageUrl = route('settings.profile-image', ['v' => (int) filemtime($resolvedAvatar)]);
        }
    }

    $rawSupportEmail = trim((string) config('grupizo.support_email', ''));
    $supportEmail = filter_var($rawSupportEmail, FILTER_VALIDATE_EMAIL) !== false ? $rawSupportEmail : '';
    [$deleteBeforeName, $deleteAfterName] = array_pad(explode(':name', __('sidebar.clients.delete_description'), 2), 2, '');
@endphp
@if ((is_string($sidebarClientSuccess) && $sidebarClientSuccess !== '') || (is_string($sidebarClientError) && $sidebarClientError !== ''))
<div class="client-context-toast {{ is_string($sidebarClientError) && $sidebarClientError !== '' ? 'is-error' : 'is-success' }}" role="status" data-client-context-toast>
    <span aria-hidden="true">{{ is_string($sidebarClientError) && $sidebarClientError !== '' ? '!' : '✓' }}</span><p>{{ $sidebarClientError ?: $sidebarClientSuccess }}</p><button type="button" data-client-context-toast-close aria-label="{{ __('sidebar.close_notice') }}">×</button>
</div>
@endif
<aside class="sidebar" data-sidebar aria-label="{{ __('sidebar.menu') }}">
    <div class="sidebar-header">
        <a class="brand" href="{{ route('dashboard') }}"><span class="brand-mark" aria-hidden="true"><img src="/assets/brand/app-icon.svg" alt="" width="1254" height="1254" decoding="async"></span><span class="brand-name">{{ $appName }}</span></a>
        <button class="sidebar-toggle" type="button" data-sidebar-toggle aria-label="{{ __('sidebar.collapse_menu') }}" aria-expanded="true" title="{{ __('sidebar.collapse_menu') }}">
            <svg class="toggle-icon toggle-collapse" viewBox="0 0 24 24" aria-hidden="true"><path d="M5 4v16M19 4H5M14 8l-4 4 4 4"></path></svg>
            <svg class="toggle-icon toggle-expand" viewBox="0 0 24 24" aria-hidden="true"><path d="M5 4v16M5 4h14M10 8l4 4-4 4"></path></svg>
        </button>
    </div>
    <button class="sidebar-client-switcher{{ $sidebarSelectionRequired ? ' is-empty' : '' }}" type="button" data-client-context-open data-sidebar-tooltip="{{ $sidebarActiveClient !== null ? __('sidebar.clients.active_tooltip', ['name' => $sidebarActiveClient['name']]) : __('sidebar.select_client') }}" aria-haspopup="dialog" title="{{ __($sidebarSelectionRequired ? 'sidebar.select_client' : 'sidebar.switch_client') }}">
        <span class="sidebar-client-workspace-icon" data-icon-motion="stack" aria-hidden="true">{!! $icons['workspace'] !!}</span>
        <span class="sidebar-client-copy"><small>{{ __('sidebar.active_client') }}</small><strong>{{ $sidebarActiveClient !== null ? $sidebarActiveClient['name'] : __('sidebar.select_client') }}</strong></span>
        <svg class="sidebar-client-chevron" viewBox="0 0 24 24" aria-hidden="true"><path d="m8 10 4 4 4-4"></path></svg>
    </button>
    <div class="sidebar-navigation-scroll">
        <nav>
            @foreach ($navigation as [$href, $label, $icon, $translationKey])
                <a href="{{ $href }}" class="{{ $activePage === $label ? 'is-active' : '' }}" @if ($activePage === $label) aria-current="page" @endif aria-label="{{ __($translationKey) }}" title="{{ __($translationKey) }}">
                    <span class="sidebar-nav-icon" data-icon-motion="{{ $icon }}" aria-hidden="true">{!! $icons[$icon] !!}</span><span class="sidebar-nav-label">{{ __($translationKey) }}</span>
                </a>
            @endforeach
        </nav>
    </div>
    <footer class="sidebar-footer">
        <button class="sidebar-profile-trigger" type="button" data-sidebar-profile-trigger data-sidebar-tooltip="{{ __('sidebar.profile.tooltip', ['name' => $userName]) }}" aria-haspopup="menu" aria-expanded="false" aria-controls="sidebar-profile-menu" aria-label="{{ __('sidebar.profile.open', ['name' => $userName]) }}" title="{{ $userName }}">
            <span class="sidebar-profile-avatar" aria-hidden="true">@if ($sidebarProfileImageUrl !== null)<img src="{{ $sidebarProfileImageUrl }}" alt="">@else{{ $userInitials }}@endif</span>
            <span class="sidebar-profile-copy"><strong>{{ $userName }}</strong><small>{{ __('installation.independent') }}</small></span>
            <svg class="sidebar-profile-chevron" viewBox="0 0 24 24" aria-hidden="true"><path d="m8 10 4 4 4-4"></path></svg>
        </button>
    </footer>
</aside>

<div class="sidebar-profile-menu" id="sidebar-profile-menu" data-sidebar-profile-menu popover="manual" role="menu" aria-label="{{ __('sidebar.profile.menu') }}">
    <header class="sidebar-profile-menu-header">
        <span class="sidebar-profile-avatar" aria-hidden="true">@if ($sidebarProfileImageUrl !== null)<img src="{{ $sidebarProfileImageUrl }}" alt="">@else{{ $userInitials }}@endif</span>
        <span><strong>{{ $userName }}</strong><small>{{ __('installation.independent') }}</small></span>
    </header>
    <div class="sidebar-profile-menu-list">
        <a href="{{ route('settings.account') }}" role="menuitem"><span class="sidebar-profile-menu-icon" data-icon-motion="gear" aria-hidden="true"><span class="sidebar-settings-icon"></span></span>{{ __('sidebar.profile.settings') }}</a>
        @auth
            <x-theme-selector />
        @endauth
        <x-locale-selector />
        @if ($isAdministrator)
            <a href="{{ route('settings.installation') }}" role="menuitem">{{ __('installation.title') }}</a>
        @endif
        @if ($supportEmail !== '')
            <a href="mailto:{{ $supportEmail }}" role="menuitem"><span class="sidebar-profile-menu-icon" aria-hidden="true"><svg viewBox="0 0 24 24"><path d="M4 13a8 8 0 0 1 16 0v5a2 2 0 0 1-2 2h-3"></path><path d="M4 13v4a2 2 0 0 0 2 2h1v-7H4M20 13v4a2 2 0 0 1-2 2h-1v-7h3"></path></svg></span>{{ __('sidebar.profile.help') }}</a>
        @endif
        <form method="post" action="{{ route('logout') }}" role="none">
            @csrf
            <button class="is-danger" type="submit" role="menuitem"><span class="sidebar-profile-menu-icon" data-icon-motion="logout" aria-hidden="true"><svg viewBox="0 0 24 24"><path d="M10 5H5v14h5M14 8l4 4-4 4M8 12h10"></path></svg></span>{{ __('sidebar.logout') }}</button>
        </form>
    </div>
</div>

<dialog class="client-context-dialog" data-client-context-dialog data-selection-required="{{ $sidebarSelectionRequired ? 'true' : 'false' }}" aria-labelledby="client-context-title">
    <section class="client-context-shell">
        @if (!$sidebarSelectionRequired)
            <button class="dialog-close" type="button" data-client-context-close aria-label="{{ __('common.close') }}">×</button>
        @endif
        <header class="client-context-header">
            <p class="dashboard-kicker">{{ __('sidebar.clients.workspace') }}</p>
            <h2 id="client-context-title">{{ __($sidebarClients === [] ? 'sidebar.clients.first' : 'sidebar.clients.select_heading') }}</h2>
            <p>{{ __('sidebar.clients.intro') }}</p>
        </header>

        @if ($sidebarClients !== [])
            <div class="client-context-list" role="list" aria-label="{{ __('sidebar.clients.list') }}">
                @foreach ($sidebarClients as $sidebarClient)
                    @php $isActiveSidebarClient = $sidebarActiveClient !== null && $sidebarActiveClient['id'] === $sidebarClient['id']; @endphp
                    <article class="client-context-option{{ $isActiveSidebarClient ? ' is-active' : '' }}" role="listitem">
                        <form method="post" action="{{ route('client-context.update') }}" class="client-context-select-form">
                            @csrf
                            <input type="hidden" name="action" value="select">
                            <input type="hidden" name="client_id" value="{{ $sidebarClient['id'] }}">
                            <input type="hidden" name="return_to" value="{{ $sidebarReturnTo }}">
                            <button type="submit" class="client-context-select" @if ($isActiveSidebarClient) aria-current="true" @endif>
                                <span class="client-context-monogram" aria-hidden="true">{{ mb_strtoupper(mb_substr($sidebarClient['name'], 0, 1, 'UTF-8'), 'UTF-8') }}</span>
                                <span><strong>{{ $sidebarClient['name'] }}</strong><small>{{ trans_choice('sidebar.clients.registered_numbers', $sidebarClient['accounts_count']) }}</small></span>
                                @if ($isActiveSidebarClient)
                                    <em>{{ __('sidebar.clients.active') }}</em>
                                @endif
                            </button>
                        </form>
                        @if ($sidebarIsOwner)
                            <div class="client-context-option-actions">
                                <button type="button" data-client-context-edit data-client-id="{{ $sidebarClient['id'] }}" data-client-name="{{ $sidebarClient['name'] }}" aria-label="{{ __('sidebar.clients.edit_named', ['name' => $sidebarClient['name']]) }}" title="{{ __('sidebar.clients.edit') }}"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="m4 16.5-.5 4 4-.5L18.7 8.8l-3.5-3.5Z"></path><path d="m13.8 6.7 3.5 3.5"></path></svg></button>
                                <button type="button" class="is-danger" data-client-context-delete data-client-id="{{ $sidebarClient['id'] }}" data-client-name="{{ $sidebarClient['name'] }}" aria-label="{{ __('sidebar.clients.delete_named', ['name' => $sidebarClient['name']]) }}" title="{{ __('sidebar.clients.delete') }}"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M4 7h16M9 7V4h6v3M7 7l1 13h8l1-13M10 11v5M14 11v5"></path></svg></button>
                            </div>
                        @endif
                    </article>
                @endforeach
            </div>
        @else
            <div class="client-context-empty"><span aria-hidden="true">{!! $icons['client'] !!}</span><strong>{{ __('sidebar.clients.empty_title') }}</strong><p>{{ __('sidebar.clients.empty_description') }}</p></div>
        @endif

        <footer class="client-context-footer">
            <span>{{ trans_choice('sidebar.clients.registered_clients', count($sidebarClients)) }}</span>
            @if ($sidebarCanAddClient)
                <button class="client-add-button" type="button" data-client-context-add><span aria-hidden="true">+</span> {{ __('sidebar.clients.add') }}</button>
            @endif
        </footer>
    </section>
</dialog>

<dialog class="client-dialog client-context-form-dialog" data-client-context-add-dialog aria-labelledby="client-context-add-title">
    <form method="post" action="{{ route('client-context.update') }}">
        @csrf
        <button class="dialog-close" type="button" data-client-context-form-close aria-label="{{ __('common.close') }}">×</button>
        <p class="dashboard-kicker">{{ __('sidebar.clients.new') }}</p>
        <h2 id="client-context-add-title">{{ __('sidebar.clients.create_heading') }}</h2>
        <p>{{ __('sidebar.clients.create_description') }}</p>
        <label class="field"><span>{{ __('sidebar.clients.name') }}</span><input type="text" name="client_name" required minlength="2" maxlength="120" autocomplete="organization" placeholder="{{ __('sidebar.clients.name_placeholder') }}"></label>
        <input type="hidden" name="action" value="create">
        <input type="hidden" name="return_to" value="{{ $sidebarReturnTo }}">
        <div class="dialog-actions"><button class="confirm-cancel" type="button" data-client-context-form-close>{{ __('common.cancel') }}</button><button class="client-add-button" type="submit">{{ __('sidebar.clients.add') }}</button></div>
    </form>
</dialog>

<dialog class="client-dialog client-context-form-dialog" data-client-context-edit-dialog aria-labelledby="client-context-edit-title">
    <form method="post" action="{{ route('client-context.update') }}">
        @csrf
        <button class="dialog-close" type="button" data-client-context-form-close aria-label="{{ __('common.close') }}">×</button>
        <p class="dashboard-kicker">{{ __('sidebar.clients.edit') }}</p>
        <h2 id="client-context-edit-title">{{ __('sidebar.clients.edit_heading') }}</h2>
        <p>{{ __('sidebar.clients.edit_description') }}</p>
        <label class="field"><span>{{ __('sidebar.clients.name') }}</span><input type="text" name="client_name" required minlength="2" maxlength="120" autocomplete="organization" data-client-context-edit-name></label>
        <input type="hidden" name="client_id" data-client-context-edit-id>
        <input type="hidden" name="action" value="update">
        <input type="hidden" name="return_to" value="{{ $sidebarReturnTo }}">
        <div class="dialog-actions"><button class="confirm-cancel" type="button" data-client-context-form-close>{{ __('common.cancel') }}</button><button class="client-add-button" type="submit">{{ __('common.save_changes') }}</button></div>
    </form>
</dialog>

<dialog class="confirm-dialog client-context-delete-dialog" data-client-context-delete-dialog aria-labelledby="client-context-delete-title">
    <form method="post" action="{{ route('client-context.update') }}">
        @csrf
        <p class="dashboard-kicker">{{ __('sidebar.clients.irreversible') }}</p>
        <h2 id="client-context-delete-title">{{ __('sidebar.clients.delete_heading') }}</h2>
        <p>{{ $deleteBeforeName }}<strong data-client-context-delete-name></strong>{{ $deleteAfterName }}</p>
        <input type="hidden" name="client_id" data-client-context-delete-id>
        <input type="hidden" name="action" value="delete">
        <input type="hidden" name="return_to" value="{{ $sidebarReturnTo }}">
        <div class="confirm-actions"><button class="confirm-cancel" type="button" data-client-context-form-close>{{ __('common.cancel') }}</button><button class="confirm-delete" type="submit">{{ __('sidebar.clients.delete') }}</button></div>
    </form>
</dialog>
