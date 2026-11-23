@props(['section' => 'account'])
@php
    $context = isset($accountContext) && $accountContext instanceof \App\Domain\Accounts\AccountContext
        ? $accountContext
        : null;
    $authUser = auth()->user();
    if ($context === null && $authUser instanceof \App\Models\User) {
        $context = app(\App\Domain\Accounts\AccountService::class)->ensureForUser($authUser);
    }

    $settingsIsOwner = $context?->isOwner() ?? false;
    $isAdministrator = $authUser instanceof \App\Models\User
        && app(\App\Domain\Accounts\InstallationAdministration::class)->isAdministrator((int) $authUser->id);

    $settingsCategory = match ($section) {
        'company' => 'company',
        'team' => 'team',
        'integrations', 'mcp' => 'integrations',
        'domains' => 'domains',
        'installation', 'workers' => 'installation',
        default => 'account',
    };

    $settingsTabs = [
        ['account', route('settings.account'), __('settings.nav.account'), '<svg viewBox="0 0 24 24"><circle cx="12" cy="8" r="3.5"></circle><path d="M5 20c.8-3.4 3.1-5.2 7-5.2s6.2 1.8 7 5.2"></path></svg>'],
    ];
    if ($settingsIsOwner) {
        $settingsTabs[] = ['company', route('settings.company'), __('settings.nav.company'), '<svg viewBox="0 0 24 24"><rect x="4" y="3" width="16" height="18" rx="2"></rect><path d="M8 7h2M14 7h2M8 11h2M14 11h2M9 21v-5h6v5"></path></svg>'];
        $settingsTabs[] = ['team', route('settings.team'), __('settings.nav.team'), '<svg viewBox="0 0 24 24"><circle cx="9" cy="8" r="3"></circle><circle cx="17" cy="10" r="2.5"></circle><path d="M3.5 20c.6-3.2 2.5-5 5.5-5 3.1 0 5 1.8 5.6 5M15 15.4c3 .1 4.8 1.7 5.5 4.6"></path></svg>'];
    }
    $settingsTabs[] = ['integrations', route('settings.integrations'), __('settings.nav.integrations'), '<svg viewBox="0 0 24 24"><path d="M8 3v4M16 3v4M5 7h14v3a7 7 0 0 1-7 7 7 7 0 0 1-7-7Z"></path><path d="M12 17v4M9 21h6"></path></svg>'];
    if ($settingsIsOwner) {
        $settingsTabs[] = ['domains', route('settings.domains'), __('settings.nav.domains'), '<svg viewBox="0 0 24 24"><path d="M10 13a5 5 0 0 0 7.5.5l2-2a5 5 0 0 0-7-7l-1.2 1.2"></path><path d="M14 11a5 5 0 0 0-7.5-.5l-2 2a5 5 0 0 0 7 7l1.2-1.2"></path></svg>'];
        if ($isAdministrator) {
            $settingsTabs[] = ['installation', route('settings.installation'), __('installation.title'), '<svg viewBox="0 0 24 24"><path d="M4 4h16v16H4Z"/></svg>'];
        }
    }

    $settingsSubtabs = match ($settingsCategory) {
        'account' => [
            ['account', route('settings.account'), __('settings.nav.profile')],
            ['security', route('settings.security'), __('settings.nav.security')],
        ],
        'integrations' => [
            ['integrations', route('settings.integrations'), __('settings.nav.apps')],
            ['mcp', route('settings.mcp'), 'MCP'],
        ],
        'installation' => [
            ['installation', route('settings.installation'), __('installation.general')],
            ['workers', route('settings.workers'), __('installation.workers_title')],
        ],
        default => [],
    };

    $subnavCategoryLabel = $settingsCategory === 'account'
        ? __('settings.nav.account_category')
        : ($settingsCategory === 'installation' ? __('installation.title') : __('settings.nav.integrations_category'));
@endphp
<header class="settings-page-header">
    <h1>{{ __('settings.title') }}</h1>
    <p>{{ __('settings.nav.description') }}</p>
</header>
<nav class="settings-navigation" aria-label="{{ __('settings.nav.sections') }}">
    @foreach ($settingsTabs as [$key, $href, $label, $icon])
        <a href="{{ $href }}" @if ($settingsCategory === $key) class="is-active" aria-current="page" @endif><span aria-hidden="true">{!! $icon !!}</span>{{ $label }}</a>
    @endforeach
</nav>
@if ($settingsSubtabs !== [])
    <nav class="settings-subnavigation" aria-label="{{ __('settings.nav.options', ['category' => $subnavCategoryLabel]) }}">
        @foreach ($settingsSubtabs as [$key, $href, $label])
            <a href="{{ $href }}" @if ($section === $key) class="is-active" aria-current="page" @endif>{{ $label }}</a>
        @endforeach
    </nav>
@endif
