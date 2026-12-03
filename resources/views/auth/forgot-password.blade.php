<x-layouts.auth :page-title="__('auth.forgot.title')" :page-description="__('auth.forgot.description')">
    <div class="form-heading">
        <h2>{{ __('auth.forgot.heading') }}</h2>
        <p>{{ __('auth.forgot.intro') }}</p>
    </div>
    <x-auth-alerts :messages="$errorsList" />
    <div class="auth-form recovery-options">
        <a class="button button-primary" href="{{ route('password.recover') }}">{{ __('password-recovery.use_codes') }}</a>
        <div class="recovery-guidance">
            <p>{{ __('password-recovery.codes_summary') }}</p>
            <p class="recovery-guidance-secondary"><strong>{{ __('password-recovery.admin_title') }}</strong> {{ __('password-recovery.contact_admin') }}</p>
        </div>
    </div>
    <p class="form-switch"><a href="{{ route('login') }}">{{ __('auth.forgot.back_login') }}</a></p>
</x-layouts.auth>
