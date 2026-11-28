@php
    $campaignsTranslationKeys = [
        'campaigns.sender.empty', 'campaigns.sender.placeholder', 'campaigns.structure.community_help',
        'campaigns.structure.group_help', 'campaigns.review.origin', 'campaigns.structure.community',
        'campaigns.structure.group', 'campaigns.review.access_open', 'campaigns.review.access_admins',
        'campaigns.review.messages_admins', 'campaigns.review.messages_open', 'campaigns.review.group',
        'campaigns.loading.creating', 'campaigns.image.selected', 'campaigns.image.file_size', 'campaigns.image.types',
        'campaigns.image.add_campaign', 'campaigns.image.add_group', 'campaigns.image.new_selected',
        'campaigns.image.replace', 'campaigns.image.add', 'campaigns.image.replace_help', 'campaigns.image.add_help',
        'campaigns.loading.saving', 'campaigns.delete.fallback_name', 'campaigns.link.copied',
    ];
    $listUrl = static function (array $overrides) use ($filters): string {
        $query = array_merge([
            'q' => $filters['search'],
            'status' => $filters['status'],
            'structure' => $filters['structure'],
            'sort' => $filters['sort'] === 'recent' ? null : $filters['sort'],
            'page' => $filters['page'] === 1 ? null : $filters['page'],
        ], $overrides);

        return route('campaigns.index', array_filter($query, static fn (mixed $value): bool => $value !== null && $value !== ''));
    };
    $campaignUrl = static fn (int $campaignId): string => route('campaigns.show', ['campaign' => $campaignId]);
    $pageLinks = array_unique(array_filter(
        [1, 2, $filters['page'] - 1, $filters['page'], $filters['page'] + 1, $totalPages - 1, $totalPages],
        static fn (int $page): bool => $page >= 1 && $page <= $totalPages,
    ));
    sort($pageLinks);
    $hasActiveFilters = $filters['search'] !== '' || $filters['status'] !== null || $filters['structure'] !== null || $filters['sort'] !== 'recent';
    $statusLabels = [
        'draft' => __('campaigns.status.draft'), 'creating' => __('campaigns.status.creating'),
        'active' => __('campaigns.status.active'), 'scheduled' => __('campaigns.status.scheduled'),
        'running' => __('campaigns.status.running'), 'paused' => __('campaigns.status.paused'),
        'completed' => __('campaigns.status.completed'), 'failed' => __('campaigns.status.failed'),
    ];
    [$headerBefore, $headerAfter] = array_pad(explode(':client', __('campaigns.header.description'), 2), 2, '');
    [$originBefore, $originAfter] = array_pad(explode(':client', __('campaigns.create.origin'), 2), 2, '');
    $campaignTotal = (int) $counts['total'];
    $successMessage = session('success');
    $localDate = static fn (string $utc): \Illuminate\Support\Carbon => \Illuminate\Support\Carbon::parse($utc, 'UTC')->setTimezone('America/Sao_Paulo');
@endphp
<x-layouts.dashboard :page-title="__('campaigns.title')" active-page="Campanhas" :page-styles="['components/campaign-management.css', 'pages/campaigns.css']" :page-translation-keys="$campaignsTranslationKeys">
<main class="campaigns-main">
    <header class="campaigns-header">
        <div><h1>{{ __('campaigns.header.heading') }}</h1><p>{{ $headerBefore }}<strong>{{ $activeClient['name'] }}</strong>{{ $headerAfter }}</p></div>
        <div class="campaign-plan-card"><span>{{ __('installation.access') }}</span><strong>{{ trans_choice('campaigns.header.count', $campaignTotal) }}</strong></div>
    </header>

    @if (is_string($successMessage) && $successMessage !== '')<x-alert type="success">{{ $successMessage }}</x-alert>@endif
    @foreach ($errors->get('action') as $error)<x-alert type="error">{{ $error }}</x-alert>@endforeach

    <section class="campaign-toolbar" aria-label="{{ __('campaigns.toolbar.label') }}">
        <div><h2>{{ __('campaigns.toolbar.title') }}</h2><p>{{ __('campaigns.toolbar.description') }}</p></div>
        @if ($canCreate)
            <button class="client-add-button campaign-create-button" type="button" data-campaign-modal-open>{{ __('campaigns.actions.create') }} <span aria-hidden="true">+</span></button>
        @else
            <a class="client-add-button campaign-create-button" href="{{ route('numbers.index') }}">{{ __('campaigns.actions.connect') }}</a>
        @endif
    </section>

    @if ($campaignTotal > 0)
    <form class="campaign-filter-form" method="get" role="search" aria-label="{{ __('campaigns.filters.label') }}">
        <div class="campaign-search-field floating-field" data-floating-field data-filled="{{ $filters['search'] !== '' ? 'true' : 'false' }}">
            <input id="campaign-filter-search" class="floating-field__input" type="search" name="q" value="{{ $filters['search'] }}" maxlength="120" placeholder=" " aria-label="{{ __('campaigns.filters.search') }}" autocomplete="off" data-floating-field-input>
            <label class="floating-field__label" for="campaign-filter-search">
                <x-lucide-search class="floating-field__icon" aria-hidden="true" />
                <span>{{ __('campaigns.filters.search') }}</span>
            </label>
        </div>
        <label class="campaign-filter-select"><span>{{ __('campaigns.filters.sort') }}</span><select name="sort">
            @foreach (['recent' => 'campaigns.filters.recent', 'oldest' => 'campaigns.filters.oldest', 'alphabetical' => 'campaigns.filters.alphabetical', 'alphabetical_desc' => 'campaigns.filters.alphabetical_desc'] as $value => $label)
                <option value="{{ $value }}" @selected($filters['sort'] === $value)>{{ __($label) }}</option>
            @endforeach
        </select></label>
        <label class="campaign-filter-select"><span>{{ __('campaigns.filters.status') }}</span><select name="status">
            <option value="">{{ __('campaigns.filters.all_status') }}</option>
            @foreach (['draft' => 'campaigns.status.draft', 'creating' => 'campaigns.status.creating', 'scheduled' => 'campaigns.filters.scheduled', 'active' => 'campaigns.filters.active', 'failed' => 'campaigns.status.failed'] as $value => $label)
                <option value="{{ $value }}" @selected($filters['status'] === $value)>{{ __($label) }}</option>
            @endforeach
        </select></label>
        <label class="campaign-filter-select"><span>{{ __('campaigns.filters.structure') }}</span><select name="structure">
            <option value="">{{ __('campaigns.filters.all_types') }}</option>
            <option value="group" @selected($filters['structure'] === 'group')>{{ __('campaigns.structure.group') }}</option>
            <option value="community" @selected($filters['structure'] === 'community')>{{ __('campaigns.structure.community') }}</option>
        </select></label>
        <div class="campaign-filter-actions"><button data-busy-label="{{ __('common.feedback.actions.filtering') }}" class="profile-number-button" type="submit">{{ __('campaigns.actions.filter') }}</button>@if ($hasActiveFilters)<a href="{{ route('campaigns.index') }}">{{ __('campaigns.actions.clear') }}</a>@endif</div>
    </form>
    <p class="campaign-results-summary">{{ trans_choice('campaigns.results', $total, ['shown' => count($campaigns), 'page' => $filters['page'], 'pages' => $totalPages]) }}</p>
    @endif

    @if ($campaignTotal === 0)
        <section class="campaign-empty"><h2>{{ __('campaigns.empty.title') }}</h2><p>{{ $connectedAccounts === [] ? __('campaigns.empty.connect') : __('campaigns.empty.ready') }}</p>@if ($canCreate)<button class="client-add-button" type="button" data-campaign-modal-open>{{ __('campaigns.actions.create') }} <span aria-hidden="true">+</span></button>@endif</section>
    @elseif ($campaigns === [])
        <section class="campaign-empty campaign-filter-empty"><h2>{{ __('campaigns.empty.filtered_title') }}</h2><p>{{ __('campaigns.empty.filtered_description') }}</p><a class="profile-number-button" href="{{ route('campaigns.index') }}">{{ __('campaigns.actions.clear_filters') }}</a></section>
    @else
        <section class="campaign-grid" aria-label="{{ __('campaigns.card.list_label') }}">
            @foreach ($campaigns as $campaign)
                @php
                    $campaignId = (int) $campaign['id'];
                    $communityCount = (int) ($campaign['campaign_community_count'] ?? 0);
                    $memberCount = (int) ($campaign['campaign_member_count'] ?? 0);
                    $departureCount = (int) ($campaign['campaign_departure_count'] ?? 0);
                    $scheduleCount = (int) ($campaign['campaign_schedule_count'] ?? 0);
                    $evasionBase = $memberCount + $departureCount;
                    $evasionRate = $evasionBase > 0 ? ($departureCount / $evasionBase) * 100 : 0.0;
                    $hasImage = is_string($campaign['campaign_image_path'] ?? null) && $campaign['campaign_image_path'] !== '';
                    $createdAt = $localDate((string) $campaign['created_at']);
                @endphp
                <article class="campaign-card">
                    <header>
                        <div class="campaign-card-meta">
                            <span class="campaign-status is-{{ $campaign['status'] }}"><i aria-hidden="true"></i>{{ $statusLabels[(string) $campaign['status']] ?? __('campaigns.status.undefined') }}</span>
                            <time datetime="{{ $createdAt->format(DATE_ATOM) }}">{{ \App\Support\LocaleFormat::date($createdAt) }}</time>
                        </div>
                        <div
                            class="campaign-card-menu"
                            data-card-action-menu
                            data-menu-label="{{ __('campaigns.card.actions_open') }}"
                            data-configure-label="{{ __('common.edit') }}"
                            data-remove-label="{{ __('common.delete') }}"
                        >
                            <button
                                type="button"
                                data-edit-campaign-open
                                data-campaign-id="{{ $campaignId }}"
                                data-campaign-name="{{ $campaign['name'] }}"
                                data-campaign-has-image="{{ $hasImage ? 'true' : 'false' }}"
                                data-menu-action-label="{{ __('common.edit') }}"
                                aria-label="{{ __('common.edit') }} {{ $campaign['name'] }}"
                            ><x-lucide-pencil aria-hidden="true" /></button>
                            <button
                                class="is-danger"
                                type="button"
                                data-delete-campaign-open
                                data-campaign-id="{{ $campaignId }}"
                                data-campaign-name="{{ $campaign['name'] }}"
                                data-menu-action-label="{{ __('common.delete') }}"
                                aria-label="{{ __('common.delete') }} {{ $campaign['name'] }}"
                            ><x-lucide-trash-2 aria-hidden="true" /></button>
                        </div>
                    </header>
                    @if ($hasImage)<img class="campaign-card-image" src="{{ route('campaigns.image', ['campaign' => $campaignId, 'v' => (string) ($campaign['updated_at'] ?? '1')]) }}" alt="{{ __('campaigns.image.alt', ['name' => (string) $campaign['name']]) }}" loading="lazy" decoding="async">@endif
                    <h2>{{ $campaign['name'] }}</h2>
                    <section class="campaign-card-metrics" aria-label="{{ __('campaigns.card.metrics_label') }}">
                        <article><span aria-hidden="true"><x-lucide-layout-grid /></span><div><strong>{{ \App\Support\LocaleFormat::number($communityCount) }}</strong><small>{{ trans_choice('campaigns.metrics.communities', $communityCount) }}</small></div></article>
                        <article><span aria-hidden="true"><x-lucide-users /></span><div><strong>{{ \App\Support\LocaleFormat::number($memberCount) }}</strong><small>{{ trans_choice('campaigns.metrics.members', $memberCount) }}</small></div></article>
                        <article><span aria-hidden="true"><x-lucide-refresh-cw-off /></span><div><strong>{{ \App\Support\LocaleFormat::percent($evasionRate, $evasionRate > 0 && $evasionRate < 1 ? 1 : 0) }}</strong><small>{{ __('campaigns.card.evasion') }}</small></div></article>
                        <article><span aria-hidden="true"><x-lucide-calendar /></span><div><strong>{{ \App\Support\LocaleFormat::number($scheduleCount) }}</strong><small>{{ trans_choice('campaigns.metrics.schedules', $scheduleCount) }}</small></div></article>
                    </section>
                    <footer>
                        <a class="profile-number-button campaign-open-button" href="{{ $campaignUrl($campaignId) }}">{{ __('campaigns.actions.open') }}</a>
                    </footer>
                </article>
            @endforeach
        </section>
        @if ($totalPages > 1)
        <nav class="campaign-pagination" aria-label="{{ __('campaigns.pagination.label') }}">
            @if ($filters['page'] > 1)<a class="campaign-page-control" href="{{ $listUrl(['page' => $filters['page'] - 1]) }}" rel="prev">{{ __('campaigns.pagination.previous') }}</a>@else<span class="campaign-page-control is-disabled">{{ __('campaigns.pagination.previous') }}</span>@endif
            <div class="campaign-page-numbers">
                @php $previousPageLink = 0; @endphp
                @foreach ($pageLinks as $pageLink)
                    @if ($previousPageLink > 0 && $pageLink > $previousPageLink + 1)<span class="campaign-page-ellipsis" aria-hidden="true">…</span>@endif
                    @if ($pageLink === $filters['page'])<span class="campaign-page-number is-current" aria-current="page">{{ $pageLink }}</span>@else<a class="campaign-page-number" href="{{ $listUrl(['page' => $pageLink]) }}">{{ $pageLink }}</a>@endif
                    @php $previousPageLink = $pageLink; @endphp
                @endforeach
            </div>
            @if ($filters['page'] < $totalPages)<a class="campaign-page-control" href="{{ $listUrl(['page' => $filters['page'] + 1]) }}" rel="next">{{ __('campaigns.pagination.next') }}</a>@else<span class="campaign-page-control is-disabled">{{ __('campaigns.pagination.next') }}</span>@endif
        </nav>
        @endif
    @endif
</main>

@if ($connectedAccounts !== [])
<dialog class="client-dialog campaign-dialog" data-campaign-dialog aria-labelledby="campaign-dialog-title">
    <form method="post" action="{{ route('campaigns.update') }}" enctype="multipart/form-data" data-campaign-form>
        @csrf
        <button class="dialog-close" type="button" data-campaign-modal-close aria-label="{{ __('common.close') }}">×</button>
        <section data-campaign-step="account">
            <p class="dashboard-kicker">{{ __('campaigns.create.step_one') }}</p><h2 id="campaign-dialog-title">{{ __('campaigns.create.choose_sender') }}</h2><p>{{ $originBefore }}<strong>{{ $activeClient['name'] }}</strong>{{ $originAfter }}</p>
            <label class="field"><span>{{ __('campaigns.sender.label') }}</span><select name="whatsapp_account_id" required data-campaign-account><option value="">{{ __('campaigns.sender.placeholder') }}</option>@foreach ($connectedAccounts as $account)<option value="{{ (int) $account['id'] }}">{{ ($account['display_name'] ?? '') !== '' ? $account['display_name'] : $account['phone_number'] }}</option>@endforeach</select><small data-campaign-account-help>{{ __('campaigns.sender.help', ['client' => $activeClient['name']]) }}</small></label>
            <div class="dialog-actions"><button class="confirm-cancel" type="button" data-campaign-modal-close>{{ __('common.cancel') }}</button><button class="client-add-button" type="button" data-campaign-next>{{ __('common.continue') }}</button></div>
        </section>
        <section data-campaign-step="content" hidden>
            <p class="dashboard-kicker">{{ __('campaigns.create.step_two') }}</p><h2>{{ __('campaigns.create.title') }}</h2><p>{{ __('campaigns.create.description') }}</p>
            <label class="field"><span>{{ __('campaigns.name.label') }}</span><input type="text" name="name" required minlength="2" maxlength="120" autocomplete="off" placeholder="{{ __('campaigns.name.placeholder') }}" data-campaign-name><small>{{ __('campaigns.name.create_help') }}</small></label>
            <section class="profile-photo-field campaign-photo-field" aria-labelledby="campaign-image-label"><div><strong id="campaign-image-label">{{ __('campaigns.image.label') }} <em>{{ __('campaigns.image.optional') }}</em></strong><small>{{ __('campaigns.image.create_help') }}</small></div><input id="campaign-image-input" class="profile-picture-input" type="file" name="campaign_image" accept="image/jpeg,image/png,image/webp" data-campaign-image-input><label class="profile-upload-dropzone" for="campaign-image-input" data-campaign-image-dropzone><span class="profile-upload-icon" aria-hidden="true">↑</span><span class="profile-upload-copy"><strong data-campaign-image-title>{{ __('campaigns.image.add_campaign') }}</strong><small data-campaign-image-name>{{ __('campaigns.image.types') }}</small></span><span class="profile-upload-action">{{ __('campaigns.actions.choose') }}</span></label></section>
            <input type="hidden" name="action" value="create_campaign">
            <div class="dialog-actions"><button class="confirm-cancel" type="button" data-campaign-previous>{{ __('common.back') }}</button><button data-busy-label="{{ __('common.feedback.actions.creating_campaign') }}" class="client-add-button" type="submit">{{ __('campaigns.actions.create') }}</button></div>
        </section>
    </form>
</dialog>
@endif
<dialog class="client-dialog campaign-dialog campaign-edit-dialog" data-edit-campaign-dialog aria-labelledby="edit-campaign-dialog-title">
    <form method="post" action="{{ route('campaigns.update') }}" enctype="multipart/form-data" data-edit-campaign-form>
        @csrf
        <button class="dialog-close" type="button" data-edit-campaign-close aria-label="{{ __('common.close') }}">×</button>
        <h2 id="edit-campaign-dialog-title">{{ __('campaigns.edit.kicker') }}</h2>
        <p>{{ __('campaigns.edit.description') }}</p>

        <label class="field"><span>{{ __('campaigns.name.label') }}</span><input type="text" name="name" required minlength="2" maxlength="120" autocomplete="off" data-edit-campaign-name><small>{{ __('campaigns.name.edit_help') }}</small></label>

        <section class="profile-photo-field campaign-photo-field" aria-labelledby="edit-campaign-image-label">
            <div><strong id="edit-campaign-image-label">{{ __('campaigns.image.label') }} <em>{{ __('campaigns.image.optional') }}</em></strong><small data-edit-campaign-image-help>{{ __('campaigns.image.replace_help') }}</small></div>
            <input id="edit-campaign-image-input" class="profile-picture-input" type="file" name="campaign_image" accept="image/jpeg,image/png,image/webp" data-edit-campaign-image-input>
            <label class="profile-upload-dropzone" for="edit-campaign-image-input" data-edit-campaign-image-dropzone><span class="profile-upload-icon" aria-hidden="true">↑</span><span class="profile-upload-copy"><strong data-edit-campaign-image-title>{{ __('campaigns.image.replace') }}</strong><small data-edit-campaign-image-name>{{ __('campaigns.image.types') }}</small></span><span class="profile-upload-action">{{ __('campaigns.actions.choose') }}</span></label>
            <label class="campaign-edit-remove-image" data-edit-campaign-remove-wrap hidden><input type="checkbox" name="remove_campaign_image" value="1" data-edit-campaign-remove><span><strong>{{ __('campaigns.image.remove') }}</strong><small>{{ __('campaigns.image.remove_help') }}</small></span></label>
        </section>

        <input type="hidden" name="action" value="edit_campaign">
        <input type="hidden" name="campaign_id" data-edit-campaign-id>
        <div class="dialog-actions"><button class="confirm-cancel" type="button" data-edit-campaign-close>{{ __('common.cancel') }}</button><button data-busy-label="{{ __('common.feedback.actions.saving') }}" class="client-add-button" type="submit" data-edit-campaign-submit>{{ __('common.save_changes') }}</button></div>
    </form>
</dialog>
<dialog class="confirm-dialog" data-delete-campaign-dialog aria-labelledby="delete-campaign-title"><form method="post" action="{{ route('campaigns.update') }}">@csrf<h2 id="delete-campaign-title">{{ __('campaigns.delete.title') }}</h2><p>{{ __('campaigns.delete.description') }}</p><input type="hidden" name="action" value="delete_campaign"><input type="hidden" name="campaign_id" data-delete-campaign-id><div class="confirm-actions"><button type="button" class="confirm-cancel" data-delete-campaign-close>{{ __('common.cancel') }}</button><button data-busy-label="{{ __('common.feedback.actions.deleting') }}" type="submit" class="confirm-delete">{{ __('campaigns.delete.confirm') }}</button></div></form></dialog>
@push('scripts')
    <script src="{{ \App\Support\AssetVersion::scriptUrl('campaigns.js') }}" defer></script>
@endpush
</x-layouts.dashboard>
