@php
    $smtpFields = [
        'smtp_host' => ['label' => 'smtp_host', 'type' => 'text', 'required' => true],
        'smtp_port' => ['label' => 'smtp_port', 'type' => 'number', 'required' => true],
        'smtp_username' => ['label' => 'smtp_user', 'type' => 'text', 'required' => false],
        'from_name' => ['label' => 'from_name', 'type' => 'text', 'required' => true],
        'from_email' => ['label' => 'from_email', 'type' => 'email', 'required' => true],
    ];
@endphp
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

            <section class="settings-card">
                <header class="settings-card-heading">
                    <div>
                        <h2>{{ __('installation.email') }}</h2>
                        <p>{{ __('installation.email_help') }}</p>
                    </div>
                </header>
                <form method="post" action="{{ route('settings.installation.update') }}" class="settings-form">
                    @csrf
                    <input type="hidden" name="request_key" value="{{ $requestKey }}">
                    <input type="hidden" name="provider" value="smtp">
                    <div class="settings-grid">
                        @foreach ($smtpFields as $field => $meta)
                            <label class="field">
                                <span>{{ __('installation.' . $meta['label']) }}</span>
                                <input name="{{ $field }}" type="{{ $meta['type'] }}" value="{{ (string) ($email[$field] ?? '') }}" @if ($meta['required']) required @endif>
                            </label>
                        @endforeach
                        <label class="field">
                            <span>{{ __('installation.smtp_password') }}</span>
                            <input type="password" name="smtp_password" value="" autocomplete="new-password" maxlength="1000">
                        </label>
                        <label class="field">
                            <span>{{ __('installation.smtp_security') }}</span>
                            <select name="smtp_encryption">
                                @foreach (['tls' => 'TLS', 'ssl' => 'SSL', 'none' => __('installation.smtp_security_none')] as $mode => $label)
                                    <option value="{{ $mode }}" @selected(($email['smtp_encryption'] ?? '') === $mode)>{{ $label }}</option>
                                @endforeach
                            </select>
                        </label>
                        <input type="hidden" name="enabled" value="false">
                        <label class="billing-confirm-check">
                            <input type="checkbox" name="enabled" value="true" @if (!empty($email['enabled'])) checked @endif>{{ __('installation.enable_smtp') }}
                        </label>
                    </div>
                    <footer><button data-busy-label="{{ __('common.feedback.actions.saving') }}" type="submit" class="settings-primary">{{ __('installation.save') }}</button></footer>
                </form>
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
