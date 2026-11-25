@props([
    'pageTitle' => null,
    'pageDescription' => null,
    'pageStyles' => [],
    'pageTranslationKeys' => [],
    'activePage' => '',
    'bodyClass' => 'dashboard-body',
    'bodyAttributes' => [],
])
@php
    $appName = (string) config('app.name', 'Grupizo');
    $resolvedTitle = is_string($pageTitle) && $pageTitle !== '' ? $pageTitle : $appName;
    $resolvedDescription = is_string($pageDescription) && $pageDescription !== '' ? $pageDescription : __('common.dashboard_description');
    $currentUiLocale = isset($uiLocale) && is_string($uiLocale) ? $uiLocale : \App\Domain\I18n\LocaleResolver::DEFAULT_UI_LOCALE;
    $currentTheme = isset($appearanceTheme) && is_string($appearanceTheme) ? $appearanceTheme : \App\Domain\Preferences\ThemeResolver::DEFAULT;

    /** @var list<string> $allStylesheets */
    $allStylesheets = array_merge(
        [
            'base.css',
            'components/forms.css',
            'components/brand.css',
            'components/toasts.css',
            'components/feedback.css',
            'components/dashboard-shell.css',
            'components/locale-selector.css',
            'components/controls.css',
            'components/client-context.css',
            'components/system-announcements.css',
            'components/task-center.css',
        ],
        array_values($pageStyles),
        [
            'components/themes.css',
            'components/animated-icons.css',
            'components/page-patterns.css',
        ]
    );

    /** @var list<string> $allTranslationKeys */
    $allTranslationKeys = array_merge($pageTranslationKeys, \App\Domain\I18n\ClientTranslations::FEEDBACK_KEYS, \App\Domain\I18n\ClientTranslations::TASK_KEYS, [
        'sidebar.expand_menu',
        'sidebar.collapse_menu',
        'sidebar.clients.this_client',
        'common.language.save_failed',
    ]);
@endphp
<!doctype html>
<html lang="{{ $currentUiLocale }}" data-theme="{{ $currentTheme }}">
<head>
    <meta charset="utf-8">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="description" content="{{ $resolvedDescription }}">
    <meta name="color-scheme" content="{{ $currentTheme === 'sky' ? 'light' : 'dark' }}">
    <title>{{ $resolvedTitle }} · {{ $appName }}</title>
    <link rel="icon" type="image/png" sizes="64x64" href="/assets/brand/favicon-64.png">
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Manrope:wght@400;500;600;700;800&family=Sora:wght@500;600;700&display=swap" rel="stylesheet">
    <x-stylesheets :files="$allStylesheets" />
    @if (in_array('pages/settings.css', $pageStyles, true))
        <script src="{{ \App\Support\AssetVersion::scriptUrl('settings-input-masks.js') }}" defer></script>
    @endif
    <script src="{{ \App\Support\AssetVersion::scriptUrl('system-announcements.js') }}" defer></script>
    <x-client-translations :keys="$allTranslationKeys" />
    <script src="{{ \App\Support\AssetVersion::scriptUrl('locale-selector.js') }}" defer></script>
    <script src="{{ \App\Support\AssetVersion::scriptUrl('theme-selector.js') }}" defer></script>
    <script src="{{ \App\Support\AssetVersion::scriptUrl('toasts.js') }}" defer></script>
    <script src="{{ \App\Support\AssetVersion::scriptUrl('feedback.js') }}" defer></script>
    <script src="{{ \App\Support\AssetVersion::scriptUrl('task-center.js') }}" defer></script>
</head>
<body class="{{ $bodyClass }}"@foreach ($bodyAttributes as $bodyAttribute => $bodyAttributeValue) {{ $bodyAttribute }}="{{ $bodyAttributeValue }}"@endforeach>
<x-sidebar :active-page="$activePage" />
{{ $slot }}
<x-feedback.toast-icons />
<script src="{{ \App\Support\AssetVersion::scriptUrl('dashboard.js') }}" defer></script>
@stack('scripts')
</body>
</html>
