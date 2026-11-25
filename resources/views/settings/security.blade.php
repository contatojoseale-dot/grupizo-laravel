@php
    $securityTranslationKeys = [
        'settings.security.show_password_button',
        'settings.security.hide_password_button',
        'settings.security.confirm_current_disconnect',
        'settings.security.confirm_disconnect',
    ];
    $passwordFields = [
        ['current_password', __('settings.security.current_password'), 'current-password'],
        ['new_password', __('settings.security.new_password'), 'new-password'],
        ['password_confirmation', __('settings.security.confirm_password'), 'new-password'],
    ];
@endphp
<x-layouts.dashboard :page-title="__('settings.security.title')" active-page="Configurações" body-class="dashboard-body settings-page" :page-styles="['pages/settings.css']" :page-translation-keys="$securityTranslationKeys">
    <main class="settings-main">
        <x-settings-nav section="security" />
        <section class="settings-content">
            <header class="settings-hero">
                <h1>{{ __('settings.security.title') }}</h1>
                <p>{{ __('settings.security.description') }}</p>
            </header>
            @if (is_string($settingsSuccess) && $settingsSuccess !== '')
                <div class="settings-alert is-success">{{ $settingsSuccess }}</div>
            @endif
            @if (is_string($settingsError) && $settingsError !== '')
                <div class="settings-alert is-error">{{ $settingsError }}</div>
            @endif

            <form class="settings-card settings-form" method="post" action="{{ route('settings.security.update') }}">
                @csrf
                <div class="settings-card-heading"><div><h2>{{ __('settings.security.change_password') }}</h2><p>{{ __('settings.security.password_hint') }}</p></div></div>
                <div class="settings-password-grid">
                    @foreach ($passwordFields as [$name, $label, $autocomplete])
                        <label><span>{{ $label }}</span><span class="settings-password-control"><input id="{{ $name }}" type="password" name="{{ $name }}" autocomplete="{{ $autocomplete }}" required @if ($name !== 'current_password') minlength="8" @endif maxlength="128"><button type="button" data-settings-password-toggle="{{ $name }}" aria-label="{{ __('settings.security.show_password', ['label' => mb_strtolower($label, 'UTF-8')]) }}" aria-pressed="false"><x-lucide-eye class="settings-eye-open" aria-hidden="true" /><x-lucide-eye-off class="settings-eye-closed" aria-hidden="true" /></button></span></label>
                    @endforeach
                </div>
                <p class="settings-hint">{{ __('settings.security.requirements') }}</p>
                <input type="hidden" name="action" value="change_password">
                <footer><button data-busy-label="{{ __('common.feedback.actions.saving') }}" class="settings-primary" type="submit">{{ __('settings.security.change_password') }}</button></footer>
            </form>

            <section class="settings-card settings-two-factor" id="two-factor">
                <div class="settings-card-heading">
                    <div><h2>{{ __('settings.security.two_factor_title') }}</h2><p>{{ __('settings.security.two_factor_hint') }}</p></div>
                    <em class="settings-two-factor-state{{ $twoFactorEnabled ? ' is-on' : '' }}">{{ __($twoFactorEnabled ? 'settings.security.two_factor_on' : 'settings.security.two_factor_off') }}</em>
                </div>
                @if ($recoveryCodes !== null)
                    <div class="settings-two-factor-body">
                        <h3>{{ __('settings.security.two_factor_codes_title') }}</h3>
                        <p class="settings-hint">{{ __('settings.security.two_factor_codes_help') }}</p>
                        <ol class="settings-recovery-codes">
                            @foreach ($recoveryCodes as $recoveryCode)
                                <li><code>{{ $recoveryCode }}</code></li>
                            @endforeach
                        </ol>
                    </div>
                @endif
                @if ($twoFactorEnabled)
                    <div class="settings-two-factor-body">
                        <p class="settings-hint">{{ trans_choice('settings.security.two_factor_codes_left', $recoveryRemaining) }}</p>
                        <p class="settings-hint">{{ __('settings.security.two_factor_lost_access') }}</p>
                        <div class="settings-two-factor-actions">
                            <form class="settings-form" method="post" action="{{ route('settings.security.update') }}">
                                @csrf
                                <input type="hidden" name="action" value="totp_regenerate">
                                <label><span>{{ __('settings.security.current_password') }}</span><input type="password" name="current_password" autocomplete="current-password" required maxlength="128"></label>
                                <label><span>{{ __('settings.security.two_factor_code_or_recovery') }}</span><input name="code" autocomplete="one-time-code" required maxlength="20" spellcheck="false"></label>
                                <button data-busy-label="{{ __('common.feedback.actions.generating') }}" class="settings-secondary" type="submit">{{ __('settings.security.two_factor_renew_codes') }}</button>
                            </form>
                            <form class="settings-form" method="post" action="{{ route('settings.security.update') }}">
                                @csrf
                                <input type="hidden" name="action" value="totp_disable">
                                <label><span>{{ __('settings.security.current_password') }}</span><input type="password" name="current_password" autocomplete="current-password" required maxlength="128"></label>
                                <label><span>{{ __('settings.security.two_factor_code_or_recovery') }}</span><input name="code" autocomplete="one-time-code" required maxlength="20" spellcheck="false"></label>
                                <button data-busy-label="{{ __('common.feedback.actions.disabling') }}" class="settings-danger" type="submit">{{ __('settings.security.two_factor_disable') }}</button>
                            </form>
                        </div>
                    </div>
                @elseif ($twoFactorSetupSecret !== null)
                    <div class="settings-two-factor-body settings-two-factor-setup">
                        <div class="settings-totp-qr" role="img" aria-label="{{ __('settings.security.two_factor_qr_label') }}">{!! $twoFactorQrSvg !!}</div>
                        <div>
                            <ol class="settings-two-factor-steps">
                                <li>{{ __('settings.security.two_factor_step_app') }}</li>
                                <li>{{ __('settings.security.two_factor_step_scan') }}</li>
                                <li>{{ __('settings.security.two_factor_step_code') }}</li>
                            </ol>
                            <p class="settings-hint">{{ __('settings.security.two_factor_manual_key') }} <code class="settings-totp-key">{{ $twoFactorFormattedSecret }}</code></p>
                            <form class="settings-form" method="post" action="{{ route('settings.security.update') }}">
                                @csrf
                                <input type="hidden" name="action" value="totp_confirm">
                                <label><span>{{ __('settings.security.two_factor_code') }}</span><input name="code" inputmode="numeric" autocomplete="one-time-code" pattern="[0-9 ]{6,7}" required maxlength="7"></label>
                                <label><span>{{ __('settings.security.current_password') }}</span><input type="password" name="current_password" autocomplete="current-password" required maxlength="128"></label>
                                <footer><button data-busy-label="{{ __('common.feedback.actions.confirming') }}" class="settings-primary" type="submit">{{ __('settings.security.two_factor_confirm') }}</button></footer>
                            </form>
                            <form method="post" action="{{ route('settings.security.update') }}">
                                @csrf
                                <input type="hidden" name="action" value="totp_cancel">
                                <button class="settings-secondary" type="submit">{{ __('common.cancel') }}</button>
                            </form>
                        </div>
                    </div>
                @else
                    <form class="settings-form" method="post" action="{{ route('settings.security.update') }}">
                        @csrf
                        <input type="hidden" name="action" value="totp_start">
                        <p class="settings-hint">{{ __('settings.security.two_factor_apps') }}</p>
                        <footer><button data-busy-label="{{ __('common.feedback.actions.enabling') }}" class="settings-primary" type="submit">{{ __('settings.security.two_factor_enable') }}</button></footer>
                    </form>
                @endif
            </section>

            <section class="settings-card settings-sessions-card">
                <div class="settings-card-heading">
                    <div><h2>{{ __('settings.security.sessions') }}</h2><p>{{ __('settings.security.sessions_hint') }}</p></div>
                    @if (count($sessions) > 1)
                        <form method="post" action="{{ route('settings.security.update') }}" data-session-disconnect data-session-current="false">
                            @csrf
                            <input type="hidden" name="action" value="disconnect_others">
                            <button data-busy-label="{{ __('common.feedback.actions.disconnecting') }}" class="settings-secondary" type="submit">{{ __('settings.security.disconnect_others') }}</button>
                        </form>
                    @endif
                </div>
                <div class="settings-session-list">
                    @foreach ($sessions as $session)
                        <article class="session-row">
                            <span class="session-device" aria-hidden="true">@if ($session['device_mobile'])<x-lucide-smartphone />@else<x-lucide-monitor />@endif</span>
                            <div><strong>{{ $session['device_label'] }}</strong><small>{{ __('settings.security.last_activity', ['time' => $session['formatted_last_seen']]) }}</small></div>
                            <em class="{{ $session['is_current'] ? 'is-current' : '' }}">{{ $session['is_current'] ? __('settings.security.current_session') : __('settings.security.active') }}</em>
                            <form method="post" action="{{ route('settings.security.update') }}" data-session-disconnect data-session-current="{{ $session['is_current'] ? 'true' : 'false' }}">
                                @csrf
                                <input type="hidden" name="action" value="disconnect_session">
                                <input type="hidden" name="session_id" value="{{ $session['id'] }}">
                                <button data-busy-label="{{ __('common.feedback.actions.disconnecting') }}" class="settings-session-disconnect" type="submit">{{ __('settings.security.disconnect') }}</button>
                            </form>
                        </article>
                    @endforeach
                </div>
                <p class="settings-hint">{{ __('settings.security.sessions_retention') }}</p>
            </section>
        </section>
    </main>
    @push('scripts')
        <script src="{{ \App\Support\AssetVersion::scriptUrl('settings-security.js') }}" defer></script>
    @endpush
</x-layouts.dashboard>
