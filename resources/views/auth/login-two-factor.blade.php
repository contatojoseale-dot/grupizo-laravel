<x-layouts.auth :page-title="__('auth.two_factor.title')" :page-description="__('auth.two_factor.intro')">
    <div class="form-heading">
        <h2>{{ __('auth.two_factor.heading') }}</h2>
        <p>{{ __('auth.two_factor.intro') }}</p>
    </div>
    <x-auth-alerts :messages="$errorsList" />
    <form method="post" action="{{ route('login.two-factor.store') }}" class="auth-form" novalidate>
        @csrf
        <div class="otp-field" data-otp-field>
            <label class="field" for="two-factor-code"><span>{{ __('auth.two_factor.code_label') }}</span>
                <span class="otp-control">
                    <input id="two-factor-code" class="otp-input" type="text" name="code" inputmode="numeric" autocomplete="one-time-code" autocapitalize="none" spellcheck="false" placeholder="000000" required maxlength="20" autofocus data-otp-input>
                    <span class="otp-cells" data-otp-cells aria-hidden="true">@for ($cell = 0; $cell < 6; $cell++)<span class="otp-cell" data-otp-cell></span>@endfor</span>
                </span>
            </label>
            <button type="button" class="otp-mode-toggle" hidden data-otp-toggle data-label-recovery="{{ __('auth.two_factor.use_recovery') }}" data-label-authenticator="{{ __('auth.two_factor.use_authenticator') }}">{{ __('auth.two_factor.use_recovery') }}</button>
        </div>
        <p class="terms">{{ __('auth.two_factor.recovery_hint') }}</p>
        <label class="terms"><input type="checkbox" name="remember" value="1"><span>{{ __('auth.two_factor.remember') }}</span></label>
        <button data-busy-label="{{ __('common.feedback.actions.verifying') }}" class="button button-primary" type="submit">{{ __('auth.two_factor.submit') }}</button>
    </form>
    <details class="two-factor-help">
        <summary>{{ __('auth.two_factor.no_code') }}</summary>
        <p>{{ __('auth.two_factor.no_code_recovery') }}</p>
        <p>{{ __('auth.two_factor.no_code_admin') }}</p>
        <code>docker compose -f compose.vps.yaml exec app php artisan grupizo:disable-two-factor {{ $email }}</code>
        <p>{{ __('auth.two_factor.no_code_after') }}</p>
    </details>
    <p class="form-switch"><a href="{{ route('login') }}">{{ __('auth.two_factor.back') }}</a></p>
    @push('scripts')
        <script src="{{ \App\Support\AssetVersion::scriptUrl('two-factor-code.js') }}" defer></script>
    @endpush
</x-layouts.auth>
