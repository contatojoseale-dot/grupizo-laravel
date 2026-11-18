<!doctype html>
<html lang="{{ isset($uiLocale) && is_string($uiLocale) ? $uiLocale : \App\Domain\I18n\LocaleResolver::DEFAULT_UI_LOCALE }}" data-theme="{{ isset($appearanceTheme) && is_string($appearanceTheme) ? $appearanceTheme : \App\Domain\Preferences\ThemeResolver::DEFAULT }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>{{ __('public.forbidden.title') }} · {{ config('app.name', 'Grupizo') }}</title>
    <link rel="icon" type="image/png" sizes="64x64" href="/assets/brand/favicon-64.png">
    <x-stylesheets :files="['base.css', 'components/forms.css', 'components/brand.css', 'components/dashboard-shell.css', 'pages/settings.css', 'components/themes.css']" />
</head>
<body class="dashboard-body settings-page">
    <div class="settings-forbidden">
        <span aria-hidden="true">🔒</span>
        <h1>{{ __('public.forbidden.title') }}</h1>
        <p>{{ __('public.forbidden.description') }}</p>
        <a href="{{ \Illuminate\Support\Facades\Route::has('settings.account') ? route('settings.account') : route('home') }}">{{ __('public.forbidden.back') }}</a>
    </div>
</body>
</html>
