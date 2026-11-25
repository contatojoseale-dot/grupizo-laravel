<x-layouts.auth :page-title="__('auth.login.title')" :page-description="__('auth.login.description')" :auth-uses-captcha="true">
    <div class="form-heading">
        <p class="eyebrow mobile-only"><span></span> {{ __('auth.login.welcome') }}</p>
        <h2>{{ __('auth.login.heading') }}</h2>
        <p>{{ __('auth.login.intro') }}</p>
    </div>
    <x-auth-alerts :messages="$errorsList" />
    <form method="post" action="{{ route('login.store') }}" class="auth-form" novalidate>
        @csrf
        <div class="honeypot" aria-hidden="true"><label>{{ __('auth.honeypot') }}<input type="text" name="company_website" tabindex="-1" autocomplete="off"></label></div>
        <label class="field"><span>{{ __('common.email') }}</span><input type="email" name="email" value="{{ $email }}" autocomplete="email" autocapitalize="none" spellcheck="false" inputmode="email" placeholder="{{ __('auth.email_placeholder') }}" required maxlength="254"></label>
        <label class="field"><span>{{ __('auth.password_label') }}</span><span class="password-wrap"><input id="password" type="password" name="password" autocomplete="current-password" placeholder="{{ __('auth.login.password_placeholder') }}" required maxlength="128"><button class="password-toggle" type="button" data-toggle-password="password" aria-label="{{ __('auth.password_show') }}"><x-lucide-eye class="password-toggle-show" aria-hidden="true" /><x-lucide-eye-closed class="password-toggle-hide" aria-hidden="true" /></button></span></label>
        <div class="form-links form-links-end"><a href="{{ route('password.request') }}">{{ __('auth.login.forgot_password') }}</a></div>
        {!! $captchaHtml !!}
        <button class="button button-primary" type="submit">{{ __('auth.login.title') }}</button>
    </form>
    <p class="form-switch">{{ __('installation.invitation_only') }}</p>
</x-layouts.auth>
