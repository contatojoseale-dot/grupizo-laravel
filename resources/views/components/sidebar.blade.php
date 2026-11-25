@props(['activePage' => ''])
@php
    $appName = (string) config('app.name', 'Grupizo');
    $authUser = auth()->user();
    $context = isset($accountContext) && $accountContext instanceof \App\Domain\Accounts\AccountContext
        ? $accountContext
        : null;

    if ($context === null && $authUser instanceof \App\Models\User) {
        $context = app(\App\Domain\Accounts\AccountService::class)->ensureForUser($authUser);
    }

    $sidebarIsOwner = $context?->isOwner() ?? false;
    $hasFullClientAccess = $context === null || $context->hasFullClientAccess();
    $sidebarClients = $authUser instanceof \App\Models\User
        ? app(\App\Domain\Clients\ClientService::class)->allForUser((int) $authUser->id)
        : [];
    $sidebarActiveClient = $authUser instanceof \App\Models\User
        ? app(\App\Domain\Clients\ClientContext::class)->current((int) $authUser->id)
        : null;
    $sidebarCanAddClient = $sidebarIsOwner && \App\Domain\Accounts\InstallationPolicy::allows('clients');
    $sidebarSelectionRequired = $sidebarActiveClient === null && $sidebarClients !== [];
    $sidebarReturnTo = request()->getRequestUri() !== '' ? request()->getRequestUri() : route('dashboard', [], false);
    $sidebarClientSuccess = session('client_context_success');
    $sidebarClientError = session('client_context_error');
    $isAdministrator = $authUser instanceof \App\Models\User
        && app(\App\Domain\Accounts\InstallationAdministration::class)->isAdministrator((int) $authUser->id);

    $navigation = [
        [route('dashboard'), 'Dashboard', 'dashboard', 'sidebar.navigation.dashboard'],
        [route('numbers.index'), 'Contas', 'accounts', 'sidebar.navigation.accounts'],
        [route('groups.index'), 'Grupos', 'groups', 'sidebar.navigation.groups'],
        [route('campaigns.index'), 'Campanhas', 'campaigns', 'sidebar.navigation.campaigns'],
        [route('contacts.index'), 'Contatos', 'contacts', 'sidebar.navigation.contacts'],
    ];
    if ($hasFullClientAccess) {
        $navigation[] = [route('blacklist.index'), 'Lista de Bloqueio', 'blacklist', 'sidebar.navigation.blacklist'];
    }
    $navigation[] = [route('automations.index'), 'Automações', 'automations', 'sidebar.navigation.automations'];
    $navigation[] = [route('reports.index'), 'Relatórios', 'reports', 'sidebar.navigation.reports'];

    $icons = [
        'dashboard' => svg('lucide-layout-dashboard', '', ['aria-hidden' => 'true'])->toHtml(),
        'accounts' => svg('lucide-user', '', ['aria-hidden' => 'true'])->toHtml(),
        'groups' => svg('lucide-users', '', ['aria-hidden' => 'true'])->toHtml(),
        'campaigns' => svg('lucide-megaphone', '', ['aria-hidden' => 'true'])->toHtml(),
        'contacts' => svg('lucide-book-user', '', ['aria-hidden' => 'true'])->toHtml(),
        'blacklist' => svg('lucide-shield-ban', '', ['aria-hidden' => 'true'])->toHtml(),
        'automations' => svg('lucide-workflow', '', ['aria-hidden' => 'true'])->toHtml(),
        'reports' => svg('lucide-file-chart-column', '', ['aria-hidden' => 'true'])->toHtml(),
        'workspace' => svg('lucide-layers', '', ['aria-hidden' => 'true'])->toHtml(),
        'client' => svg('lucide-briefcase', '', ['aria-hidden' => 'true'])->toHtml(),
    ];

    $userName = $appName;
    if ($authUser instanceof \App\Models\User) {
        $parts = array_filter([
            trim((string) ($authUser->first_name ?? '')),
            trim((string) ($authUser->last_name ?? '')),
        ], static fn (string $part): bool => $part !== '');
        $userName = trim(implode(' ', $parts));
        if ($userName === '') {
            $userName = trim((string) ($authUser->company_name ?? ''));
        }
        if ($userName === '') {
            $userName = $authUser->email;
        }
    }

    $userInitials = '';
    foreach (array_slice(preg_split('/\s+/u', $userName) ?: [], 0, 2) as $part) {
        $userInitials .= mb_strtoupper(mb_substr($part, 0, 1, 'UTF-8'), 'UTF-8');
    }
    if ($userInitials === '') {
        $userInitials = 'G';
    }

    $sidebarProfileImageUrl = null;
    if ($authUser instanceof \App\Models\User) {
        $sidebarProfile = app(\App\Domain\Accounts\AccountService::class)->profile((int) $authUser->id);
        $resolvedAvatar = app(\App\Domain\Media\ManagedMedia::class)->resolveStoredPath($sidebarProfile['profile_image_path'], 'profile-images');
        if ($resolvedAvatar !== null) {
            $sidebarProfileImageUrl = route('settings.profile-image', ['v' => (int) filemtime($resolvedAvatar)]);
        }
    }

    $rawSupportEmail = trim((string) config('grupizo.support_email', ''));
    $supportEmail = filter_var($rawSupportEmail, FILTER_VALIDATE_EMAIL) !== false ? $rawSupportEmail : '';
    [$deleteBeforeName, $deleteAfterName] = array_pad(explode(':name', __('sidebar.clients.delete_description'), 2), 2, '');
@endphp
@if ((is_string($sidebarClientSuccess) && $sidebarClientSuccess !== '') || (is_string($sidebarClientError) && $sidebarClientError !== ''))
<div class="client-context-toast {{ is_string($sidebarClientError) && $sidebarClientError !== '' ? 'is-error' : 'is-success' }}" role="status" data-client-context-toast>
    <span aria-hidden="true">{{ is_string($sidebarClientError) && $sidebarClientError !== '' ? '!' : '✓' }}</span><p>{{ $sidebarClientError ?: $sidebarClientSuccess }}</p><button type="button" data-client-context-toast-close aria-label="{{ __('sidebar.close_notice') }}">×</button>
</div>
@endif
<aside class="sidebar" data-sidebar aria-label="{{ __('sidebar.menu') }}">
    <div class="sidebar-header">
        <a class="brand" href="{{ route('dashboard') }}"><span class="brand-mark" aria-hidden="true"><img src="/assets/brand/app-icon.svg" alt="" width="1254" height="1254" decoding="async"></span><span class="brand-name">{{ $appName }}</span></a>
        <button class="sidebar-toggle" type="button" data-sidebar-toggle aria-label="{{ __('sidebar.collapse_menu') }}" aria-expanded="true" title="{{ __('sidebar.collapse_menu') }}">
            <x-lucide-panel-left-close class="toggle-icon toggle-collapse" aria-hidden="true" />
            <x-lucide-panel-left-open class="toggle-icon toggle-expand" aria-hidden="true" />
        </button>
    </div>
    <button class="sidebar-client-switcher{{ $sidebarSelectionRequired ? ' is-empty' : '' }}" type="button" data-client-context-open data-sidebar-tooltip="{{ $sidebarActiveClient !== null ? __('sidebar.clients.active_tooltip', ['name' => $sidebarActiveClient['name']]) : __('sidebar.select_client') }}" aria-haspopup="dialog" title="{{ __($sidebarSelectionRequired ? 'sidebar.select_client' : 'sidebar.switch_client') }}">
        <span class="sidebar-client-workspace-icon" data-icon-motion="stack" aria-hidden="true">{!! $icons['workspace'] !!}</span>
        <span class="sidebar-client-copy"><small>{{ __('sidebar.active_client') }}</small><strong>{{ $sidebarActiveClient !== null ? $sidebarActiveClient['name'] : __('sidebar.select_client') }}</strong></span>
        <x-lucide-chevron-down class="sidebar-client-chevron" aria-hidden="true" />
    </button>
    <div class="sidebar-navigation-scroll">
        <nav>
            @foreach ($navigation as [$href, $label, $icon, $translationKey])
                <a href="{{ $href }}" class="{{ $activePage === $label ? 'is-active' : '' }}" @if ($activePage === $label) aria-current="page" @endif aria-label="{{ __($translationKey) }}" title="{{ __($translationKey) }}">
                    <span class="sidebar-nav-icon" data-icon-motion="{{ $icon }}" aria-hidden="true">{!! $icons[$icon] !!}</span><span class="sidebar-nav-label">{{ __($translationKey) }}</span>
                </a>
            @endforeach
        </nav>
    </div>
    <footer class="sidebar-footer">
        <button class="sidebar-task-trigger" type="button" popovertarget="task-center" data-task-center-trigger data-sidebar-tooltip="{{ __('tasks.title') }}" aria-label="{{ __('tasks.open') }}">
            <span class="sidebar-nav-icon" aria-hidden="true"><x-lucide-list-checks /></span>
            <span class="sidebar-nav-label">{{ __('tasks.title') }}</span>
            <span class="sidebar-task-count" data-task-center-count hidden></span>
        </button>
        <button class="sidebar-profile-trigger" type="button" data-sidebar-profile-trigger data-sidebar-tooltip="{{ __('sidebar.profile.tooltip', ['name' => $userName]) }}" aria-haspopup="menu" aria-expanded="false" aria-controls="sidebar-profile-menu" aria-label="{{ __('sidebar.profile.open', ['name' => $userName]) }}" title="{{ $userName }}">
            <span class="sidebar-profile-avatar" aria-hidden="true">@if ($sidebarProfileImageUrl !== null)<img src="{{ $sidebarProfileImageUrl }}" alt="">@else{{ $userInitials }}@endif</span>
            <span class="sidebar-profile-copy"><strong>{{ $userName }}</strong><small>{{ __('installation.independent') }}</small></span>
            <x-lucide-chevron-down class="sidebar-profile-chevron" aria-hidden="true" />
        </button>
    </footer>
</aside>

<section class="task-center" id="task-center" popover="auto" aria-labelledby="task-center-title" data-task-center data-url="{{ route('tasks.index') }}">
    <header class="task-center-header">
        <h2 id="task-center-title">{{ __('tasks.title') }}</h2>
        <p>{{ __('tasks.scope') }}</p>
        <span class="task-center-sync" data-task-center-sync role="status" aria-live="polite" hidden></span>
    </header>
    <div class="task-center-list" data-task-center-list aria-live="polite"></div>
</section>

<div class="sidebar-profile-menu" id="sidebar-profile-menu" data-sidebar-profile-menu popover="manual" role="menu" aria-label="{{ __('sidebar.profile.menu') }}">
    <header class="sidebar-profile-menu-header">
        <span class="sidebar-profile-avatar" aria-hidden="true">@if ($sidebarProfileImageUrl !== null)<img src="{{ $sidebarProfileImageUrl }}" alt="">@else{{ $userInitials }}@endif</span>
        <span><strong>{{ $userName }}</strong><small>{{ __('installation.independent') }}</small></span>
    </header>
    <div class="sidebar-profile-menu-list">
        <a href="{{ route('settings.account') }}" role="menuitem"><span class="sidebar-profile-menu-icon" data-icon-motion="gear" aria-hidden="true"><x-lucide-settings class="sidebar-settings-icon" /></span>{{ __('sidebar.profile.settings') }}</a>
        @auth
            <x-theme-selector />
        @endauth
        <x-locale-selector />
        @if ($isAdministrator)
            <a href="{{ route('settings.installation') }}" role="menuitem">{{ __('installation.title') }}</a>
        @endif
        @if ($supportEmail !== '')
            <a href="mailto:{{ $supportEmail }}" role="menuitem"><span class="sidebar-profile-menu-icon" aria-hidden="true"><x-lucide-headphones /></span>{{ __('sidebar.profile.help') }}</a>
        @endif
        <form method="post" action="{{ route('logout') }}" role="none">
            @csrf
            <button data-busy-label="{{ __('common.feedback.actions.signing_out') }}" class="is-danger" type="submit" role="menuitem"><span class="sidebar-profile-menu-icon" data-icon-motion="logout" aria-hidden="true"><x-lucide-log-out /></span>{{ __('sidebar.logout') }}</button>
        </form>
    </div>
</div>

<dialog class="client-context-dialog" data-client-context-dialog data-selection-required="{{ $sidebarSelectionRequired ? 'true' : 'false' }}" aria-labelledby="client-context-title">
    <section class="client-context-shell">
        @if (!$sidebarSelectionRequired)
            <button class="dialog-close" type="button" data-client-context-close aria-label="{{ __('common.close') }}">×</button>
        @endif
        <header class="client-context-header">
            <h2 id="client-context-title">{{ __($sidebarClients === [] ? 'sidebar.clients.first' : 'sidebar.clients.select_heading') }}</h2>
            <p>{{ __('sidebar.clients.intro') }}</p>
        </header>

        @if ($sidebarClients !== [])
            <div class="client-context-list" role="list" aria-label="{{ __('sidebar.clients.list') }}">
                @foreach ($sidebarClients as $sidebarClient)
                    @php $isActiveSidebarClient = $sidebarActiveClient !== null && $sidebarActiveClient['id'] === $sidebarClient['id']; @endphp
                    <article class="client-context-option{{ $isActiveSidebarClient ? ' is-active' : '' }}" role="listitem">
                        <form method="post" action="{{ route('client-context.update') }}" class="client-context-select-form">
                            @csrf
                            <input type="hidden" name="action" value="select">
                            <input type="hidden" name="client_id" value="{{ $sidebarClient['id'] }}">
                            <input type="hidden" name="return_to" value="{{ $sidebarReturnTo }}">
                            <button data-busy-label="{{ __('common.feedback.actions.switching') }}" type="submit" class="client-context-select" @if ($isActiveSidebarClient) aria-current="true" @endif>
                                <span class="client-context-monogram" aria-hidden="true">{{ mb_strtoupper(mb_substr($sidebarClient['name'], 0, 1, 'UTF-8'), 'UTF-8') }}</span>
                                <span><strong>{{ $sidebarClient['name'] }}</strong><small>{{ trans_choice('sidebar.clients.registered_numbers', $sidebarClient['accounts_count']) }}</small></span>
                                @if ($isActiveSidebarClient)
                                    <em>{{ __('sidebar.clients.active') }}</em>
                                @endif
                            </button>
                        </form>
                        @if ($sidebarIsOwner)
                            <div class="client-context-option-actions">
                                <button type="button" data-client-context-edit data-client-id="{{ $sidebarClient['id'] }}" data-client-name="{{ $sidebarClient['name'] }}" aria-label="{{ __('sidebar.clients.edit_named', ['name' => $sidebarClient['name']]) }}" title="{{ __('sidebar.clients.edit') }}"><x-lucide-pencil aria-hidden="true" /></button>
                                <button type="button" class="is-danger" data-client-context-delete data-client-id="{{ $sidebarClient['id'] }}" data-client-name="{{ $sidebarClient['name'] }}" aria-label="{{ __('sidebar.clients.delete_named', ['name' => $sidebarClient['name']]) }}" title="{{ __('sidebar.clients.delete') }}"><x-lucide-trash-2 aria-hidden="true" /></button>
                            </div>
                        @endif
                    </article>
                @endforeach
            </div>
        @else
            <div class="client-context-empty"><strong>{{ __('sidebar.clients.empty_title') }}</strong><p>{{ __('sidebar.clients.empty_description') }}</p></div>
        @endif

        <footer class="client-context-footer">
            <span>{{ trans_choice('sidebar.clients.registered_clients', count($sidebarClients)) }}</span>
            @if ($sidebarCanAddClient)
                <button class="client-add-button" type="button" data-client-context-add><span aria-hidden="true">+</span> {{ __('sidebar.clients.add') }}</button>
            @endif
        </footer>
    </section>
</dialog>

<dialog class="client-dialog client-context-form-dialog" data-client-context-add-dialog aria-labelledby="client-context-add-title">
    <form method="post" action="{{ route('client-context.update') }}">
        @csrf
        <button class="dialog-close" type="button" data-client-context-form-close aria-label="{{ __('common.close') }}">×</button>
        <h2 id="client-context-add-title">{{ __('sidebar.clients.new') }}</h2>
        <p>{{ __('sidebar.clients.create_description') }}</p>
        <label class="field"><span>{{ __('sidebar.clients.name') }}</span><input type="text" name="client_name" required minlength="2" maxlength="120" autocomplete="organization" placeholder="{{ __('sidebar.clients.name_placeholder') }}"></label>
        <input type="hidden" name="action" value="create">
        <input type="hidden" name="return_to" value="{{ $sidebarReturnTo }}">
        <div class="dialog-actions"><button class="confirm-cancel" type="button" data-client-context-form-close>{{ __('common.cancel') }}</button><button data-busy-label="{{ __('common.feedback.actions.creating') }}" class="client-add-button" type="submit">{{ __('sidebar.clients.add') }}</button></div>
    </form>
</dialog>

<dialog class="client-dialog client-context-form-dialog" data-client-context-edit-dialog aria-labelledby="client-context-edit-title">
    <form method="post" action="{{ route('client-context.update') }}">
        @csrf
        <button class="dialog-close" type="button" data-client-context-form-close aria-label="{{ __('common.close') }}">×</button>
        <h2 id="client-context-edit-title">{{ __('sidebar.clients.edit') }}</h2>
        <p>{{ __('sidebar.clients.edit_description') }}</p>
        <label class="field"><span>{{ __('sidebar.clients.name') }}</span><input type="text" name="client_name" required minlength="2" maxlength="120" autocomplete="organization" data-client-context-edit-name></label>
        <input type="hidden" name="client_id" data-client-context-edit-id>
        <input type="hidden" name="action" value="update">
        <input type="hidden" name="return_to" value="{{ $sidebarReturnTo }}">
        <div class="dialog-actions"><button class="confirm-cancel" type="button" data-client-context-form-close>{{ __('common.cancel') }}</button><button data-busy-label="{{ __('common.feedback.actions.saving') }}" class="client-add-button" type="submit">{{ __('common.save_changes') }}</button></div>
    </form>
</dialog>

<dialog class="confirm-dialog client-context-delete-dialog" data-client-context-delete-dialog aria-labelledby="client-context-delete-title">
    <form method="post" action="{{ route('client-context.update') }}">
        @csrf
        <h2 id="client-context-delete-title">{{ __('sidebar.clients.delete_heading') }}</h2>
        <p>{{ $deleteBeforeName }}<strong data-client-context-delete-name></strong>{{ $deleteAfterName }}</p>
        <input type="hidden" name="client_id" data-client-context-delete-id>
        <input type="hidden" name="action" value="delete">
        <input type="hidden" name="return_to" value="{{ $sidebarReturnTo }}">
        <div class="confirm-actions"><button class="confirm-cancel" type="button" data-client-context-form-close>{{ __('common.cancel') }}</button><button data-busy-label="{{ __('common.feedback.actions.deleting') }}" class="confirm-delete" type="submit">{{ __('sidebar.clients.delete') }}</button></div>
    </form>
</dialog>
