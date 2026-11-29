@php
    $welcomeHeroKey = 'dashboard.onboarding.' . $onboarding['hero'];
@endphp
<x-layouts.dashboard :page-title="$pageTitle" :active-page="$activePage" :page-styles="['pages/dashboard.css']">
    <main class="dashboard-main">
        <header class="dashboard-topbar">
            <div>
                <h1>{{ __('dashboard.greeting', ['name' => $displayName]) }}</h1>
            </div>
            @if ($overview !== null)
                <p class="account-status"><span aria-hidden="true"></span>{{ __('dashboard.account_active') }}</p>
            @endif
        </header>

        @if (is_string($flashSuccess) && $flashSuccess !== '')
            <x-alert type="success">{{ $flashSuccess }}</x-alert>
        @endif

        @if ($overview === null)
            <section class="dashboard-welcome" aria-labelledby="welcome-title">
                <div class="welcome-copy">
                    <h2 id="welcome-title">{{ __($welcomeHeroKey . '_title') }}</h2>
                    <p>{{ __($welcomeHeroKey . '_description') }}</p>
                </div>
                <ol class="welcome-steps" aria-label="{{ __('dashboard.steps_label') }}">
                    <li class="{{ $onboarding['steps'][1] === 'complete' ? 'is-complete' : ($onboarding['steps'][1] === 'current' ? 'is-current' : '') }}"><span>{{ $onboarding['steps'][1] === 'complete' ? '✓' : '01' }}</span><div><strong>{{ __('dashboard.steps.account_title') }}</strong><small>{{ __('dashboard.steps.account_description') }}</small></div></li>
                    <li class="{{ $onboarding['steps'][2] === 'complete' ? 'is-complete' : ($onboarding['steps'][2] === 'current' ? 'is-current' : '') }}"><span>{{ $onboarding['steps'][2] === 'complete' ? '✓' : '02' }}</span><div><strong>{{ __('dashboard.steps.connection_title') }}</strong><small>{{ __('dashboard.steps.connection_description') }}</small></div></li>
                    <li class="{{ $onboarding['steps'][3] === 'complete' ? 'is-complete' : ($onboarding['steps'][3] === 'current' ? 'is-current' : '') }}"><span>{{ $onboarding['steps'][3] === 'complete' ? '✓' : '03' }}</span><div><strong>{{ __('dashboard.steps.campaign_title') }}</strong><small>{{ __('dashboard.steps.campaign_description') }}</small></div></li>
                </ol>
            </section>

            <section class="dashboard-roadmap" aria-label="{{ __('dashboard.roadmap_label') }}">
                <a class="roadmap-card" href="{{ route('numbers.index') }}"><h2>{{ __('dashboard.roadmap.accounts_title') }}</h2><p>{{ __('dashboard.roadmap.accounts_description') }}</p><span class="roadmap-action">{{ __('dashboard.roadmap.accounts_action') }}</span></a>
                <a class="roadmap-card" href="{{ route('campaigns.index') }}"><h2>{{ __('dashboard.roadmap.campaigns_title') }}</h2><p>{{ __('dashboard.roadmap.campaigns_description') }}</p><span class="roadmap-action">{{ __('dashboard.roadmap.campaigns_action') }}</span></a>
                <a class="roadmap-card" href="{{ route('automations.index') }}"><h2>{{ __('dashboard.roadmap.automations_title') }}</h2><p>{{ __('dashboard.roadmap.automations_description') }}</p><span class="roadmap-action">{{ __('dashboard.roadmap.automations_action') }}</span></a>
            </section>
        @else
            @include('dashboard.overview')
        @endif
    </main>
</x-layouts.dashboard>
