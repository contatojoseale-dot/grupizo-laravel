@php
    $pageUrl = static function (int $target) use ($search): string {
        return route('blacklist.index', array_filter(
            ['q' => $search, 'page' => $target > 1 ? $target : null],
            static fn (mixed $value): bool => $value !== null && $value !== '',
        ));
    };
@endphp
<x-layouts.dashboard
    :page-title="__('blacklist.title')"
    active-page="Lista de Bloqueio"
    :page-styles="['pages/blacklist.css']"
    :page-translation-keys="['blacklist.remove.fallback_person']"
>
<x-auth-toasts />
<main class="blacklist-main">
    <header class="blacklist-header">
        <div>
            <p class="dashboard-kicker">{{ __('blacklist.header.kicker') }}</p>
            <h1>{{ __('blacklist.title') }}</h1>
            <p>{{ __('blacklist.header.description_before_emphasis') }} <strong>{{ __('blacklist.header.description_emphasis') }}</strong>.</p>
        </div>
        <button class="client-add-button" type="button" data-blacklist-open="blacklist-add-dialog"><span aria-hidden="true">+</span> {{ __('blacklist.header.add_person') }}</button>
    </header>
    <section class="blacklist-protection" aria-label="{{ __('blacklist.protection.label') }}">
        <div class="blacklist-protection-icon" aria-hidden="true"><svg viewBox="0 0 24 24">
                <path d="M12 3 19 6v5c0 4.6-2.7 8.1-7 10-4.3-1.9-7-5.4-7-10V6z"></path>
                <path d="m9 9 6 6M15 9l-6 6"></path>
            </svg></div>
        <div><strong>{{ __('blacklist.protection.title') }}</strong><p>{{ __('blacklist.protection.description') }}</p></div>
        <span>{{ trans_choice('blacklist.protection.count', $total, ['count' => number_format($total, 0, ',', '.')]) }}</span>
    </section>
    @foreach ($errors->get('action') as $error)<div class="alert alert-error" role="alert">{{ $error }}</div>@endforeach
    <form class="blacklist-search" method="get" action="{{ route('blacklist.index') }}" role="search">
        <label class="floating-field" data-floating-field data-filled="{{ $search !== '' ? 'true' : 'false' }}"><input
            class="floating-field__input"
            type="search"
            name="q"
            value="{{ $search }}"
            placeholder=" "
            aria-label="{{ __('blacklist.search.placeholder') }}"
            data-floating-field-input
        ><span class="floating-field__label"><svg class="floating-field__icon" viewBox="0 0 24 24" aria-hidden="true">
                    <circle cx="11" cy="11" r="7"></circle>
                    <path d="m16 16 5 5"></path>
                </svg><span>{{ __('blacklist.search.placeholder') }}</span></span></label>
        <button type="submit">{{ __('blacklist.search.action') }}</button>
        @if ($search !== '')<a href="{{ route('blacklist.index') }}">{{ __('blacklist.search.clear') }}</a>@endif
    </form>
    <section class="blacklist-card">
        @if ($entries === [])
            <div class="blacklist-empty">
                <span aria-hidden="true">✓</span>
                <h2>{{ $search === '' ? __('blacklist.empty.list_title') : __('blacklist.empty.search_title') }}</h2>
                <p>{{ $search === '' ? __('blacklist.empty.list_description') : __('blacklist.empty.search_description') }}</p>
            </div>
        @else
            <header>
                <span>{{ __('blacklist.list.person') }}</span>
                <span>{{ __('blacklist.list.reason') }}</span>
                <span>{{ __('blacklist.list.added_at') }}</span>
                <span>{{ __('blacklist.list.action') }}</span>
            </header>
            <ol>
            @foreach ($entries as $entry)
                @php
                    $displayName = is_string($entry['name'] ?? null) && $entry['name'] !== '' ? (string) $entry['name'] : __('blacklist.list.unnamed');
                    $hasReason = is_string($entry['reason'] ?? null) && $entry['reason'] !== '';
                @endphp
                <li>
                    <div class="blacklist-person">
                        <span>{{ mb_strtoupper(mb_substr($displayName, 0, 1)) }}</span>
                        <div><strong>{{ $displayName }}</strong><small>{{ $entry['phone'] }}</small></div>
                    </div>
                    @if ($hasReason)<p>{{ (string) $entry['reason'] }}</p>@else<p class="is-empty">{{ __('blacklist.list.no_reason') }}</p>@endif
                    <time datetime="{{ $entry['created_at'] }}">{{ (new DateTimeImmutable((string) $entry['created_at']))->format('d/m/Y · H:i') }}</time>
                    <button
                        class="blacklist-remove"
                        type="button"
                        data-blacklist-remove
                        data-entry-id="{{ (int) $entry['id'] }}"
                        data-entry-name="{{ $displayName }}"
                    >{{ __('blacklist.list.remove') }}</button>
                </li>
            @endforeach
            </ol>
        @endif
    </section>
    @if ($totalPages > 1)<nav class="contacts-pagination" aria-label="{{ __('blacklist.pagination.label') }}">
        @if ($page > 1)
        <a href="{{ $pageUrl($page - 1) }}">{{ __('blacklist.pagination.previous') }}</a>
        @else
        <span>{{ __('blacklist.pagination.previous') }}</span>
        @endif
        <strong>{{ __('blacklist.pagination.page_of', ['page' => $page, 'total' => $totalPages]) }}</strong>
        @if ($page < $totalPages)
        <a href="{{ $pageUrl($page + 1) }}">{{ __('blacklist.pagination.next') }}</a>
        @else
        <span>{{ __('blacklist.pagination.next') }}</span>
        @endif
    </nav>@endif
</main>

<dialog class="client-dialog blacklist-dialog" id="blacklist-add-dialog">
    <form method="post" action="{{ route('blacklist.update') }}">
        <button class="dialog-close" type="button" data-blacklist-close aria-label="{{ __('common.close') }}">×</button>
        <p class="dashboard-kicker">{{ __('blacklist.add.kicker') }}</p>
        <h2>{{ __('blacklist.add.heading') }}</h2>
        <p>{{ __('blacklist.add.description') }}</p>
        <label class="field">
            <span>{{ __('blacklist.add.phone') }}</span>
            <input type="tel" name="phone" maxlength="30" placeholder="{{ __('blacklist.add.phone_example') }}" required>
        </label>
        <label class="field">
            <span>{{ __('blacklist.add.name') }} <small>{{ mb_strtolower(__('common.optional')) }}</small></span>
            <input type="text" name="name" maxlength="120" placeholder="{{ __('blacklist.add.name_hint') }}">
        </label>
        <label class="field">
            <span>{{ __('blacklist.add.reason') }} <small>{{ mb_strtolower(__('common.optional')) }}</small></span>
            <textarea name="reason" maxlength="240" placeholder="{{ __('blacklist.add.reason_example') }}"></textarea>
        </label>
        <input type="hidden" name="action" value="add">
        @csrf
        <div class="blacklist-global-note">
            <strong>{{ __('blacklist.add.global_title') }}</strong>
            <span>{{ __('blacklist.add.global_description') }}</span>
        </div>
        <div class="dialog-actions">
            <button class="confirm-cancel" type="button" data-blacklist-close>{{ __('common.cancel') }}</button>
            <button class="client-add-button" type="submit">{{ __('blacklist.add.button') }}</button>
        </div>
    </form>
</dialog>
<dialog class="confirm-dialog" id="blacklist-remove-dialog">
    <form method="post" action="{{ route('blacklist.update') }}">
        <p class="dashboard-kicker">{{ __('blacklist.remove.kicker') }}</p>
        <h2>{{ __('blacklist.remove.heading') }}</h2>
        <p><strong data-blacklist-remove-name></strong> {{ __('blacklist.remove.description_after_name') }}</p>
        <input type="hidden" name="entry_id" value="" data-blacklist-remove-id>
        <input type="hidden" name="action" value="remove">
        @csrf
        <div class="confirm-actions">
            <button class="confirm-cancel" type="button" data-blacklist-close>{{ __('common.cancel') }}</button>
            <button class="confirm-delete" type="submit">{{ __('blacklist.remove.kicker') }}</button>
        </div>
    </form>
</dialog>

    @push('scripts')
        <script src="{{ \App\Support\AssetVersion::scriptUrl('blacklist.js') }}" defer></script>
    @endpush
</x-layouts.dashboard>
