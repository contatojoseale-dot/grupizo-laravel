@php
    $t = static fn (string $key, array $replace = []): string => __('dev_feedback.' . $key, $replace);
    $tokens = ['--motion-instant', '--motion-fast', '--motion-base', '--motion-slow', '--motion-spin', '--motion-shimmer', '--motion-indeterminate', '--feedback-delay', '--ease-out', '--ease-standard', '--ease-in', '--spinner-size', '--circular-size', '--progress-height', '--nav-progress-height'];
@endphp
<x-layouts.dashboard :page-title="$t('title')" :page-styles="['pages/dev-feedback.css']">
<main class="dashboard-main dev-feedback" data-dev-feedback
    data-toast-success="{{ $t('toast_success') }}" data-toast-error="{{ $t('toast_error') }}" data-toast-info="{{ $t('toast_info') }}"
    data-toast-warning="{{ $t('toast_warning') }}" data-toast-processing="{{ $t('toast_processing') }}" data-toast-done="{{ $t('toast_done') }}"
    data-loaded-item="{{ $t('loaded_item') }}" data-overlay-label="{{ $t('overlay_label') }}"
    data-empty-title="{{ $t('empty_title') }}" data-empty-message="{{ $t('empty_message') }}">
    <h1>{{ $t('title') }}</h1>
    <p class="dev-feedback-intro">{{ $t('intro') }}</p>

    <div class="dev-feedback-grid">
        <section class="dev-feedback-card">
            <h2>{{ $t('buttons') }}</h2>
            <p>{{ $t('buttons_hint') }}</p>
            <div class="dev-feedback-row">
                <button class="client-add-button" type="button" data-demo-busy="success" data-busy-label="{{ __('common.feedback.actions.saving') }}">{{ $t('simulate_success') }}</button>
                <button class="confirm-delete" type="button" data-demo-busy="error" data-busy-label="{{ __('common.feedback.actions.deleting') }}">{{ $t('simulate_error') }}</button>
                <button class="client-add-button dev-feedback-narrow" type="button" data-demo-busy="success" data-busy-label="{{ __('common.feedback.actions.creating_campaign') }}">{{ $t('simulate_long') }}</button>
            </div>
        </section>

        <section class="dev-feedback-card">
            <h2>{{ $t('spinners') }}</h2>
            <p>{{ $t('spinners_hint') }}</p>
            <div class="dev-feedback-row">
                <x-feedback.spinner size="sm" />
                <x-feedback.spinner />
                <x-feedback.spinner size="lg" :label="__('common.feedback.loading')" />
                <x-feedback.circular size="sm" />
                <x-feedback.circular :label="__('common.feedback.loading')" />
                <x-feedback.circular size="lg" :value="0.68" :show-value="true" :label="$t('value')" data-demo-circular />
            </div>
            <label class="dev-feedback-range">{{ $t('value') }} <input type="range" min="0" max="100" value="68" data-demo-range></label>
        </section>

        <section class="dev-feedback-card">
            <h2>{{ $t('progress') }}</h2>
            <p>{{ $t('progress_hint') }}</p>
            <div class="dev-feedback-stack">
                <x-feedback.progress :value="0.68" :label="$t('value')" data-demo-bar />
                <x-feedback.progress :label="__('common.feedback.loading')" />
                <x-feedback.progress :value="1.0" class="is-success" />
                <x-feedback.progress :value="0.8" class="is-warning" />
                <x-feedback.progress :value="0.35" class="is-error" />
            </div>
        </section>

        <section class="dev-feedback-card">
            <h2>{{ $t('skeleton') }}</h2>
            <p>{{ $t('skeleton_hint') }}</p>
            <div data-demo-list></div>
            <table class="dev-feedback-table">
                <thead><tr><th>{{ $t('table_name') }}</th><th>{{ $t('table_status') }}</th><th>{{ $t('table_date') }}</th></tr></thead>
                <tbody data-demo-table></tbody>
            </table>
            <button class="confirm-cancel" type="button" data-demo-load data-busy-label="{{ __('common.feedback.actions.processing') }}">{{ $t('load') }}</button>
        </section>

        <section class="dev-feedback-card" data-demo-overlay-card>
            <h2>{{ $t('overlay') }}</h2>
            <p>{{ $t('overlay_hint') }}</p>
            <button class="client-add-button" type="button" data-demo-overlay>{{ $t('overlay_run') }}</button>
        </section>

        <section class="dev-feedback-card">
            <h2>{{ $t('states') }}</h2>
            <x-feedback.state :title="$t('empty_title')" :message="$t('empty_message')" />
            <div data-demo-error-state></div>
            <x-feedback.state type="offline" :message="__('common.feedback.offline')" />
        </section>

        <section class="dev-feedback-card">
            <h2>{{ $t('status') }}</h2>
            <div class="dev-feedback-stack">
                @foreach (['idle', 'processing', 'success', 'warning', 'error', 'offline'] as $state)
                    <x-feedback.status :state="$state" :label="$t('status_' . $state)" />
                @endforeach
            </div>
        </section>

        <section class="dev-feedback-card">
            <h2>{{ $t('alerts') }}</h2>
            @foreach (['error', 'success', 'pending', 'info'] as $type)
                <x-alert :type="$type">{{ $t('alert_' . $type) }}</x-alert>
            @endforeach
        </section>

        <section class="dev-feedback-card">
            <h2>{{ $t('toasts') }}</h2>
            <div class="dev-feedback-row">
                @foreach (['success', 'error', 'info', 'warning'] as $type)
                    <button class="confirm-cancel" type="button" data-demo-toast="{{ $type }}">{{ $t('type_' . $type) }}</button>
                @endforeach
                <button class="client-add-button" type="button" data-demo-toast="processing">{{ $t('run_processing') }}</button>
            </div>
        </section>

        <section class="dev-feedback-card dev-feedback-wide">
            <h2>{{ $t('tokens') }}</h2>
            <dl class="dev-feedback-tokens" data-demo-tokens>
                @foreach ($tokens as $token)
                    <div><dt><code>{{ $token }}</code></dt><dd data-token="{{ $token }}"></dd></div>
                @endforeach
            </dl>
        </section>
    </div>
</main>
@push('scripts')
    <script src="{{ \App\Support\AssetVersion::scriptUrl('dev-feedback.js') }}" defer></script>
@endpush
</x-layouts.dashboard>
