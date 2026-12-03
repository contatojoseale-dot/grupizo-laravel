<x-layouts.dashboard :page-title="__('installation.title')" active-page="Configurações" body-class="dashboard-body settings-page" :page-styles="['pages/settings.css']">
    <main class="settings-main">
        <x-settings-nav section="installation" />
        <section class="settings-content">
            <header class="settings-hero">
                <h1>{{ __('installation.title') }}</h1>
                <p>{{ __('installation.description') }}</p>
            </header>

            @if (is_string($settingsError) && $settingsError !== '')
                <p class="settings-alert is-error" role="alert">{{ $settingsError }}</p>
            @endif
            @if (is_string($settingsSuccess) && $settingsSuccess !== '')
                <p class="settings-alert is-success" role="status">{{ $settingsSuccess }}</p>
            @endif

            <section class="settings-card billing-details">
                <h2>{{ __('installation.status') }}</h2>
                @foreach ($workerStates as $workerType => $lastSeen)
                    <div><span>{{ $workerType }}</span><strong>{{ \App\Support\LocaleFormat::dateTime($lastSeen, true, null, 'America/Sao_Paulo') }}</strong></div>
                @endforeach
            </section>

            <section class="settings-card billing-details">
                <h2>{{ __('installation.audit') }}</h2>
                @foreach ($events as $event)
                    <div><span>{{ $event['event_name'] }}</span><strong>{{ \App\Support\LocaleFormat::dateTime((string) $event['created_at'], true, null, 'America/Sao_Paulo') }}</strong></div>
                @endforeach
                @if ($events === [])
                    <p>{{ __('installation.no_events') }}</p>
                @endif
            </section>
        </section>
    </main>
</x-layouts.dashboard>
