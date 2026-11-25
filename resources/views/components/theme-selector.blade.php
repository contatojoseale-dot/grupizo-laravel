@php
    $currentTheme = isset($appearanceTheme) && is_string($appearanceTheme) ? $appearanceTheme : \App\Domain\Preferences\ThemeResolver::DEFAULT;
@endphp
<div class="sidebar-appearance">
    <button class="sidebar-appearance-trigger" type="button" role="menuitem" data-theme-trigger popovertarget="sidebar-theme-menu" aria-haspopup="menu" aria-expanded="false" aria-controls="sidebar-theme-menu" aria-label="{{ __('sidebar.appearance.title') . ': ' . __('sidebar.appearance.' . $currentTheme) }}">
        <span class="sidebar-profile-menu-icon" aria-hidden="true"><x-lucide-palette /></span>
        <span>{{ __('sidebar.appearance.title') }}</span><x-lucide-chevron-right class="sidebar-language-chevron" aria-hidden="true" />
    </button>
    <div id="sidebar-theme-menu" class="sidebar-language-menu sidebar-theme-menu" popover="auto" role="menu" aria-label="{{ __('sidebar.appearance.title') }}">
        <strong>{{ __('sidebar.appearance.title') }}</strong>
        <form method="post" action="{{ route('preferences.theme') }}" data-theme-form>
            @csrf
            @foreach (\App\Domain\Preferences\ThemeResolver::KNOWN as $value)
                <button type="submit" name="theme" value="{{ $value }}" role="menuitemradio" aria-checked="{{ $currentTheme === $value ? 'true' : 'false' }}"><span aria-hidden="true">{{ $currentTheme === $value ? '✓' : '' }}</span>{{ __('sidebar.appearance.' . $value) }}</button>
            @endforeach
        </form>
        <p data-theme-error role="alert" hidden></p>
    </div>
</div>
