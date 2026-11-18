<x-layouts.auth :page-title="__('auth.forgot.title')" :page-description="__('auth.forgot.description')" :auth-uses-captcha="true">
    <div class="form-heading">
        <p class="eyebrow mobile-only"><span></span> {{ __('auth.forgot.kicker') }}</p>
        <h2>{{ __('auth.forgot.heading') }}</h2>
        <p>{{ __('auth.forgot.intro') }}</p>
    </div>
    <x-auth-alerts :messages="$errorsList" />
    <form method="post" action="{{ route('password.email') }}" class="auth-form" novalidate>
        @csrf
        <div class="honeypot" aria-hidden="true"><label>{{ __('auth.honeypot') }}<input type="text" name="company_website" tabindex="-1" autocomplete="off"></label></div>
        <label class="field"><span>{{ __('auth.forgot.email') }}</span><input type="email" name="email" value="{{ $email }}" autocomplete="email" autocapitalize="none" spellcheck="false" inputmode="email" placeholder="{{ __('auth.email_placeholder') }}" required maxlength="254"></label>
        {!! $captchaHtml !!}
        <button class="button button-primary" type="submit">{{ __('auth.forgot.submit') }} <span aria-hidden="true">→</span></button>
    </form>
    <p class="form-switch"><a href="{{ route('login') }}">{{ __('auth.forgot.back_login') }}</a></p>
</x-layouts.auth>
