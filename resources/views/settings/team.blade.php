@php
    $teamTranslationKeys = [
        'settings.team.add_member',
        'settings.team.new_access',
        'settings.team.send_invite',
        'settings.team.edit_member',
        'settings.team.team_permissions',
        'common.save_changes',
        'settings.team.reactivate_access',
        'settings.team.disable_access',
        'settings.team.confirm_remove',
        'settings.team.confirm_status',
    ];
    $statusLabels = [
        'pending' => __('settings.team.pending'),
        'active' => __('settings.team.active'),
        'disabled' => __('settings.team.disabled'),
    ];
@endphp
<x-layouts.dashboard :page-title="__('settings.nav.team')" active-page="Configurações" body-class="dashboard-body settings-page" :page-styles="['pages/settings.css']" :page-translation-keys="$teamTranslationKeys">
    <main class="settings-main">
        <x-settings-nav section="team" />
        <section class="settings-content">
            <header class="settings-hero settings-hero-action">
                <div>
                    <h1>{{ __('settings.nav.team') }}</h1>
                    <p>{{ __('settings.team.description') }}</p>
                </div>
                <button class="settings-primary" type="button" data-team-add>+ {{ __('settings.team.add_member') }}</button>
            </header>

            @if (is_string($settingsSuccess) && $settingsSuccess !== '')
                <div class="settings-alert is-success">{{ $settingsSuccess }}</div>
            @endif
            @if (is_string($settingsError) && $settingsError !== '')
                <div class="settings-alert is-error">{{ $settingsError }}</div>
            @endif

            @foreach (['installation.invite_link' => $inviteUrl, 'password-recovery.reset_link' => $passwordResetUrl] as $linkLabel => $shareUrl)
                @if (is_string($shareUrl) && $shareUrl !== '')
                    <section class="settings-card settings-form">
                        <div class="settings-grid">
                            <label><span>{{ __($linkLabel) }}</span><input type="text" readonly data-invitation-link value="{{ $shareUrl }}"></label>
                            <div>
                                <button type="button" class="settings-secondary" data-copy-invitation data-copied="{{ __('installation.copied') }}" data-copy-fallback="{{ __('installation.copy_fallback') }}">{{ __('installation.copy_link') }}</button>
                                <p role="status" data-invitation-copy-status></p>
                            </div>
                        </div>
                    </section>
                @endif
            @endforeach

            <section class="settings-card team-card">
                <div class="settings-card-heading">
                    <div>
                        <h2>{{ count($members) }} {{ trans_choice('settings.team.people', count($members)) }}</h2>
                        <p>{{ __('settings.team.owner_access') }}</p>
                    </div>
                    <button class="settings-primary" type="button" data-team-add>+ {{ __('settings.team.add_member') }}</button>
                </div>
                <div class="team-table">
                    <div class="team-table-head">
                        <span>{{ __('settings.team.user') }}</span>
                        <span>{{ __('settings.team.type') }}</span>
                        <span>{{ __('settings.team.clients') }}</span>
                        <span>{{ __('settings.team.status') }}</span>
                        <span>{{ __('settings.team.actions') }}</span>
                    </div>
                    @foreach ($members as $member)
                        @php
                            $isOwner = $member['role'] === 'owner';
                            $ids = $memberAccess[$member['id']] ?? [];
                            $clientNames = [];
                            foreach ($clients as $client) {
                                if (in_array($client['id'], $ids, true)) {
                                    $clientNames[] = $client['name'];
                                }
                            }
                            $memberPayload = json_encode([
                                'id' => $member['id'],
                                'name' => $member['invited_name'],
                                'email' => $member['email'],
                                'allClients' => $member['all_clients'],
                                'clientIds' => $ids,
                                'status' => $member['status'],
                            ], JSON_THROW_ON_ERROR);
                        @endphp
                        <article class="team-row">
                            <div class="team-person">
                                <span>{{ mb_strtoupper(mb_substr($member['invited_name'], 0, 1, 'UTF-8'), 'UTF-8') }}</span>
                                <div><strong>{{ $member['invited_name'] }}</strong><small>{{ $member['email'] }}</small></div>
                            </div>
                            <span data-label="{{ __('settings.team.type') }}" class="team-role">{{ $isOwner ? __('settings.roles.owner') : __('settings.roles.member') }}</span>
                            <span data-label="{{ __('settings.team.clients') }}" class="team-clients">{{ $isOwner || $member['all_clients'] ? __('settings.team.all_clients') : implode(', ', $clientNames) }}</span>
                            <span data-label="{{ __('settings.team.status') }}"><em class="team-status is-{{ $member['status'] }}">{{ $statusLabels[$member['status']] ?? __('settings.team.unavailable') }}</em></span>
                            <div class="team-actions">
                                @if (!$isOwner)
                                    <button type="button" data-team-edit data-member="{{ $memberPayload }}">{{ __('common.edit') }}</button>
                                    @if ($member['status'] === 'active' && $member['user_id'] !== null)
                                        <form method="post" action="{{ route('settings.team.update') }}">
                                            @csrf
                                            <input type="hidden" name="action" value="reset_password">
                                            <input type="hidden" name="member_id" value="{{ $member['id'] }}">
                                            <button data-busy-label="{{ __('common.feedback.actions.generating') }}" type="submit">{{ __('password-recovery.reset_guest') }}</button>
                                        </form>
                                    @endif
                                    @if ($member['status'] === 'pending' || ($member['status'] === 'disabled' && $member['user_id'] === null))
                                        <form method="post" action="{{ route('settings.team.update') }}">
                                            @csrf
                                            <input type="hidden" name="action" value="resend">
                                            <input type="hidden" name="member_id" value="{{ $member['id'] }}">
                                            <button data-busy-label="{{ __('common.feedback.actions.generating') }}" type="submit">{{ __('installation.new_link') }}</button>
                                        </form>
                                        @if ($member['status'] === 'pending')
                                            <form method="post" action="{{ route('settings.team.update') }}">
                                                @csrf
                                                <input type="hidden" name="action" value="revoke_invite">
                                                <input type="hidden" name="member_id" value="{{ $member['id'] }}">
                                                <button data-busy-label="{{ __('common.feedback.actions.revoking') }}" class="settings-danger" type="submit">{{ __('installation.revoke_invite') }}</button>
                                            </form>
                                        @endif
                                    @endif
                                @endif
                            </div>
                        </article>
                    @endforeach
                </div>
            </section>
        </section>
    </main>

    <dialog class="settings-dialog" data-team-dialog>
        <form method="post" action="{{ route('settings.team.update') }}">
            @csrf
            <header>
                <p class="dashboard-kicker" data-team-kicker>{{ __('settings.team.new_access') }}</p>
                <h2 data-team-title>{{ __('settings.team.add_member') }}</h2>
                <p>{{ __('installation.invitation_hint') }}</p>
                <button type="button" data-team-close aria-label="{{ __('common.close') }}">×</button>
            </header>
            <div class="settings-dialog-body">
                <label><span>{{ __('settings.team.name') }}</span><input name="name" required maxlength="200" data-team-name></label>
                <label><span>{{ __('settings.team.email') }}</span><input type="email" name="email" required maxlength="254" data-team-email></label>
                <fieldset class="access-scope">
                    <legend>{{ __('settings.team.client_access') }}</legend>
                    <label><input type="radio" name="access_scope" value="all" checked data-team-scope> <span><strong>{{ __('settings.team.all_clients') }}</strong><small>{{ __('settings.team.all_clients_hint') }}</small></span></label>
                    <label><input type="radio" name="access_scope" value="specific" data-team-scope> <span><strong>{{ __('settings.team.specific_clients') }}</strong><small>{{ __('settings.team.specific_clients_hint') }}</small></span></label>
                </fieldset>
                <div class="client-access-list" data-team-clients hidden>
                    @foreach ($clients as $client)
                        <label><input type="checkbox" name="client_ids[]" value="{{ $client['id'] }}"> <span>{{ $client['name'] }}</span></label>
                    @endforeach
                </div>
                <div class="team-danger-zone" data-team-danger hidden>
                    <p>{{ __('settings.team.access_changes') }}</p>
                    <div>
                        <button data-busy-label="{{ __('common.feedback.actions.disabling') }}" class="settings-secondary" type="submit" data-team-status-button>{{ __('settings.team.disable_access') }}</button>
                        <button data-busy-label="{{ __('common.feedback.actions.removing') }}" class="settings-danger" type="submit" data-team-remove>{{ __('settings.team.remove_member') }}</button>
                    </div>
                    <input type="hidden" name="status" value="disabled" data-team-status>
                </div>
            </div>
            <input type="hidden" name="member_id" data-team-id>
            <input type="hidden" name="action" value="invite" data-team-action>
            <footer>
                <button class="settings-secondary" type="button" data-team-close>{{ __('common.cancel') }}</button>
                <button data-busy-label="{{ __('common.feedback.actions.generating') }}" class="settings-primary" type="submit" data-team-submit>{{ __('installation.new_link') }}</button>
            </footer>
        </form>
    </dialog>

    @push('scripts')
        @if ($inviteUrl !== null || $passwordResetUrl !== null)
            <script src="{{ \App\Support\AssetVersion::scriptUrl('team-invitation-copy.js') }}" defer></script>
        @endif
        <script src="{{ \App\Support\AssetVersion::scriptUrl('settings-team.js') }}" defer></script>
    @endpush
</x-layouts.dashboard>
