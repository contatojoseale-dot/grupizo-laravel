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
        ['account', route('settings.account'), __('settings.nav.account'), svg('lucide-user', '', [])->toHtml()],
    ];
    if ($settingsIsOwner) {
        $settingsTabs[] = ['company', route('settings.company'), __('settings.nav.company'), svg('lucide-building-2', '', [])->toHtml()];
        $settingsTabs[] = ['team', route('settings.team'), __('settings.nav.team'), svg('lucide-users', '', [])->toHtml()];
    }
    $settingsTabs[] = ['integrations', route('settings.integrations'), __('settings.nav.integrations'), svg('lucide-plug', '', [])->toHtml()];
    if ($settingsIsOwner) {
        $settingsTabs[] = ['domains', route('settings.domains'), __('settings.nav.domains'), svg('lucide-link', '', [])->toHtml()];
        if ($isAdministrator) {
            $settingsTabs[] = ['installation', route('settings.installation'), __('installation.title'), svg('lucide-square', '', [])->toHtml()];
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
