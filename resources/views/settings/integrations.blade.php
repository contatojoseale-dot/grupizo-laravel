<x-layouts.dashboard :page-title="__('settings.nav.integrations')" active-page="Configurações" body-class="dashboard-body settings-page" :page-styles="['pages/settings.css']">
    <main class="settings-main">
        <x-settings-nav section="integrations" />
        <section class="settings-content">
            <header class="settings-hero">
                <p class="dashboard-kicker">{{ __('settings.integrations.kicker') }}</p>
                <h1>{{ __('settings.nav.integrations') }}</h1>
                <p>{{ __('settings.integrations.description') }}</p>
            </header>
            <div class="integration-grid">
                <article class="settings-card integration-card">
                    <span class="integration-logo is-google">G</span>
                    <div>
                        <h2>Google Workspace</h2>
                        <p>{{ __('settings.integrations.google_description') }}</p>
                        <small>{{ $googleConnectionsCount === 0 ? __('settings.integrations.none_connected') : trans_choice('settings.integrations.connected_accounts', $googleConnectionsCount) }}</small>
                    </div>
                    <a href="{{ route('integrations.google.connect') }}">{{ $googleConnectionsCount === 0 ? __('settings.integrations.connect') : __('settings.integrations.reconnect') }}</a>
                </article>
                <article class="settings-card integration-card is-soon">
                    <span class="integration-logo">M</span>
                    <div>
                        <h2>Meta</h2>
                        <p>{{ __('settings.integrations.meta_description') }}</p>
                        <small>{{ __('settings.integrations.coming_soon') }}</small>
                    </div>
                </article>
                <article class="settings-card integration-card is-soon">
                    <span class="integration-logo">AI</span>
                    <div>
                        <h2>OpenAI</h2>
                        <p>{{ __('settings.integrations.openai_description') }}</p>
                        <small>{{ __('settings.integrations.coming_soon') }}</small>
                    </div>
                </article>
            </div>
        </section>
    </main>
</x-layouts.dashboard>
