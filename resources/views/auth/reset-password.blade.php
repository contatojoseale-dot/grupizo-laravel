<x-layouts.auth :page-title="__('auth.reset.title')" :page-description="__('auth.reset.description')">
    <div class="form-heading">
        <p class="eyebrow mobile-only"><span></span> {{ __('auth.reset.kicker') }}</p>
        <h2>{{ __('auth.reset.heading') }}</h2>
        <p>{{ __('auth.reset.intro') }}</p>
    </div>
    <x-auth-alerts :messages="$errorsList" />
    @if ($validFormat)
        <form method="post" action="{{ route('password.update') }}" class="auth-form" novalidate>
            @csrf
            <label class="field"><span>{{ __('auth.reset.title') }}</span><span class="password-wrap"><input id="reset-password" type="password" name="password" autocomplete="new-password" placeholder="{{ __('auth.password.minimum_placeholder') }}" required minlength="8" maxlength="128"><button class="password-toggle" type="button" data-toggle-password="reset-password" aria-label="{{ __('auth.password_show') }}"><x-lucide-eye class="password-toggle-show" aria-hidden="true" /><x-lucide-eye-closed class="password-toggle-hide" aria-hidden="true" /></button></span><small>{{ __('auth.reset.password_help') }}</small></label>
            <label class="field"><span>{{ __('auth.reset.confirm_password') }}</span><span class="password-wrap"><input id="reset-password-confirmation" type="password" name="password_confirmation" autocomplete="new-password" placeholder="{{ __('auth.reset.repeat_password') }}" required minlength="8" maxlength="128"><button class="password-toggle" type="button" data-toggle-password="reset-password-confirmation" aria-label="{{ __('auth.password_show') }}"><x-lucide-eye class="password-toggle-show" aria-hidden="true" /><x-lucide-eye-closed class="password-toggle-hide" aria-hidden="true" /></button></span></label>
            <button class="button button-primary" type="submit">{{ __('auth.reset.submit') }}</button>
        </form>
    @else
        <p class="form-switch"><a href="{{ route('password.request') }}">{{ __('auth.reset.new_link') }}</a></p>
    @endif
    <p class="form-switch"><a href="{{ route('login') }}">{{ __('auth.forgot.back_login') }}</a></p>
</x-layouts.auth>
