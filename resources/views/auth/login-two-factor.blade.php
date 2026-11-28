@php $hasCodeError = is_array($errorsList ?? null) && $errorsList !== []; @endphp
<x-layouts.auth :page-title="__('auth.two_factor.title')" :page-description="__('auth.two_factor.intro')">
    <div class="form-heading two-factor-heading">
        <h2>{{ __('auth.two_factor.heading') }}</h2>
        <p>{{ __('auth.two_factor.intro') }}</p>
    </div>
    <x-auth-alerts :messages="$errorsList" />
    <form method="post" action="{{ route('login.two-factor.store') }}" class="auth-form two-factor-form" novalidate>
        @csrf
        <div class="otp-field{{ $hasCodeError ? ' is-error' : '' }}" data-otp-field>
            <label class="field" for="two-factor-code">
                <span data-otp-label data-label-authenticator="{{ __('auth.two_factor.code_label') }}" data-label-recovery="{{ __('auth.two_factor.recovery_label') }}">{{ __('auth.two_factor.code_label') }}</span>
                <span class="otp-control">
                    <input id="two-factor-code" class="otp-input" type="text" name="code" inputmode="numeric" autocomplete="one-time-code" autocapitalize="none" spellcheck="false" placeholder="000000" required maxlength="20" autofocus aria-describedby="two-factor-code-hint"{!! $hasCodeError ? ' aria-invalid="true"' : '' !!} data-otp-input>
                    <span class="otp-cells" data-otp-cells aria-hidden="true">@for ($cell = 0; $cell < 6; $cell++)<span class="otp-cell" data-otp-cell></span>@endfor</span>
                </span>
            </label>
            <div class="otp-meta">
                <p id="two-factor-code-hint" class="otp-hint" data-otp-hint data-hint-recovery="{{ __('auth.two_factor.recovery_mode_hint') }}">{{ __('auth.two_factor.recovery_hint') }}</p>
                <button type="button" class="otp-mode-toggle" hidden data-otp-toggle data-label-recovery="{{ __('auth.two_factor.use_recovery') }}" data-label-authenticator="{{ __('auth.two_factor.use_authenticator') }}">{{ __('auth.two_factor.use_recovery') }}</button>
            </div>
        </div>
        <div class="two-factor-actions">
            <label class="two-factor-remember"><input type="checkbox" name="remember" value="1"><span>{{ __('auth.two_factor.remember') }}</span></label>
            <button data-busy-label="{{ __('common.feedback.actions.verifying') }}" class="button button-primary" type="submit">{{ __('auth.two_factor.submit') }}</button>
        </div>
    </form>
    <div class="two-factor-footer">
        <details class="two-factor-help">
            <summary>
                <span>{{ __('auth.two_factor.no_code') }}</span>
                <x-lucide-chevron-down class="two-factor-help-chevron" aria-hidden="true" />
            </summary>
            <div class="two-factor-help-body">
                <p>{{ __('auth.two_factor.no_code_recovery') }}</p>
                <p>{{ __('auth.two_factor.no_code_admin') }}</p>
                <code>docker compose -f compose.vps.yaml exec app php artisan grupizo:disable-two-factor {{ $email }}</code>
                <p>{{ __('auth.two_factor.no_code_after') }}</p>
            </div>
        </details>
        <p class="form-switch two-factor-back"><a href="{{ route('login') }}">{{ __('auth.two_factor.back') }}</a></p>
    </div>
    @push('scripts')
        <script src="{{ \App\Support\AssetVersion::scriptUrl('two-factor-code.js') }}" defer></script>
    @endpush
</x-layouts.auth>
