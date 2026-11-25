<x-layouts.dashboard :page-title="__('settings.company.title')" active-page="Configurações" body-class="dashboard-body settings-page" :page-styles="['pages/settings.css']">
    <main class="settings-main">
        <x-settings-nav section="company" />
        <section class="settings-content">
            <header class="settings-hero">
                <h1>{{ __('settings.company.title') }}</h1>
                <p>{{ __('settings.company.description') }}</p>
            </header>

            @if (is_string($settingsSuccess) && $settingsSuccess !== '')
                <div class="settings-alert is-success">{{ $settingsSuccess }}</div>
            @endif
            @if (is_string($settingsError) && $settingsError !== '')
                <div class="settings-alert is-error">{{ $settingsError }}</div>
            @endif

            <form class="settings-card settings-form" method="post" action="{{ route('settings.company.update') }}" enctype="multipart/form-data">
                @csrf
                <div class="settings-card-heading">
                    <div>
                        <h2>{{ __('settings.company.identification') }}</h2>
                        <p>{{ __('settings.company.owner_only') }}</p>
                    </div>
                    <span class="settings-role-badge">{{ __('settings.roles.owner') }}</span>
                </div>
                <div class="profile-photo-field">
                    <span class="profile-photo-preview is-company">
                        @if ($companyLogoUrl !== null)
                            <img src="{{ $companyLogoUrl }}" alt="{{ __('settings.company.logo') }}">
                        @else
                            <img src="/assets/brand/app-icon.svg" alt="{{ __('settings.company.default_logo') }}">
                        @endif
                    </span>
                    <label>
                        <strong>{{ __('settings.company.logo') }}</strong>
                        <span>{{ __('settings.common.image_hint') }}</span>
                        <input type="file" name="logo" accept="image/jpeg,image/png,image/webp">
                    </label>
                </div>
                <div class="settings-grid">
                    <label><span>{{ __('settings.company.name') }}</span><input name="name" value="{{ $company['name'] }}" required maxlength="255"></label>
                    <label><span>{{ __('settings.company.legal_name') }}</span><input name="legal_name" value="{{ $company['legal_name'] ?? '' }}" maxlength="255"></label>
                    <label><span>{{ __('settings.company.document') }}</span><input name="document" value="{{ $documentValue }}" maxlength="18" inputmode="numeric"></label>
                    <label><span>{{ __('settings.company.admin_email') }}</span><input type="email" name="admin_email" value="{{ $company['admin_email'] ?? '' }}" required maxlength="254"></label>
                    <label><span>{{ __('settings.common.phone') }}</span><input name="phone" value="{{ $company['phone'] ?? '' }}" maxlength="24"></label>
                </div>
                <footer><button data-busy-label="{{ __('common.feedback.actions.saving') }}" class="settings-primary" type="submit">{{ __('common.save_changes') }}</button></footer>
            </form>
        </section>
    </main>
</x-layouts.dashboard>
