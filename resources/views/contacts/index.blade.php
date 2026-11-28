@php
    $contactsTranslationKeys = [
        'contacts.broadcast.recipients.one',
        'contacts.broadcast.recipients.other',
        'contacts.bulk.add_tag',
        'contacts.bulk.apply_tag',
        'contacts.bulk.remove_tag',
        'contacts.bulk.selected.one',
        'contacts.bulk.selected.other',
        'contacts.detail.campaigns',
        'contacts.detail.communities',
        'contacts.detail.delete_contact',
        'contacts.detail.loading',
        'contacts.detail.no_campaign',
        'contacts.detail.no_community',
        'contacts.detail.saved_at',
        'contacts.detail.saved_contact',
        'contacts.detail.unidentified',
        'contacts.errors.load_contact',
        'contacts.errors.select_tag',
        'contacts.list.no_tags',
        'contacts.list.tags',
        'contacts.list.unnamed',
        'contacts.name.edit',
    ];
    $pageUrl = static function (int $page) use ($filters): string {
        $query = array_filter([
            'q' => $filters['search'],
            'campaign' => $filters['campaign_id'],
            'community' => $filters['community_id'],
            'tag' => $filters['tag_id'],
            'date' => $filters['date'],
            'page' => $page > 1 ? $page : null,
        ], static fn (mixed $value): bool => $value !== null && $value !== '');

        return route('contacts.index', $query);
    };
    $successMessage = session('success');
@endphp
<x-layouts.dashboard
    :page-title="__('contacts.title')"
    active-page="Contatos"
    :page-styles="['pages/contacts.css']"
    :page-translation-keys="$contactsTranslationKeys"
>
<main class="contacts-main">
    <header class="contacts-header">
        <div>
            <h1>{{ __('contacts.title') }}</h1>
            <p>{{ __('contacts.header.description_before_client') }} <strong>{{ $activeClient['name'] }}</strong>.</p>
        </div>
        <div class="contacts-total">
            <strong>{{ \App\Support\LocaleFormat::number($totalContacts) }}</strong>
            <span>{{ trans_choice('contacts.header.unique', $totalContacts) }}</span>
        </div>
    </header>
    @if (is_string($successMessage) && $successMessage !== '')<x-alert type="success">{{ $successMessage }}</x-alert>@endif
    @foreach ($errors->get('action') as $error)<x-alert type="error">{{ $error }}</x-alert>@endforeach
    <section class="contacts-toolbar">
        <form method="get" action="{{ route('contacts.index') }}" role="search">
            <label
                class="contacts-search floating-field"
                data-floating-field
                data-filled="{{ $filters['search'] !== '' ? 'true' : 'false' }}"
            ><input
                class="floating-field__input"
                type="search"
                name="q"
                value="{{ $filters['search'] }}"
                placeholder=" "
                aria-label="{{ __('contacts.filters.search') }}"
                data-floating-field-input
            ><span class="floating-field__label"><x-lucide-search class="floating-field__icon" aria-hidden="true" /><span>{{ __('contacts.filters.search') }}</span></span></label>
            <select name="campaign" aria-label="{{ __('contacts.filters.campaign') }}">
                <option value="">{{ __('contacts.filters.all_campaigns') }}</option>
                @foreach ($filterOptions['campaigns'] as $option)
                @if ($option['id'] !== null)
                <option value="{{ (int) $option['id'] }}"@selected((int) $filters['campaign_id'] === (int) $option['id'])>{{ $option['name'] }}</option>
                @endif @endforeach
            </select>
            <select name="community" aria-label="{{ __('contacts.filters.community') }}">
                <option value="">{{ __('contacts.filters.all_communities') }}</option>
                @foreach ($filterOptions['communities'] as $option)
                @if ($option['id'] !== null)
                <option value="{{ (int) $option['id'] }}"@selected((int) $filters['community_id'] === (int) $option['id'])>{{ $option['name'] }}</option>
                @endif @endforeach
            </select>
            <select name="tag" aria-label="{{ __('contacts.filters.tag') }}">
                <option value="">{{ __('contacts.filters.all_tags') }}</option>
                @foreach ($filterOptions['tags'] as $option)
                <option value="{{ (int) $option['id'] }}"@selected((int) $filters['tag_id'] === (int) $option['id'])>{{ $option['name'] }}</option>
                @endforeach
            </select>
            <select name="date" aria-label="{{ __('contacts.filters.date') }}">
                <option value="">{{ __('contacts.filters.any_date') }}</option>
                <option value="7"@selected($filters['date'] === '7')>{{ __('contacts.filters.last_7_days') }}</option>
                <option value="30"@selected($filters['date'] === '30')>{{ __('contacts.filters.last_30_days') }}</option>
                <option value="90"@selected($filters['date'] === '90')>{{ __('contacts.filters.last_90_days') }}</option>
            </select>
            <button data-busy-label="{{ __('common.feedback.actions.filtering') }}" type="submit">{{ __('contacts.filters.apply') }}</button>
        </form>
        <button class="client-add-button" type="button" data-contacts-dialog-open="contact-import-dialog"><span aria-hidden="true">+</span> {{ __('contacts.import.button') }}</button>
    </section>
    <form method="post" action="{{ route('contacts.update') }}" data-contacts-bulk-form>
        <section class="contacts-bulk-bar" data-contacts-bulk-bar hidden>
            <strong><span data-contacts-selected-count>0</span> <span data-contacts-selected-label>{{ trans_choice('contacts.bulk.selected', 0) }}</span></strong>
            <div>
                <button type="button" data-contacts-dialog-open="contact-tag-dialog" data-tag-mode="add">{{ __('contacts.bulk.add_tag') }}</button>
                <button type="button" data-contacts-dialog-open="contact-tag-dialog" data-tag-mode="remove">{{ __('contacts.bulk.remove_tag') }}</button>
                <button type="button" data-contacts-dialog-open="contact-broadcast-dialog">{{ __('contacts.bulk.create_broadcast') }}</button>
                <button class="is-danger" type="button" data-contacts-dialog-open="contact-delete-dialog">{{ __('common.delete') }}</button>
            </div>
        </section>
        <section class="contacts-table" aria-label="{{ __('contacts.list.label') }}">
            <header>
                <label>
                    <input type="checkbox" data-contacts-select-all>
                    <span>{{ __('contacts.list.contact') }}</span>
                </label>
                <span>{{ __('contacts.list.campaigns') }}</span>
                <span>{{ __('contacts.list.communities') }}</span>
                <span>{{ __('contacts.list.tags') }}</span>
                <span>{{ __('contacts.list.saved_at') }}</span>
            </header>
            @if ($contacts === [])<div class="contacts-empty"><h2>{{ __('contacts.empty.title') }}</h2><p>{{ __('contacts.empty.description') }}</p></div>@else<ol>@foreach ($contacts as $contact)@php
                $tagNames = is_string($contact['tag_names'] ?? null) && $contact['tag_names'] !== '' ? explode('||', $contact['tag_names']) : [];
                $contactName = (string) ($contact['name'] ?? '');
                $savedAt = new DateTimeImmutable((string) $contact['created_at'], new DateTimeZone('UTC'));
            @endphp
            <li>
                <label class="contact-identity">
                    <input type="checkbox" name="contact_ids[]" value="{{ (int) $contact['id'] }}" data-contact-select>
                    <span class="contact-avatar">{{ mb_strtoupper(mb_substr($contactName !== '' ? $contactName : '?', 0, 1)) }}</span>
                    <button type="button" data-contact-details data-contact-id="{{ (int) $contact['id'] }}">
                        <strong>{{ $contactName !== '' ? $contactName : __('contacts.list.unnamed') }}</strong>
                        <small>{{ $contact['phone'] }}</small>
                    </button>
                </label>
                <button
                    class="contact-relation-count"
                    type="button"
                    data-contact-details
                    data-contact-id="{{ (int) $contact['id'] }}"
                >
                    <strong>{{ (int) $contact['campaign_count'] }}</strong>
                    <small>{{ trans_choice('contacts.list.campaign_count', (int) $contact['campaign_count']) }}</small>
                </button>
                <button
                    class="contact-relation-count"
                    type="button"
                    data-contact-details
                    data-contact-id="{{ (int) $contact['id'] }}"
                >
                    <strong>{{ (int) $contact['community_count'] }}</strong>
                    <small>{{ trans_choice('contacts.list.community_count', (int) $contact['community_count']) }}</small>
                </button>
                <div class="contact-tags">
                    @foreach (array_slice($tagNames, 0, 2) as $tagName)
                    <span title="{{ $tagName }}" aria-label="{{ $tagName }}" tabindex="0">{{ $tagName }}</span>
                    @endforeach @if (count($tagNames) > 2)
                    <b>+{{ count($tagNames) - 2 }}</b>
                    @elseif ($tagNames === [])
                    <em>{{ __('contacts.list.no_tags') }}</em>
                    @endif
                </div>
                <time datetime="{{ $contact['created_at'] }}">{{ \App\Support\LocaleFormat::date($savedAt, null, 'America/Sao_Paulo') }}<small>{{ \App\Support\LocaleFormat::time($savedAt, false, null, 'America/Sao_Paulo') }}</small></time>
            </li>
            @endforeach
            </ol>@endif
        </section>
        @csrf
    </form>
    @if ($totalPages > 1)<nav class="contacts-pagination" aria-label="{{ __('contacts.pagination.label') }}">
        @if ($filters['page'] > 1)
        <a href="{{ $pageUrl($filters['page'] - 1) }}">{{ __('contacts.pagination.previous') }}</a>
        @else
        <span>{{ __('contacts.pagination.previous') }}</span>
        @endif
        <strong>{{ __('contacts.pagination.page_of', ['page' => $filters['page'], 'total' => $totalPages]) }}</strong>
        @if ($filters['page'] < $totalPages)
        <a href="{{ $pageUrl($filters['page'] + 1) }}">{{ __('contacts.pagination.next') }}</a>
        @else
        <span>{{ __('contacts.pagination.next') }}</span>
        @endif
    </nav>@endif
</main>

<dialog
    class="contact-drawer"
    id="contact-detail-drawer"
    data-contact-details-url="{{ route('contacts.details') }}"
>
    <section><button class="dialog-close" type="button" data-contacts-dialog-close aria-label="{{ __('common.close') }}">×</button><div class="contact-drawer-loading" data-contact-drawer-content>{{ __('contacts.detail.loading') }}</div>
    </section>
</dialog>
<dialog class="client-dialog contact-action-dialog" id="contact-name-dialog">
    <form method="post" action="{{ route('contacts.update') }}">
        <button class="dialog-close" type="button" data-contacts-dialog-close aria-label="{{ __('common.close') }}">×</button>
        <h2>{{ __('contacts.name.edit') }}</h2>
        <p>{{ __('contacts.name.description') }}</p>
        <label class="field">
            <span>{{ __('contacts.name.label') }}</span>
            <input type="text" name="contact_name" maxlength="120" required autocomplete="off" data-contact-name-input>
        </label>
        <input type="hidden" name="contact_id" data-contact-name-id>
        <input type="hidden" name="action" value="update_contact_name">
        @csrf
        <div class="dialog-actions">
            <button class="confirm-cancel" type="button" data-contacts-dialog-close>{{ __('common.cancel') }}</button>
            <button data-busy-label="{{ __('common.feedback.actions.saving') }}" class="client-add-button" type="submit">{{ __('contacts.name.save') }}</button>
        </div>
    </form>
</dialog>
<dialog class="client-dialog contact-action-dialog" id="contact-import-dialog">
    <form method="post" action="{{ route('contacts.update') }}" enctype="multipart/form-data">
        <button class="dialog-close" type="button" data-contacts-dialog-close aria-label="{{ __('common.close') }}">×</button>
        <h2>{{ __('contacts.import.button') }}</h2>
        <p>{{ __('contacts.import.csv_before_columns') }} <strong>{{ __('contacts.import.column_name') }}</strong> {{ __('contacts.import.column_conjunction') }} <strong>{{ __('contacts.import.column_phone') }}</strong>{{ __('contacts.import.csv_after_columns') }}</p>
        <label class="contact-file-drop">
            <input type="file" name="contacts_csv" accept=".csv,text/csv" required>
            <span>↑</span>
            <strong>{{ __('contacts.import.choose_csv') }}</strong>
            <small>{{ __('contacts.import.limit') }}</small>
        </label>
        <label class="field">
            <span>{{ __('contacts.tags.optional') }}</span>
            <select name="tag_id">
                <option value="">{{ __('contacts.tags.none') }}</option>
                @foreach ($filterOptions['tags'] as $tag)
                <option value="{{ (int) $tag['id'] }}">{{ $tag['name'] }}</option>
                @endforeach
            </select>
        </label>
        <label class="field">
            <span>{{ __('contacts.tags.new') }}</span>
            <input type="text" name="new_tag_name" maxlength="60" placeholder="{{ __('contacts.tags.example') }}">
        </label>
        <input type="hidden" name="action" value="import_contacts">
        @csrf
        <div class="dialog-actions">
            <button class="confirm-cancel" type="button" data-contacts-dialog-close>{{ __('common.cancel') }}</button>
            <button data-busy-label="{{ __('common.feedback.actions.importing') }}" class="client-add-button" type="submit">{{ __('contacts.import.button') }}</button>
        </div>
    </form>
</dialog>
<dialog class="client-dialog contact-action-dialog" id="contact-tag-dialog">
    <form method="post" action="{{ route('contacts.update') }}" data-contact-bulk-action-form>
        <button class="dialog-close" type="button" data-contacts-dialog-close aria-label="{{ __('common.close') }}">×</button>
        <h2 data-contact-tag-title>{{ __('contacts.bulk.add_tag') }}</h2>
        <p>{{ __('contacts.bulk.description') }}</p>
        <label class="field">
            <span>{{ __('contacts.tags.tag') }}</span>
            <select name="tag_id" data-contact-tag-select>
                <option value="">{{ __('contacts.bulk.select_tag') }}</option>
                @foreach ($filterOptions['tags'] as $tag)
                <option value="{{ (int) $tag['id'] }}">{{ $tag['name'] }}</option>
                @endforeach
            </select>
        </label>
        <label class="field" data-contact-create-tag>
            <span>{{ __('contacts.tags.new') }}</span>
            <input type="text" name="new_tag_name" maxlength="60" data-contact-tag-new>
        </label>
        <input type="hidden" name="action" value="bulk_add_tag" data-contact-tag-action>
        @csrf
        <div data-contact-selected-inputs></div>
        <div class="dialog-actions">
            <button class="confirm-cancel" type="button" data-contacts-dialog-close>{{ __('common.cancel') }}</button>
            <button
                data-busy-label="{{ __('common.feedback.actions.applying') }}"
                data-add-busy-label="{{ __('common.feedback.actions.applying') }}"
                data-remove-busy-label="{{ __('common.feedback.actions.removing') }}"
                data-contact-tag-submit
                class="client-add-button"
                type="submit"
            >{{ __('contacts.bulk.apply_tag') }}</button>
        </div>
    </form>
</dialog>
<dialog class="client-dialog contact-action-dialog contact-broadcast-dialog" id="contact-broadcast-dialog">
    <form method="post" action="{{ route('contacts.update') }}" data-contact-bulk-action-form>
        <button class="dialog-close" type="button" data-contacts-dialog-close aria-label="{{ __('common.close') }}">×</button>
        <h2>{{ __('contacts.broadcast.heading') }}</h2>
        <p><strong data-contact-broadcast-count>0</strong> <span data-contact-broadcast-summary>{{ trans_choice('contacts.broadcast.recipients', 0) }}</span></p>
        <label class="field">
            <span>{{ __('contacts.broadcast.sender') }}</span>
            <select name="whatsapp_account_id" required>
                <option value="">{{ __('contacts.broadcast.select_number') }}</option>
                @foreach ($connectedAccounts as $account)
                <option value="{{ (int) $account['id'] }}">{{ $account['label'] }}</option>
                @endforeach
            </select>
        </label>
        <label class="field">
            <span>{{ __('contacts.broadcast.message') }}</span>
            <textarea name="message" maxlength="4000" required placeholder="{{ __('contacts.broadcast.placeholder') }}"></textarea>
        </label>
        <input type="hidden" name="action" value="contact_broadcast">
        @csrf
        <div data-contact-selected-inputs></div>
        <div class="contact-broadcast-warning">{{ __('contacts.broadcast.warning') }}</div>
        <div class="dialog-actions">
            <button class="confirm-cancel" type="button" data-contacts-dialog-close>{{ __('common.cancel') }}</button>
            <button data-busy-label="{{ __('common.feedback.actions.sending') }}" class="client-add-button" type="submit">{{ __('contacts.broadcast.send_now') }}</button>
        </div>
    </form>
</dialog>
<dialog class="confirm-dialog" id="contact-delete-dialog">
    <form method="post" action="{{ route('contacts.update') }}" data-contact-bulk-action-form>
        <h2>{{ __('contacts.delete.heading') }}</h2>
        <p>{{ __('contacts.delete.description') }}</p>
        <input type="hidden" name="action" value="bulk_delete">
        @csrf
        <div data-contact-selected-inputs></div>
        <div class="confirm-actions">
            <button class="confirm-cancel" type="button" data-contacts-dialog-close>{{ __('common.cancel') }}</button>
            <button data-busy-label="{{ __('common.feedback.actions.deleting') }}" class="confirm-delete" type="submit">{{ __('contacts.delete.button') }}</button>
        </div>
    </form>
</dialog>

    @push('scripts')
        <script src="{{ \App\Support\AssetVersion::scriptUrl('contacts.js') }}" defer></script>
    @endpush
</x-layouts.dashboard>
