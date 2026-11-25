@if (!empty($numberProgressId))
<aside class="campaign-number-progress-notice" data-number-progress-notice data-operation-id="{{ $numberProgressId }}"><span data-number-progress-summary>{{ __('campaigns.number_distribution.progress_title') }}</span><button type="button" class="campaign-whatsapp-add-trigger" data-number-progress-open>{{ __('campaigns.number_distribution.view_progress') }}</button></aside>
@endif
