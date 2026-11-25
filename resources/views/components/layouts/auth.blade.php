@props([
    'pageTitle' => null,
    'pageDescription' => null,
    'authExtraStyles' => [],
    'pageTranslationKeys' => [],
    'authHideLocale' => false,
    'authUsesCaptcha' => false,
])
@php
    $appName = (string) config('app.name', 'Grupizo');
    $resolvedTitle = is_string($pageTitle) && $pageTitle !== '' ? $pageTitle : $appName;
    $resolvedDescription = is_string($pageDescription) && $pageDescription !== '' ? $pageDescription : __('auth.meta.description');
    $currentUiLocale = isset($uiLocale) && is_string($uiLocale) ? $uiLocale : \App\Domain\I18n\LocaleResolver::DEFAULT_UI_LOCALE;
    $nonce = isset($cspNonce) && is_string($cspNonce) ? $cspNonce : '';
    $captcha = app(\App\Domain\Security\CaptchaService::class);

    /** @var list<string> $allStylesheets */
    $allStylesheets = array_merge(
        ['base.css', 'components/forms.css', 'components/brand.css', 'components/toasts.css', 'components/feedback.css', 'pages/auth.css', 'components/locale-selector.css'],
        array_values($authExtraStyles)
    );

    /** @var list<string> $allTranslationKeys */
    $allTranslationKeys = array_merge($pageTranslationKeys, \App\Domain\I18n\ClientTranslations::FEEDBACK_KEYS, [
        'auth.password_show',
        'auth.password_hide',
        'auth.validation.document',
        'auth.password.errors.mismatch',
        'auth.password.empty',
        'auth.password.weak',
        'auth.password.fair',
        'auth.password.good',
        'auth.password.strong',
        'auth.password.unchecked',
        'auth.password.confirm_check',
        'auth.password.require_strong',
        'auth.password.checking',
        'auth.password.safe',
        'auth.password.breached_error',
        'auth.password.breached',
        'auth.password.security_unavailable',
        'auth.password.check_unavailable',
        'common.language.save_failed',
    ]);

    $authLocaleLabels = [
        'pt-BR' => 'Português (BR)',
        'en-US' => 'English (US)',
        'es-ES' => 'Español (ES)',
    ];
    $authLocaleShortLabels = [
        'pt-BR' => 'PT-BR',
        'en-US' => 'EN-US',
        'es-ES' => 'ES-ES',
    ];
@endphp
<!doctype html>
<html lang="{{ $currentUiLocale }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="description" content="{{ $resolvedDescription }}">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <meta name="color-scheme" content="dark">
    <link rel="icon" type="image/png" sizes="64x64" href="/assets/brand/favicon-64.png">
    <title>{{ $resolvedTitle }} · {{ $appName }}</title>
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700&family=Sora:wght@500;600;700&display=swap" rel="stylesheet">
    <x-stylesheets :files="$allStylesheets" />
    @if ($authUsesCaptcha && $captcha->authProvider() === 'google' && $captcha->googleEnabled() && $captcha->googleReady())
        <script nonce="{{ $nonce }}" src="https://www.google.com/recaptcha/api.js?hl={{ rawurlencode($currentUiLocale) }}" async defer></script>
    @elseif ($authUsesCaptcha && $captcha->enabled() && $captcha->ready())
        <script nonce="{{ $nonce }}" src="https://challenges.cloudflare.com/turnstile/v0/api.js" async defer></script>
    @endif
    <x-client-translations :keys="$allTranslationKeys" />
    <script src="{{ \App\Support\AssetVersion::scriptUrl('locale-selector.js') }}" defer></script>
</head>
<body class="auth-body">
<div class="auth-backdrop" aria-hidden="true">
    <span class="orb orb-cyan"></span>
    <span class="orb orb-violet"></span>
    <span class="grid-glow"></span>
</div>
<x-auth-toasts />
<x-feedback.toast-icons />
<main class="auth-layout">
    {{-- Cabeçalho e conteúdo dividem o mesmo grid: a marca alinha com o texto e o idioma com a borda do painel. --}}
    <header class="auth-header">
        <a class="brand" href="{{ route('login') }}" aria-label="{{ __('auth.brand.login_label', ['app' => $appName]) }}">
            <span class="brand-mark" aria-hidden="true"><img src="/assets/brand/app-icon.svg" alt="" width="42" height="42" decoding="async"></span>
            <span>{{ $appName }}</span>
        </a>
        @if (!$authHideLocale)
            <div class="auth-language" data-auth-language>
                <button class="auth-language-trigger" type="button" popovertarget="auth-language-menu" data-auth-locale-trigger aria-haspopup="menu" aria-expanded="false" aria-controls="auth-language-menu" aria-label="{{ __('common.language.title') . ': ' . ($authLocaleLabels[$currentUiLocale] ?? $currentUiLocale) }}">
                    <x-lucide-globe class="auth-language-globe" aria-hidden="true" />
                    <span class="auth-language-current"><span class="auth-language-full">{{ $authLocaleLabels[$currentUiLocale] ?? $currentUiLocale }}</span><span class="auth-language-short">{{ $authLocaleShortLabels[$currentUiLocale] ?? $currentUiLocale }}</span></span>
                    <x-lucide-chevron-down class="auth-language-chevron" aria-hidden="true" />
                </button>
                <div id="auth-language-menu" class="auth-language-menu" popover="auto" role="menu" aria-label="{{ __('common.language.title') }}">
                    <form method="post" action="{{ route('preferences.locale') }}" data-locale-form>
                        @csrf
                        @foreach ($authLocaleLabels as $value => $label)
                            <button type="submit" name="locale" value="{{ $value }}" role="menuitemradio" aria-checked="{{ $currentUiLocale === $value ? 'true' : 'false' }}">
                                <span>{{ $label }}</span>
                                <x-lucide-check aria-hidden="true" :hidden="$currentUiLocale !== $value" />
                            </button>
                        @endforeach
                    </form>
                    <p data-locale-error role="alert" hidden></p>
                </div>
            </div>
        @endif
    </header>
    <section class="brand-copy" aria-label="{{ $appName }}">
        <h1>{{ __('auth.brand.lead') }}<br><em>{{ __('auth.brand.emphasis') }}</em></h1>
        <p>{{ __('auth.brand.description') }}</p>
    </section>
    <section class="form-panel">
        <div class="form-panel-inner">
            {{ $slot }}
        </div>
    </section>
    <p class="auth-footer">{{ __('auth.footer', ['year' => date('Y'), 'app' => $appName]) }}</p>
</main>
<script nonce="{{ $nonce }}" src="{{ \App\Support\AssetVersion::scriptUrl('toasts.js') }}" defer></script>
<script nonce="{{ $nonce }}" src="{{ \App\Support\AssetVersion::scriptUrl('auth.js') }}" defer></script>
<script nonce="{{ $nonce }}" src="{{ \App\Support\AssetVersion::scriptUrl('feedback.js') }}" defer></script>
@stack('scripts')
</body>
</html>
