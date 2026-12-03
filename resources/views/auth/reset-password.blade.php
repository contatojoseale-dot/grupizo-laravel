<x-layouts.auth :page-title="__('auth.reset.title')" :page-description="__('auth.reset.description')">
    <div class="form-heading">
        <h2>{{ __('auth.reset.heading') }}</h2>
        <p>{{ ($withCodes ?? false) ? __('password-recovery.codes_intro') : __('auth.reset.intro') }}</p>
    </div>
    <x-auth-alerts :messages="$errorsList" />
    @if ($validFormat)
        <form method="post" action="{{ route(($withCodes ?? false) ? 'password.recover.store' : 'password.update') }}" class="auth-form" novalidate>
            @csrf
            @if ($withCodes ?? false)
                <label class="field"><span>{{ __('password-recovery.email') }}</span><input type="email" name="email" autocomplete="email" required maxlength="254"></label>
                <label class="field"><span>{{ __('password-recovery.authenticator_code') }}</span><input name="authenticator_code" autocomplete="one-time-code" inputmode="numeric" required maxlength="6"></label>
                <label class="field"><span>{{ __('password-recovery.saved_code') }}</span><input name="recovery_code" autocomplete="off" autocapitalize="none" spellcheck="false" required maxlength="11"></label>
            @endif
            <label class="field"><span>{{ __('auth.reset.title') }}</span><span class="password-wrap"><input id="reset-password" type="password" name="password" autocomplete="new-password" placeholder="{{ __('auth.password.minimum_placeholder') }}" required minlength="8" maxlength="128"><button class="password-toggle" type="button" data-toggle-password="reset-password" aria-label="{{ __('auth.password_show') }}"><x-lucide-eye class="password-toggle-show" aria-hidden="true" /><x-lucide-eye-off class="password-toggle-hide" aria-hidden="true" /></button></span><small>{{ __('auth.reset.password_help') }}</small></label>
            <label class="field"><span>{{ __('auth.reset.confirm_password') }}</span><span class="password-wrap"><input id="reset-password-confirmation" type="password" name="password_confirmation" autocomplete="new-password" placeholder="{{ __('auth.reset.repeat_password') }}" required minlength="8" maxlength="128"><button class="password-toggle" type="button" data-toggle-password="reset-password-confirmation" aria-label="{{ __('auth.password_show') }}"><x-lucide-eye class="password-toggle-show" aria-hidden="true" /><x-lucide-eye-off class="password-toggle-hide" aria-hidden="true" /></button></span></label>
            <button data-busy-label="{{ __('common.feedback.actions.saving') }}" class="button button-primary" type="submit">{{ __('auth.reset.submit') }}</button>
        </form>
    @else
        @if (isset($linkSelector))
            <noscript>
                <form method="post" action="{{ route('password.reset.link') }}" class="auth-form recovery-manual-token" novalidate>
                    @csrf
                    <input type="hidden" name="selector" value="{{ $linkSelector }}">
                    <div class="recovery-guidance">
                        <p><strong>{{ __('password-recovery.manual_token_title') }}</strong> {{ __('password-recovery.manual_token_help') }}</p>
                    </div>
                    <label class="field">
                        <span>{{ __('password-recovery.manual_token_label') }}</span>
                        <input type="text" name="token" autocomplete="off" autocapitalize="none" spellcheck="false" placeholder="{{ __('password-recovery.manual_token_placeholder') }}" required pattern="[a-f0-9]{64}" maxlength="64">
                    </label>
                    <button class="button button-primary" type="submit">{{ __('password-recovery.manual_token_submit') }}</button>
                </form>
            </noscript>
        @endif
        <p class="form-switch"><a href="{{ route('password.recover') }}">{{ __('password-recovery.use_codes') }}</a></p>
        <p class="form-switch"><a href="{{ route('password.request') }}">{{ __('auth.reset.new_link') }}</a></p>
    @endif
    <p class="form-switch"><a href="{{ route('login') }}">{{ __('auth.forgot.back_login') }}</a></p>
    @if (isset($linkSelector))
        <form method="post" action="{{ route('password.reset.link') }}" data-password-reset-link hidden>
            @csrf
            <input type="hidden" name="selector" value="{{ $linkSelector }}">
            <input type="hidden" name="token">
        </form>
        @push('scripts')
            <script src="{{ \App\Support\AssetVersion::scriptUrl('password-reset-link.js') }}" defer></script>
        @endpush
    @endif
</x-layouts.auth>
