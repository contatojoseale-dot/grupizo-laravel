@php
    $groupsTranslationKeys = [
        'groups.sync.loading', 'groups.invite.first', 'groups.invite.copied', 'groups.invite.copy_failed',
        'groups.invite.loading', 'groups.invite.unavailable', 'groups.invite.updated', 'groups.invite.failed',
        'groups.type.community', 'groups.type.group_lower', 'groups.edit.named', 'groups.edit.kicker_community',
        'groups.edit.kicker', 'groups.edit.name_community', 'groups.edit.name_group', 'groups.send.kicker_community',
        'groups.send.kicker_group', 'groups.send.description_community', 'groups.send.description_group', 'groups.type.group',
        'groups.remove.default_community', 'groups.remove.default_group', 'groups.remove.selected_number',
        'groups.remove.kicker_community', 'groups.remove.kicker_group', 'groups.remove.title_community',
        'groups.remove.title_group', 'groups.remove.copy_community', 'groups.remove.copy_group', 'groups.media.ready',
        'groups.edit.photo_community', 'groups.edit.photo_group', 'groups.media.hint', 'groups.media.selected',
        'groups.media.add', 'groups.preview.placeholder', 'groups.format.default_text', 'groups.crop.kicker_community',
        'groups.crop.kicker_group',
    ];
    $pageUrl = static function (int $target) use ($filters): string {
        return route('groups.index', array_filter([
            'q' => $filters['search'],
            'type' => $filters['entity_type'],
            'status' => $filters['status'],
            'availability' => $filters['availability'] !== 'active' ? $filters['availability'] : null,
            'number' => $filters['account_id'],
            'campaign' => $filters['campaign_id'] ?? ($filters['campaign'] === 'none' ? 'none' : null),
            'sort' => $filters['sort'] !== 'name' ? $filters['sort'] : null,
            'page' => $target > 1 ? $target : null,
        ], static fn (mixed $value): bool => $value !== null && $value !== ''));
    };
    // A tela de campanha chega na Etapa 7; até lá o card mostra a campanha sem levar a uma rota inexistente.
    $campaignUrl = static fn (int $campaignId): string => \Illuminate\Support\Facades\Route::has('campaigns.show')
        ? route('campaigns.show', ['campaign' => $campaignId])
        : '#';
    [$descriptionBefore, $descriptionAfter] = array_pad(explode(':name', __('groups.header.description'), 2), 2, '');
    [$sendTitleBefore, $sendTitleAfter] = array_pad(explode(':name', __('groups.send.title'), 2), 2, '');
    [$campaignWarningBefore, $campaignWarningAfter] = array_pad(explode(':campaign', __('groups.remove.campaign_description'), 2), 2, '');
    $removalParts = array_pad(preg_split('/:(?:name|number|action)/', __('groups.remove.description')) ?: [], 4, '');
    $hasFilters = $filters['search'] !== '' || $filters['entity_type'] !== '' || $filters['status'] !== '' || $filters['availability'] !== 'active'
        || $filters['account_id'] !== null || $filters['campaign'] !== '' || $filters['sort'] !== 'name';
    $successMessage = session('success');
    $errorMessage = session('error');
@endphp
<x-layouts.dashboard :page-title="__('groups.title')" active-page="Grupos" :page-styles="['pages/groups.css']" :page-translation-keys="$groupsTranslationKeys">
<main class="groups-main">
    <header class="groups-header">
        <div>
            <p class="dashboard-kicker">{{ __('groups.kicker') }}</p>
            <h1>{{ __('groups.title') }}</h1>
            <p>{{ $descriptionBefore }}<strong>{{ $activeClient['name'] }}</strong>{{ $descriptionAfter }}</p>
        </div>
        <div class="groups-header-side">
            <div class="groups-summary">
                <div><strong>{{ number_format($total, 0, ',', '.') }}</strong><span>{{ trans_choice('groups.summary.items_count', $total) }}</span></div>
                <div><strong>{{ $connectedCount }}/{{ count($options['accounts']) }}</strong><span>{{ trans_choice('groups.summary.online_count', $connectedCount) }}</span></div>
            </div>
            <form class="groups-sync" method="post" action="{{ route('groups.update') }}" data-groups-sync-form>
                @csrf
                <input type="hidden" name="action" value="synchronize">
                <span class="groups-sync-status">
                    <small>{{ __('groups.sync.last') }}</small>
                    @if ($lastSynchronizedAt !== null)
                    <time datetime="{{ $lastSynchronizedAt->format(DATE_ATOM) }}">{{ __('groups.sync.datetime', ['date' => $lastSynchronizedAt->format('d/m/Y'), 'time' => $lastSynchronizedAt->format('H:i')]) }}</time>
                    @else
                    <strong>{{ __('groups.sync.never') }}</strong>
                    @endif
                </span>
                <button
                    type="submit"
                    data-groups-sync-button
                    @if ($connectedCount < 1)
                    disabled
                    title="{{ __('groups.sync.connect_hint') }}"
                    @endif
                ><svg viewBox="0 0 24 24" aria-hidden="true">
                        <path d="M20 7v5h-5"></path>
                        <path d="M4 17v-5h5"></path>
                        <path d="M6.1 9a7 7 0 0 1 11.5-2.6L20 9M4 15l2.4 2.6A7 7 0 0 0 17.9 15"></path>
                    </svg><span data-groups-sync-label>{{ __('groups.sync.title') }}</span></button>
            </form>
        </div>
    </header>
    @if (is_string($successMessage) && $successMessage !== '')<div class="alert alert-success" role="status">
        <span aria-hidden="true">✓</span>{{ $successMessage }}</div>@endif
    @if (is_string($errorMessage) && $errorMessage !== '')<div class="alert alert-error" role="alert">{{ $errorMessage }}</div>@endif
    @foreach ($errors->get('action') as $error)<div class="alert alert-error" role="alert">{{ $error }}</div>@endforeach
    <form class="groups-toolbar" method="get" action="{{ route('groups.index') }}" role="search">
        <label
            class="groups-search floating-field"
            data-floating-field
            data-filled="{{ $filters['search'] !== '' ? 'true' : 'false' }}"
        ><input
            class="floating-field__input"
            type="search"
            name="q"
            value="{{ $filters['search'] }}"
            placeholder=" "
            aria-label="{{ __('groups.filters.search') }}"
            data-floating-field-input
        ><span class="floating-field__label"><svg class="floating-field__icon" viewBox="0 0 24 24" aria-hidden="true">
                    <circle cx="11" cy="11" r="7"></circle>
                    <path d="m16 16 5 5"></path>
                </svg><span>{{ __('groups.filters.search') }}</span></span></label>
        <select name="type" aria-label="{{ __('groups.filters.type') }}">
            <option value="">{{ __('groups.filters.all_types') }}</option>
            <option value="group"@selected($filters['entity_type'] === 'group')>{{ __('groups.filters.groups') }}</option>
            <option value="community"@selected($filters['entity_type'] === 'community')>{{ __('groups.filters.communities') }}</option>
        </select>
        <select name="status" aria-label="{{ __('groups.filters.status') }}">
            <option value="">{{ __('groups.filters.all_status') }}</option>
            <option value="connected"@selected($filters['status'] === 'connected')>{{ __('groups.filters.connected') }}</option>
            <option value="disconnected"@selected($filters['status'] === 'disconnected')>{{ __('groups.filters.disconnected') }}</option>
        </select>
        <select name="availability" aria-label="{{ __('groups.filters.availability') }}">
            <option value="active"@selected($filters['availability'] === 'active')>{{ __('groups.filters.active') }}</option>
            <option value="unavailable"@selected($filters['availability'] === 'unavailable')>{{ __('groups.filters.unavailable') }}</option>
        </select>
        <select name="number" aria-label="{{ __('groups.filters.number') }}">
            <option value="">{{ __('groups.filters.all_numbers') }}</option>
            @foreach ($options['accounts'] as $account)
            <option value="{{ (int) $account['id'] }}"@selected((int) $filters['account_id'] === (int) $account['id'])>{{ (string) ($account['display_name'] ?: $account['phone_number']) }}</option>
            @endforeach
        </select>
        <select name="campaign" aria-label="{{ __('groups.filters.campaign') }}">
            <option value="">{{ __('groups.filters.all_campaigns') }}</option>
            <option value="none"@selected($filters['campaign'] === 'none')>{{ __('groups.filters.no_campaign') }}</option>
            @foreach ($options['campaigns'] as $campaign)
            <option value="{{ (int) $campaign['id'] }}"@selected((int) $filters['campaign_id'] === (int) $campaign['id'])>{{ (string) $campaign['name'] }}</option>
            @endforeach
        </select>
        <select name="sort" aria-label="{{ __('groups.filters.sort') }}">
            <option value="name"@selected($filters['sort'] === 'name')>{{ __('groups.filters.name') }}</option>
            <option value="members"@selected($filters['sort'] === 'members')>{{ __('groups.filters.members') }}</option>
            <option value="recent"@selected($filters['sort'] === 'recent')>{{ __('groups.filters.recent') }}</option>
            <option value="number"@selected($filters['sort'] === 'number')>{{ __('groups.filters.by_number') }}</option>
        </select>
        <button type="submit">{{ __('groups.filters.apply') }}</button>
    </form>
    @if ($hasFilters)<a class="groups-clear" href="{{ route('groups.index') }}">{{ __('groups.filters.clear') }}</a>@endif
    @if ($groups === [])<section class="groups-empty">
        <span aria-hidden="true">◎</span>
        <h2>{{ $filters['search'] !== '' ? __('groups.empty.search') : __('groups.empty.title') }}</h2>
        <p>{{ $hasAccounts ? __('groups.empty.filters') : __('groups.empty.no_numbers') }}</p>
    </section>@else
    <section class="groups-grid" aria-label="{{ __('groups.grid_label') }}">
    @foreach ($groups as $group)
        @php
            $available = (string) ($group['availability_status'] ?? 'active') === 'active';
            $connected = (string) $group['connection_status'] === 'connected' && $available;
            $picture = is_string($group['picture_url'] ?? null) ? $group['picture_url'] : '';
            $isCommunity = ($group['entity_type'] ?? 'group') === 'community';
            $groupName = (string) $group['group_name'];
            $inviteUrl = is_string($group['invite_url'] ?? null) && preg_match('#^https://chat\.whatsapp\.com/[A-Za-z0-9_-]{8,64}$#D', $group['invite_url']) === 1
                ? $group['invite_url']
                : '';
            $groupData = json_encode([
                'id' => (int) $group['id'],
                'name' => $groupName,
                'description' => (string) ($group['group_description'] ?? ''),
                'picture' => $picture,
                'connected' => $connected,
                'entityType' => $isCommunity ? 'community' : 'group',
            ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            $accountLabel = (string) ($group['account_name'] ?: $group['account_phone']);
        @endphp
        <article class="group-card{{ $connected ? '' : ' is-offline' }}{{ $available ? '' : ' is-unavailable' }}{{ $isCommunity ? ' is-community' : '' }}">
            <div class="group-card-top">
                <div class="group-card-avatar">
                    <span aria-hidden="true">{{ mb_strtoupper(mb_substr($groupName, 0, 1)) }}</span>
                    @if ($picture !== '')
                    <img
                        src="{{ $picture }}"
                        alt="{{ __('groups.card.photo_alt', ['name' => $groupName]) }}"
                        loading="lazy"
                        referrerpolicy="no-referrer"
                    >
                    @endif
                </div>
                <div class="group-card-identity">
                    <p>{{ $isCommunity ? __('groups.type.community_card') : __('groups.type.group_card') }}</p>
                    <h2>{{ $groupName }}</h2><span class="group-number-status {{ $connected ? 'is-connected' : 'is-disconnected' }}">
                        <i></i>{{ !$available ? __('groups.status.unavailable') : ($connected ? __('groups.status.connected') : __('groups.status.disconnected')) }}</span></div>
                <div
                    class="group-card-utilities"
                    data-card-action-menu
                    data-menu-label="{{ __('accounts.card_actions.open') }}"
                    data-configure-label="{{ __('accounts.card_actions.settings') }}"
                    data-remove-label="{{ __('accounts.card_actions.remove') }}"
                >
                    <button
                        type="button"
                        data-group-edit
                        data-group='{{ $groupData }}'
                        aria-label="{{ __($isCommunity ? 'groups.edit.named_community' : 'groups.edit.named_group', ['name' => $groupName]) }}"
                        @if (!$connected)
                        disabled
                        title="{{ __('groups.edit.reconnect') }}"
                        @endif
                    ><span class="group-settings-icon" aria-hidden="true"></span></button>
                    <button
                        class="is-danger"
                        type="button"
                        data-group-remove
                        data-group-id="{{ (int) $group['id'] }}"
                        data-group-name="{{ $groupName }}"
                        data-group-number="{{ $accountLabel }}"
                        data-group-campaign="{{ (string) ($group['campaign_name'] ?? '') }}"
                        data-entity-type="{{ $isCommunity ? 'community' : 'group' }}"
                        aria-label="{{ __($isCommunity ? 'groups.remove.named_community' : 'groups.remove.named_group', ['name' => $groupName]) }}"
                        @if (!$connected)
                        disabled
                        title="{{ __('groups.remove.reconnect') }}"
                        @endif
                    ><svg viewBox="0 0 24 24" aria-hidden="true">
                            <path d="M4 7h16M9 7V4h6v3"></path>
                            <path d="m18 7-1 13H7L6 7m4 4v5m4-5v5"></path>
                        </svg></button>
                </div>
            </div>
            <p class="group-card-description">{{ (string) ($group['group_description'] ?: ($isCommunity ? __('groups.description.community') : __('groups.description.group'))) }}</p>
            <div class="group-card-meta">
                <span>
                    <svg viewBox="0 0 24 24">
                        <circle cx="9" cy="8" r="3"></circle>
                        <circle cx="17" cy="10" r="2.5"></circle>
                        <path d="M3.5 20c.6-3.2 2.5-5 5.5-5 3.1 0 5 1.8 5.6 5M15 15.4c3 .1 4.8 1.7 5.5 4.6"></path>
                    </svg>{{ trans_choice('groups.members', (int) $group['member_count']) }}</span>
                <span title="{{ (string) $group['account_phone'] }}">
                    <svg viewBox="0 0 24 24">
                        <rect x="7" y="2" width="10" height="20" rx="2"></rect>
                        <path d="M10 5h4M11 18h2"></path>
                    </svg>{{ $accountLabel }}</span>
                @if ($isCommunity)
                <span class="group-engagement">
                    <b>{{ __('groups.engagement.label') }} {{ (int) ($group['engagement_participant_count'] ?? 0) > 0 ? number_format((float) $group['engagement_score'], 0, ',', '.') . '%' : '—' }}</b>
                    <button type="button" aria-label="{{ __('campaigns.detail.interface.como_o_engajamento_e_calculado') }}">i<span role="tooltip">
                            <strong><svg viewBox="0 0 24 24" aria-hidden="true">
                                    <path d="M3 20V15M7 20v-8M11 20v-5M15 20V9M19 20V5"></path>
                                    <path d="m3 11 5-4 4 2 8-6M16 3h4v4"></path>
                                </svg>{{ __('campaigns.detail.interface.como_o_engajamento_e_calculado') }}</strong>
                            <em>{{ __('campaigns.detail.interface.calculado_com_base_em_leituras_reacoes_e_respostas_em_enquet') }}</em>
                        </span></button>
                </span>
                @endif
            </div>
            @if (is_string($group['campaign_name'] ?? null) && $group['campaign_name'] !== '')<a class="group-campaign" href="{{ $campaignUrl((int) $group['campaign_id']) }}">
                <small>{{ __('groups.campaign.linked') }}</small>
                <strong>{{ (string) $group['campaign_name'] }}</strong>
                <span>↗</span>
            </a>@else<div class="group-campaign is-empty">
                <small>{{ __('groups.filters.campaign') }}</small>
                <strong>{{ __('groups.campaign.none') }}</strong>
            </div>@endif
            <div class="group-invite" data-group-invite>
                <small>{{ __($isCommunity ? 'groups.invite.label_community' : 'groups.invite.label_group') }}</small>
                <div class="group-invite-row">
                    @if ($inviteUrl !== '')
                    <a
                        class="group-invite-value"
                        href="{{ $inviteUrl }}"
                        target="_blank"
                        rel="noopener noreferrer"
                        data-group-invite-value
                    >{{ $inviteUrl }}</a>
                    @else
                    <a class="group-invite-value is-empty" aria-disabled="true" data-group-invite-value>{{ __('groups.invite.empty') }}</a>
                    @endif
                    <div class="group-invite-actions">
                        <button
                            type="button"
                            data-group-copy-invite
                            data-invite-url="{{ $inviteUrl }}"
                            aria-label="{{ __('groups.invite.copy') }}"
                            title="{{ __('groups.invite.copy') }}"
                            @disabled($inviteUrl === '')
                        ><svg viewBox="0 0 24 24" aria-hidden="true">
                                <rect x="9" y="9" width="11" height="11" rx="2"></rect>
                                <path d="M15 9V6a2 2 0 0 0-2-2H6a2 2 0 0 0-2 2v7a2 2 0 0 0 2 2h3"></path>
                            </svg></button>
                        <button
                            type="button"
                            data-group-refresh-invite
                            data-invite-endpoint="{{ route('groups.invite', ['item' => (int) $group['id'], 'format' => 'json']) }}"
                            aria-label="{{ __('groups.invite.refresh') }}"
                            title="{{ __('groups.invite.refresh') }}"
                            @disabled(!$connected)
                        ><svg viewBox="0 0 24 24" aria-hidden="true">
                                <path d="M20 7v5h-5"></path>
                                <path d="M4 17v-5h5"></path>
                                <path d="M6.1 9a7 7 0 0 1 11.5-2.6L20 9M4 15l2.4 2.6A7 7 0 0 0 17.9 15"></path>
                            </svg></button>
                    </div>
                </div>
                <span class="group-invite-feedback" data-group-invite-feedback aria-live="polite"></span>
            </div>
            <button
                class="group-send-button"
                type="button"
                data-group-send
                data-group-id="{{ (int) $group['id'] }}"
                data-group-name="{{ $groupName }}"
                data-group-picture="{{ $picture }}"
                data-entity-type="{{ $isCommunity ? 'community' : 'group' }}"
                @if (!$connected)
                disabled
                title="{{ __('groups.send.reconnect') }}"
                @endif
            >{{ __('groups.send.action') }}</button>
        </article>
    @endforeach
    </section>
    @endif
    @if ($totalPages > 1)<nav class="groups-pagination" aria-label="{{ __('groups.pagination.label') }}">
        @if ($filters['page'] > 1)
        <a href="{{ $pageUrl($filters['page'] - 1) }}">{{ __('groups.pagination.previous') }}</a>
        @else
        <a aria-disabled="true">{{ __('groups.pagination.previous') }}</a>
        @endif
        <div>@for ($number = 1; $number <= $totalPages; $number++)<a href="{{ $pageUrl($number) }}" @if ($number === $filters['page']) aria-current="page" @endif>{{ $number }}</a>@endfor</div>
        @if ($filters['page'] < $totalPages)
        <a href="{{ $pageUrl($filters['page'] + 1) }}">{{ __('groups.pagination.next') }}</a>
        @else
        <a aria-disabled="true">{{ __('groups.pagination.next') }}</a>
        @endif
    </nav>@endif
</main>

<dialog class="client-dialog group-edit-dialog" id="group-edit-dialog">
    <form method="post" action="{{ route('groups.update') }}" enctype="multipart/form-data">
        <button class="dialog-close" type="button" data-group-dialog-close aria-label="{{ __('common.close') }}">×</button>
        <p class="dashboard-kicker" data-group-edit-kicker>{{ __('groups.edit.kicker') }}</p>
        <h2 data-group-edit-title>{{ __('groups.edit.title') }}</h2>
        <p>{{ __('groups.edit.description') }}</p>
        <label class="field">
            <span data-group-edit-name-label>{{ __('groups.edit.name_group') }}</span>
            <input type="text" name="group_name" minlength="2" maxlength="120" required data-group-edit-name>
        </label>
        <label class="field">
            <span>{{ __('groups.edit.description_label') }} <small>{{ __('groups.edit.optional') }}</small></span>
            <textarea name="group_description" maxlength="1000" data-group-edit-description></textarea>
        </label>
        <section class="group-upload"><input
            id="group-edit-image"
            type="file"
            name="group_image"
            accept="image/jpeg,image/png,image/webp"
            data-group-edit-image
        ><label for="group-edit-image">
                <span>↑</span>
                <div><strong data-group-edit-image-title>{{ __('groups.edit.photo_group') }}</strong><small data-group-edit-image-name>{{ __('groups.media.hint') }}</small></div>
                <b>{{ __('groups.media.choose') }}</b>
            </label></section>
        <input type="hidden" name="group_id" data-group-edit-id>
        <input type="hidden" name="action" value="edit">
        @csrf
        <div class="dialog-actions">
            <button class="confirm-cancel" type="button" data-group-dialog-close>{{ __('common.cancel') }}</button>
            <button class="client-add-button" type="submit">{{ __('common.save_changes') }}</button>
        </div>
    </form>
</dialog>

<dialog class="group-message-dialog" id="group-message-dialog">
    <section>
        <form method="post" action="{{ route('groups.update') }}" enctype="multipart/form-data">
            <button class="dialog-close" type="button" data-group-dialog-close aria-label="{{ __('common.close') }}">×</button>
            <p class="dashboard-kicker" data-group-message-kicker>{{ __('groups.send.kicker_group') }}</p>
            <h2>{{ $sendTitleBefore }}<span data-group-message-title></span>{{ $sendTitleAfter }}</h2>
            <p data-group-message-copy>{{ __('groups.send.description_group') }}</p>
            <div class="group-message-toolbar" role="toolbar" aria-label="{{ __('groups.format.label') }}">
                <button
                    type="button"
                    data-group-format="bold"
                    title="{{ __('groups.format.bold') }}"
                    aria-label="{{ __('groups.format.bold') }}"
                ><strong>B</strong></button>
                <button
                    type="button"
                    data-group-format="italic"
                    title="{{ __('groups.format.italic') }}"
                    aria-label="{{ __('groups.format.italic') }}"
                ><em>I</em></button>
                <button
                    type="button"
                    data-group-format="strike"
                    title="{{ __('groups.format.strike') }}"
                    aria-label="{{ __('groups.format.strike') }}"
                ><s>S</s></button>
                <button
                    type="button"
                    data-group-format="code"
                    title="{{ __('groups.format.code') }}"
                    aria-label="{{ __('groups.format.code') }}"
                >&lt;/&gt;</button>
                <button
                    type="button"
                    data-group-format="list"
                    title="{{ __('groups.format.list') }}"
                    aria-label="{{ __('groups.format.list') }}"
                >{{ __('groups.format.list_button') }}</button>
            </div>
            <label class="field">
                <span>{{ __('groups.send.message') }} <small>{{ __('groups.send.optional_image') }}</small></span>
                <textarea
                    name="message"
                    maxlength="4000"
                    placeholder="{{ __('groups.send.placeholder') }}"
                    data-group-message-text
                ></textarea>
                <small><span data-group-message-count>0</span> / 4.000</small>
            </label>
            <section class="group-upload"><input
                id="group-message-image"
                type="file"
                name="message_image"
                accept="image/jpeg,image/png,image/webp"
                data-group-message-image
            ><label for="group-message-image">
                    <span>↑</span>
                    <div><strong data-group-message-image-title>{{ __('groups.media.add') }}</strong><small data-group-message-image-name>{{ __('groups.media.hint') }}</small></div>
                    <b>{{ __('groups.media.choose') }}</b>
                </label></section>
            <input type="hidden" name="group_id" data-group-message-id>
            <input type="hidden" name="action" value="send">
            <input type="hidden" name="operation_id" value="{{ bin2hex(random_bytes(16)) }}">
            @csrf
            <div class="dialog-actions">
                <button class="confirm-cancel" type="button" data-group-dialog-close>{{ __('common.cancel') }}</button>
                <button class="client-add-button" type="submit">{{ __('groups.send.now') }}</button>
            </div>
        </form>
        <x-whatsapp-preview :config="[
            'prefix' => 'group-message-phone',
            'label' => __('groups.preview.label'),
            'day' => __('groups.preview.today'),
            'footer' => __('groups.send.message'),
            'title' => __('groups.type.group'),
            'subtitle' => __('groups.preview.online'),
            'placeholder' => __('groups.preview.placeholder'),
            'chatAttributes' => ['data-group-preview-chat' => true],
            'mediaAttributes' => ['data-group-preview-image' => true],
            'textAttributes' => ['data-group-preview-text' => true],
            'timeAttributes' => ['data-group-preview-time' => true],
        ]" />
    </section>
</dialog>

<dialog class="confirm-dialog" id="group-remove-dialog">
    <form method="post" action="{{ route('groups.update') }}">
        <p class="dashboard-kicker" data-group-remove-kicker>{{ __('groups.remove.kicker_group') }}</p>
        <h2 data-group-remove-title>{{ __('groups.remove.title_group') }}</h2>
        <p>{{ $removalParts[0] }}<strong data-group-remove-name></strong>{{ $removalParts[1] }}<strong data-group-remove-number></strong>{{ $removalParts[2] }}<span data-group-remove-copy>{{ __('groups.remove.copy_group') }}</span>{{ $removalParts[3] }}</p>
        <div class="group-remove-campaign" data-group-remove-campaign-wrap hidden>
            <strong>{{ __('groups.remove.campaign_warning') }}</strong>
            <span>{{ $campaignWarningBefore }}<b data-group-remove-campaign></b>{{ $campaignWarningAfter }}</span>
        </div>
        <input type="hidden" name="group_id" data-group-remove-id>
        <input type="hidden" name="action" value="remove">
        @csrf
        <div class="confirm-actions">
            <button class="confirm-cancel" type="button" data-group-dialog-close>{{ __('common.cancel') }}</button>
            <button class="confirm-delete" type="submit">{{ __('groups.remove.confirm') }}</button>
        </div>
    </form>
</dialog>

<dialog class="image-crop-dialog group-crop-dialog" id="group-edit-crop-dialog">
    <section><button class="dialog-close" type="button" data-group-crop-cancel aria-label="{{ __('groups.crop.cancel') }}">×</button><p class="dashboard-kicker" data-group-crop-kicker>{{ __('groups.crop.kicker') }}</p>
        <h2>{{ __('groups.crop.title') }}</h2>
        <p>{{ __('groups.crop.description') }}</p>
        <div class="group-crop-stage"><canvas width="640" height="640" data-group-crop-canvas></canvas><span></span></div><label><span>{{ __('groups.crop.zoom') }}</span><input type="range" min="100" max="300" value="100" step="1" data-group-crop-zoom></label><div class="dialog-actions">
            <button class="confirm-cancel" type="button" data-group-crop-cancel>{{ __('common.cancel') }}</button>
            <button class="client-add-button" type="button" data-group-crop-apply>{{ __('groups.crop.use') }}</button>
        </div>
    </section>
</dialog>

    @push('scripts')
        <script src="{{ \App\Support\AssetVersion::scriptUrl('groups.js') }}" defer></script>
    @endpush
</x-layouts.dashboard>
