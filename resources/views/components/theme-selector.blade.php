@php
    $currentTheme = isset($appearanceTheme) && is_string($appearanceTheme) ? $appearanceTheme : \App\Domain\Preferences\ThemeResolver::DEFAULT;
@endphp
<div class="sidebar-appearance">
    <button class="sidebar-appearance-trigger" type="button" role="menuitem" data-theme-trigger popovertarget="sidebar-theme-menu" aria-haspopup="menu" aria-expanded="false" aria-controls="sidebar-theme-menu" aria-label="{{ __('sidebar.appearance.title') . ': ' . __('sidebar.appearance.' . $currentTheme) }}">
        <span class="sidebar-profile-menu-icon" aria-hidden="true"><svg viewBox="0 0 24 24"><path d="M12 3a9 9 0 1 0 9 9c0-1.1-.9-2-2-2h-2.2a2 2 0 0 1-1.8-2.8l.7-1.6A1.9 1.9 0 0 0 14 3h-2Z"></path><circle cx="7.5" cy="11" r=".8"></circle><circle cx="10" cy="7.5" r=".8"></circle><circle cx="8.5" cy="15" r=".8"></circle></svg></span>
        <span>{{ __('sidebar.appearance.title') }}</span><svg class="sidebar-language-chevron" viewBox="0 0 24 24" aria-hidden="true"><path d="m9 6 6 6-6 6"></path></svg>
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
