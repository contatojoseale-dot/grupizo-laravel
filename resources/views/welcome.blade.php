@php
    $automationsIcon = \App\Support\AssetVersion::projectIconSvg('automacao.svg');
@endphp
<x-layouts.dashboard :page-title="$pageTitle" :active-page="$activePage" :page-styles="['pages/dashboard.css']">
    <main class="dashboard-main">
        <header class="dashboard-topbar">
            <div>
                <p class="dashboard-kicker">{{ __('dashboard.overview') }}</p>
                <h1>{{ __('dashboard.greeting', ['name' => $displayName]) }}</h1>
            </div>
        </header>

        <section class="dashboard-welcome" aria-labelledby="welcome-title">
            <div class="welcome-copy">
                <p class="welcome-label">{{ __('dashboard.welcome_label') }}</p>
                <h2 id="welcome-title">{{ __('dashboard.onboarding.step1_title') }}</h2>
                <p>{{ __('dashboard.onboarding.step1_description') }}</p>
                <p class="plus-member"><span aria-hidden="true">✓</span>{{ __('installation.independent') }}</p>
            </div>
            <ol class="welcome-steps" aria-label="{{ __('dashboard.steps_label') }}">
                <li class="is-current"><span>01</span><div><strong>{{ __('dashboard.steps.account_title') }}</strong><small>{{ __('dashboard.steps.account_description') }}</small></div></li>
                <li><span>02</span><div><strong>{{ __('dashboard.steps.connection_title') }}</strong><small>{{ __('dashboard.steps.connection_description') }}</small></div></li>
                <li><span>03</span><div><strong>{{ __('dashboard.steps.campaign_title') }}</strong><small>{{ __('dashboard.steps.campaign_description') }}</small></div></li>
            </ol>
        </section>

        <section class="dashboard-roadmap" aria-label="{{ __('dashboard.roadmap_label') }}">
            <a class="roadmap-card" href="#"><span class="roadmap-icon" aria-hidden="true"><svg viewBox="0 0 24 24"><rect x="6" y="2.5" width="12" height="19" rx="2.5"></rect><path d="M10 5.5h4M11 18.5h2"></path></svg></span><h2>{{ __('dashboard.roadmap.accounts_title') }}</h2><p>{{ __('dashboard.roadmap.accounts_description') }}</p><span class="roadmap-action">{{ __('dashboard.roadmap.accounts_action') }}<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M6 18 18 6M9 6h9v9"></path></svg></span></a>
            <a class="roadmap-card" href="#"><span class="roadmap-icon" aria-hidden="true"><svg viewBox="0 0 24 24"><path d="M4 14h4l8 4V6l-8 4H4z"></path><path d="M8 14l1.4 4.5H12M19 9.5a4 4 0 0 1 0 5"></path></svg></span><h2>{{ __('dashboard.roadmap.campaigns_title') }}</h2><p>{{ __('dashboard.roadmap.campaigns_description') }}</p><span class="roadmap-action">{{ __('dashboard.roadmap.campaigns_action') }}<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M6 18 18 6M9 6h9v9"></path></svg></span></a>
            <a class="roadmap-card" href="#"><span class="roadmap-icon" aria-hidden="true">{!! $automationsIcon !!}</span><h2>{{ __('dashboard.roadmap.automations_title') }}</h2><p>{{ __('dashboard.roadmap.automations_description') }}</p><span class="roadmap-action">{{ __('dashboard.roadmap.automations_action') }}<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M6 18 18 6M9 6h9v9"></path></svg></span></a>
        </section>
    </main>
</x-layouts.dashboard>
