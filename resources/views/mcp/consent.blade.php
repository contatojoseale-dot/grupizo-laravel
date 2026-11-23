<x-layouts.dashboard :page-title="__('settings.mcp.consent_title')" active-page="Configurações" :page-styles="['pages/settings.css', 'pages/settings-mcp.css', 'pages/mcp-consent.css']" :body-class="'dashboard-body settings-page mcp-consent-page'">
<main class="settings-main mcp-consent-main">
  <div class="mcp-consent-shell">
    <header class="mcp-consent-header">
      <a class="mcp-consent-back" href="{{ route('settings.mcp') }}"><span aria-hidden="true">←</span> {{ __('settings.mcp.consent_back') }}</a>
      <h1>{{ __('settings.mcp.consent_title') }}</h1>
      <p>{{ __('settings.mcp.consent_description') }}</p>
    </header>
    <form method="post" action="{{ route('mcp.authorize.store') }}" class="mcp-consent-form" data-mcp-consent-form data-scope-error="{{ __('settings.mcp.consent_scope_required') }}" data-client-error="{{ __('settings.mcp.consent_client_required') }}">
      @csrf
      <input type="hidden" name="nonce" value="{{ $pending['nonce'] }}">

      <section class="settings-card mcp-consent-app" aria-labelledby="mcp-consent-app-name">
        <div class="mcp-consent-app-main">
          <span class="mcp-consent-app-logo{{ $verifiedApp ? ' is-verified' : '' }}" aria-hidden="true">
            @if ($verifiedApp)<img src="{{ $verifiedApp['logo'] }}" alt="" width="96" height="96">@else<svg viewBox="0 0 24 24"><rect x="3" y="3" width="18" height="18" rx="4"/><path d="M8 12h8m-4-4v8"/></svg>@endif
          </span>
          <div class="mcp-consent-app-copy">
            <span class="mcp-consent-eyebrow">{{ __('settings.mcp.consent_request_label') }}</span>
            <div class="mcp-consent-app-name-row"><h2 id="mcp-consent-app-name">{{ $displayName }}</h2>
              @if ($verifiedApp)<span class="mcp-consent-verified" role="img" tabindex="0" aria-label="{{ __('settings.mcp.consent_verified_tooltip') }}" data-tooltip="{{ __('settings.mcp.consent_verified_tooltip') }}"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="m12 2 2.3 1.6 2.8-.1 1.1 2.5 2.4 1.4-.3 2.8 1.7 2.2-1.7 2.2.3 2.8-2.4 1.4-1.1 2.5-2.8-.1L12 22l-2.3-1.6-2.8.1-1.1-2.5-2.4-1.4.3-2.8L2 11.6l1.7-2.2-.3-2.8 2.4-1.4 1.1-2.5 2.8.1z"/><path d="m8.6 11.9 2.2 2.1 4.7-4.8"/></svg></span>@endif
            </div>
            <p class="mcp-consent-developer">{{ $verifiedApp['developer'] ?? __('settings.mcp.consent_unverified') }}</p>
            <p class="mcp-consent-app-description">{{ __('settings.mcp.consent_app_request', ['app' => $displayName]) }}</p>
            <a class="mcp-consent-app-id" href="{{ $oauthClient->getIdentifier() }}" target="_blank" rel="noopener noreferrer"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M13 5h6v6m0-6-9 9"/><path d="M19 13v6H5V5h6"/></svg><span>{{ $oauthClient->getIdentifier() }}</span></a>
          </div>
        </div>
        <dl class="mcp-consent-app-details">
          <div><dt>{{ __('settings.mcp.consent_integration_type') }}</dt><dd>{{ __('settings.mcp.consent_oauth_type') }}</dd></div>
          <div><dt>{{ __('settings.mcp.consent_application') }}</dt><dd>{{ $displayName }}</dd></div>
          <div><dt>{{ __('settings.mcp.consent_developer') }}</dt><dd>{{ $verifiedApp['developer'] ?? __('settings.mcp.consent_unverified') }}</dd></div>
        </dl>
      </section>

      <section class="settings-card mcp-consent-section" aria-labelledby="mcp-consent-permissions-title">
        <div class="mcp-consent-section-heading"><span class="mcp-card-icon" aria-hidden="true"><svg viewBox="0 0 24 24"><rect x="5" y="3" width="14" height="18" rx="2"/><path d="M9 8h6M9 12h6M9 16h3"/></svg></span><div><h2 id="mcp-consent-permissions-title">{{ __('settings.mcp.consent_permissions_title') }}</h2><p>{{ __('settings.mcp.' . ($requestsWrite ? 'consent_permissions_with_write' : 'consent_permissions_description')) }}</p></div><span class="mcp-consent-readonly">{{ __('settings.mcp.' . ($requestsWrite ? 'write_requested' : 'read_only')) }}</span></div>
        <div class="mcp-permission-toolbar">
          <fieldset class="mcp-permission-modes"><legend>{{ __('settings.mcp.access_mode') }}</legend><label><input type="radio" name="permission_mode" value="read" checked data-mcp-mode> {{ __('settings.mcp.mode_read') }}</label>@if ($requestsWrite)<label><input type="radio" name="permission_mode" value="write" data-mcp-mode> {{ __('settings.mcp.mode_write') }}</label>@endif</fieldset>
          <label class="mcp-consent-search"><span>{{ __('settings.mcp.search_permissions') }}</span><input type="search" data-mcp-permission-search autocomplete="off"></label>
          <div class="mcp-permission-bulk"><button type="button" class="settings-secondary" data-mcp-select-all>{{ __('settings.mcp.select_all') }}</button><button type="button" class="settings-secondary" data-mcp-clear-all>{{ __('settings.mcp.clear_all') }}</button></div>
        </div>
        <p data-mcp-permission-empty hidden>{{ __('settings.mcp.no_permissions_found') }}</p>
        <fieldset class="mcp-consent-list" aria-labelledby="mcp-consent-permissions-title">
          @foreach ($requestedScopes as $scope)
            <label class="mcp-consent-option" data-mcp-permission data-write="{{ $scopeCatalog->isWrite($scope) ? 'true' : 'false' }}"><input type="checkbox" name="scopes[]" value="{{ $scope }}"><span class="mcp-consent-option-icon" aria-hidden="true"><svg viewBox="0 0 24 24"><path d="{{ $scopeCatalog->iconPath($scope) }}"/></svg></span><span class="mcp-consent-option-copy"><strong>{{ __($scopeCatalog->labelKey($scope)) }}</strong><small>{{ __($scopeCatalog->descriptionKey($scope)) }}</small></span></label>
          @endforeach
        </fieldset>
      </section>

      <section class="settings-card mcp-consent-section" aria-labelledby="mcp-consent-clients-title">
        <div class="mcp-consent-section-heading"><span class="mcp-card-icon" aria-hidden="true"><svg viewBox="0 0 24 24"><path d="M16 21v-2a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v2m7-10a4 4 0 1 0 0-8 4 4 0 0 0 0 8Zm12 10v-2a4 4 0 0 0-3-3.87M16 3.13a4 4 0 0 1 0 7.75"/></svg></span><div><h2 id="mcp-consent-clients-title">{{ __('settings.mcp.consent_clients_title') }}</h2><p>{{ __('settings.mcp.consent_clients_description') }}</p></div></div>
        @if (count($availableClients) > 10)<label class="mcp-consent-search"><span>{{ __('settings.mcp.consent_search_clients') }}</span><input type="search" data-mcp-client-search autocomplete="off" placeholder="{{ __('settings.mcp.consent_search_placeholder') }}"></label>@endif
        <fieldset class="mcp-consent-list mcp-consent-client-list" aria-labelledby="mcp-consent-clients-title">
          @php foreach ($availableClients as $client): $clientName = (string) $client['name']; @endphp
            <label class="mcp-consent-option" data-mcp-client-name="{{ mb_strtolower($clientName, 'UTF-8') }}"><input type="checkbox" name="client_ids[]" value="{{ (int) $client['id'] }}"><span class="mcp-consent-client-avatar" aria-hidden="true">{{ mb_substr(trim($clientName), 0, 1, 'UTF-8') ?: '?' }}</span><span class="mcp-consent-option-copy"><strong>{{ $clientName }}</strong><small>{{ __('settings.mcp.consent_client_label') }}</small></span></label>
          @endforeach
        </fieldset>
      </section>

      <footer class="mcp-consent-footer"><div class="mcp-consent-security"><span aria-hidden="true"><svg viewBox="0 0 24 24"><path d="M12 2 4 5v6c0 5 3.4 8.5 8 11 4.6-2.5 8-6 8-11V5zM9 12l2 2 4-4"/></svg></span><div><strong>{{ __('settings.mcp.consent_security_title') }}</strong><p>{{ __('settings.mcp.consent_security_description') }}</p></div></div><div class="mcp-consent-actions"><button type="submit" name="decision" value="deny" class="settings-secondary">{{ __('settings.mcp.cancel') }}</button><button type="submit" name="decision" value="approve" class="settings-primary"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M12 2 4 5v6c0 5 3.4 8.5 8 11 4.6-2.5 8-6 8-11V5zM9 12l2 2 4-4"/></svg>{{ __('settings.mcp.authorize') }}</button></div></footer>
    </form>
  </div>
</main>
@push('scripts')
    <script src="{{ \App\Support\AssetVersion::scriptUrl('mcp-consent.js') }}" defer></script>
@endpush
</x-layouts.dashboard>
