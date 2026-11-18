@props(['activePage' => ''])
@php
    $appName = (string) config('app.name', 'Grupizo');
    $authUser = auth()->user();

    $navigation = [
        [route('home'), 'Dashboard', 'dashboard', 'sidebar.navigation.dashboard'],
        ['#', 'Contas', 'accounts', 'sidebar.navigation.accounts'],
        ['#', 'Grupos', 'groups', 'sidebar.navigation.groups'],
        ['#', 'Campanhas', 'campaigns', 'sidebar.navigation.campaigns'],
        ['#', 'Contatos', 'contacts', 'sidebar.navigation.contacts'],
        ['#', 'Lista de Bloqueio', 'blacklist', 'sidebar.navigation.blacklist'],
        ['#', 'Automações', 'automations', 'sidebar.navigation.automations'],
        ['#', 'Relatórios', 'reports', 'sidebar.navigation.reports'],
    ];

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

    $rawSupportEmail = trim((string) config('grupizo.support_email', ''));
    $supportEmail = filter_var($rawSupportEmail, FILTER_VALIDATE_EMAIL) !== false ? $rawSupportEmail : '';
@endphp
<aside class="sidebar" data-sidebar aria-label="{{ __('sidebar.menu') }}">
    <div class="sidebar-header">
        <a class="brand" href="{{ route('home') }}"><span class="brand-mark" aria-hidden="true"><img src="/assets/brand/app-icon.svg" alt="" width="1254" height="1254" decoding="async"></span><span class="brand-name">{{ $appName }}</span></a>
        <button class="sidebar-toggle" type="button" data-sidebar-toggle aria-label="{{ __('sidebar.collapse_menu') }}" aria-expanded="true" title="{{ __('sidebar.collapse_menu') }}">
            <svg class="toggle-icon toggle-collapse" viewBox="0 0 24 24" aria-hidden="true"><path d="M5 4v16M19 4H5M14 8l-4 4 4 4"></path></svg>
            <svg class="toggle-icon toggle-expand" viewBox="0 0 24 24" aria-hidden="true"><path d="M5 4v16M5 4h14M10 8l4 4-4 4"></path></svg>
        </button>
    </div>
    <button class="sidebar-client-switcher" type="button" data-client-context-open data-sidebar-tooltip="{{ __('sidebar.select_client') }}" aria-haspopup="dialog" title="{{ __('sidebar.select_client') }}">
        <span class="sidebar-client-workspace-icon" data-icon-motion="stack" aria-hidden="true">{!! $icons['workspace'] !!}</span>
        <span class="sidebar-client-copy"><small>{{ __('sidebar.active_client') }}</small><strong>{{ __('sidebar.select_client') }}</strong></span>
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
            <span class="sidebar-profile-avatar" aria-hidden="true">{{ $userInitials }}</span>
            <span class="sidebar-profile-copy"><strong>{{ $userName }}</strong><small>{{ __('installation.independent') }}</small></span>
            <svg class="sidebar-profile-chevron" viewBox="0 0 24 24" aria-hidden="true"><path d="m8 10 4 4 4-4"></path></svg>
        </button>
    </footer>
</aside>

<div class="sidebar-profile-menu" id="sidebar-profile-menu" data-sidebar-profile-menu popover="manual" role="menu" aria-label="{{ __('sidebar.profile.menu') }}">
    <header class="sidebar-profile-menu-header">
        <span class="sidebar-profile-avatar" aria-hidden="true">{{ $userInitials }}</span>
        <span><strong>{{ $userName }}</strong><small>{{ __('installation.independent') }}</small></span>
    </header>
    <div class="sidebar-profile-menu-list">
        @auth
            <x-theme-selector />
        @endauth
        <x-locale-selector />
        @if ($supportEmail !== '')
            <a href="mailto:{{ $supportEmail }}" role="menuitem"><span class="sidebar-profile-menu-icon" aria-hidden="true"><svg viewBox="0 0 24 24"><path d="M4 13a8 8 0 0 1 16 0v5a2 2 0 0 1-2 2h-3"></path><path d="M4 13v4a2 2 0 0 0 2 2h1v-7H4M20 13v4a2 2 0 0 1-2 2h-1v-7h3"></path></svg></span>{{ __('sidebar.profile.help') }}</a>
        @endif
    </div>
</div>

<dialog class="client-context-dialog" data-client-context-dialog data-selection-required="false" aria-labelledby="client-context-title">
    <section class="client-context-shell">
        <button class="dialog-close" type="button" data-client-context-close aria-label="{{ __('common.close') }}">×</button>
        <header class="client-context-header">
            <p class="dashboard-kicker">{{ __('sidebar.clients.workspace') }}</p>
            <h2 id="client-context-title">{{ __('sidebar.clients.first') }}</h2>
            <p>{{ __('sidebar.clients.intro') }}</p>
        </header>
        <div class="client-context-empty"><span aria-hidden="true">{!! $icons['client'] !!}</span><strong>{{ __('sidebar.clients.empty_title') }}</strong><p>{{ __('sidebar.clients.empty_description') }}</p></div>
        <footer class="client-context-footer">
            <span>{{ trans_choice('sidebar.clients.registered_clients', 0) }}</span>
        </footer>
    </section>
</dialog>
