@php
    $timezones = [
        'America/Sao_Paulo' => __('settings.account.timezones.brasilia'),
        'America/Manaus' => __('settings.account.timezones.manaus'),
        'America/Recife' => __('settings.account.timezones.recife'),
        'America/Fortaleza' => __('settings.account.timezones.fortaleza'),
        'America/Cuiaba' => __('settings.account.timezones.cuiaba'),
        'UTC' => 'UTC',
    ];
    $currentUiLocale = isset($uiLocale) && is_string($uiLocale) ? $uiLocale : \App\Domain\I18n\LocaleResolver::DEFAULT_UI_LOCALE;
@endphp
<x-layouts.dashboard :page-title="__('settings.account.title')" active-page="Configurações" body-class="dashboard-body settings-page" :page-styles="['pages/settings.css']">
    <main class="settings-main">
        <x-settings-nav section="account" />
        <section class="settings-content">
            <header class="settings-hero">
                <h1>{{ __('settings.account.title') }}</h1>
                <p>{{ __('settings.account.description') }}</p>
            </header>

            @if (is_string($settingsSuccess) && $settingsSuccess !== '')
                <div class="settings-alert is-success">{{ $settingsSuccess }}</div>
            @endif
            @if (is_string($settingsError) && $settingsError !== '')
                <div class="settings-alert is-error">{{ $settingsError }}</div>
            @endif

            <form class="settings-card settings-form" method="post" action="{{ route('settings.account.update') }}" enctype="multipart/form-data">
                @csrf
                <div class="settings-card-heading">
                    <div>
                        <h2>{{ __('settings.account.personal_data') }}</h2>
                        <p>{{ __('settings.account.personal_data_hint') }}</p>
                    </div>
                    <span class="settings-role-badge">{{ $isOwner ? __('settings.roles.owner') : __('settings.roles.member') }}</span>
                </div>
                <div class="profile-photo-field">
                    <span class="profile-photo-preview">
                        @if ($profileImageUrl !== null)
                            <img src="{{ $profileImageUrl }}" alt="{{ __('settings.account.profile_photo') }}">
                        @else
                            {{ mb_strtoupper(mb_substr($profile['first_name'] !== '' ? $profile['first_name'] : $profile['email'], 0, 1, 'UTF-8'), 'UTF-8') }}
                        @endif
                    </span>
                    <label>
                        <strong>{{ __('settings.account.profile_photo') }}</strong>
                        <span>{{ __('settings.common.image_hint') }}</span>
                        <input type="file" name="profile_image" accept="image/jpeg,image/png,image/webp">
                    </label>
                </div>
                <div class="settings-grid">
                    <label><span>{{ __('settings.account.first_name') }}</span><input name="first_name" value="{{ $profile['first_name'] }}" required maxlength="100" autocomplete="given-name"></label>
                    <label><span>{{ __('settings.account.last_name') }}</span><input name="last_name" value="{{ $profile['last_name'] }}" maxlength="100" autocomplete="family-name"></label>
                    <label><span>{{ __('settings.account.email') }}</span><input type="email" name="email" value="{{ $profile['email'] }}" required maxlength="254" autocomplete="email"></label>
                    <label><span>{{ __('settings.common.phone') }}</span><input name="phone" value="{{ $profile['phone'] ?? '' }}" maxlength="24" autocomplete="tel" placeholder="55 11 99999-9999"></label>
                    <label>
                        <span>{{ __('settings.account.timezone') }}</span>
                        <select name="timezone">
                            @foreach ($timezones as $value => $label)
                                <option value="{{ $value }}" @if ($profile['timezone'] === $value) selected @endif>{{ $label }}</option>
                            @endforeach
                        </select>
                    </label>
                    <label><span>{{ __('settings.security.current_password') }}</span><input type="password" name="current_password" maxlength="128" autocomplete="current-password"></label>
                    @if ($twoFactorEnabled)
                        <label><span>{{ __('settings.security.two_factor_code_or_recovery') }}</span><input name="code" maxlength="20" autocomplete="one-time-code" spellcheck="false"></label>
                    @endif
                </div>
                <footer><button data-busy-label="{{ __('common.feedback.actions.saving') }}" class="settings-primary" type="submit">{{ __('common.save_changes') }}</button></footer>
            </form>

            <section class="settings-card settings-language-card">
                <form class="settings-form" method="post" action="{{ route('preferences.locale') }}" data-locale-form>
                    @csrf
                    <div class="settings-card-heading">
                        <div>
                            <h2>{{ __('common.language.title') }}</h2>
                            <p>{{ __('common.language.hint') }}</p>
                        </div>
                    </div>
                    <div class="settings-grid">
                        <label class="field">
                            <span>{{ __('common.language.label') }}</span>
                            <select name="locale">
                                @foreach (\App\Domain\I18n\LocaleResolver::KNOWN as $value => $label)
                                    @php $enabledLocale = \App\Domain\I18n\LocaleResolver::enabled($value); @endphp
                                    <option value="{{ $value }}" @if ($currentUiLocale === $value) selected @endif @if (!$enabledLocale) disabled @endif>{{ $label . (!$enabledLocale ? ' — ' . __('common.language.soon') : '') }}</option>
                                @endforeach
                            </select>
                        </label>
                    </div>
                    <p data-locale-error role="alert" hidden></p>
                    <footer><button data-busy-label="{{ __('common.feedback.actions.saving') }}" class="settings-primary" type="submit">{{ __('common.save_changes') }}</button></footer>
                </form>
            </section>
        </section>
    </main>
</x-layouts.dashboard>
