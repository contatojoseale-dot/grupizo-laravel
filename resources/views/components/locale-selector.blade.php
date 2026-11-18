@php
    $currentUiLocale = isset($uiLocale) && is_string($uiLocale) ? $uiLocale : \App\Domain\I18n\LocaleResolver::DEFAULT_UI_LOCALE;
    $sidebarLocaleLabels = [
        'pt-BR' => 'Português (BR)',
        'en-US' => 'English (US)',
        'es-ES' => 'Español (ES)',
    ];
    $localeLabel = $sidebarLocaleLabels[$currentUiLocale] ?? (\App\Domain\I18n\LocaleResolver::KNOWN[$currentUiLocale] ?? \App\Domain\I18n\LocaleResolver::KNOWN['pt-BR']);
@endphp
<div class="sidebar-language">
    <button class="sidebar-language-trigger" type="button" role="menuitem" data-locale-trigger popovertarget="sidebar-language-menu" aria-haspopup="menu" aria-expanded="false" aria-controls="sidebar-language-menu" aria-label="{{ __('common.language.title') . ': ' . $localeLabel }}" title="{{ $localeLabel }}">
        <span class="sidebar-profile-menu-icon" aria-hidden="true"><svg viewBox="0 0 24 24"><circle cx="12" cy="12" r="9"></circle><path d="M3 12h18M12 3c5 5 5 13 0 18M12 3c-5 5-5 13 0 18"></path></svg></span>
        <span>{{ $localeLabel }}</span><svg class="sidebar-language-chevron" viewBox="0 0 24 24" aria-hidden="true"><path d="m9 6 6 6-6 6"></path></svg>
    </button>
    <div id="sidebar-language-menu" class="sidebar-language-menu" popover="auto" role="menu" aria-label="{{ __('common.language.title') }}">
        <strong>{{ __('common.language.title') }}</strong>
        <form method="post" action="{{ route('preferences.locale') }}" data-locale-form>
            @csrf
            @foreach (\App\Domain\I18n\LocaleResolver::KNOWN as $value => $label)
                <button type="submit" name="locale" value="{{ $value }}" role="menuitemradio" aria-checked="{{ $currentUiLocale === $value ? 'true' : 'false' }}" @disabled(!\App\Domain\I18n\LocaleResolver::enabled($value))><span aria-hidden="true">{{ $currentUiLocale === $value ? '✓' : '' }}</span>{{ $label }}@if (!\App\Domain\I18n\LocaleResolver::enabled($value))<small>{{ __('common.language.soon') }}</small>@endif</button>
            @endforeach
        </form>
        <p data-locale-error role="alert" hidden></p>
    </div>
</div>
