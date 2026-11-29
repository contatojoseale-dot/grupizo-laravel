<form class="overview-filters" method="get" action="{{ route('dashboard') }}" data-overview-filters>
    <label>
        <span>{{ __('dashboard.operational.filters.campaign') }}</span>
        <select name="campaign" data-overview-campaign>
            @foreach ($campaigns as $campaign)
                <option value="{{ $campaign['id'] }}" @selected($campaign['id'] === $selected['id'])>{{ $campaign['name'] }}</option>
            @endforeach
        </select>
    </label>
    <label>
        <span>{{ __('dashboard.operational.filters.period') }}</span>
        <select name="period" data-overview-period>
            @foreach (['7', '30', '90', 'custom'] as $choice)
                <option value="{{ $choice }}" @selected($period->choice === $choice)>{{ __('dashboard.operational.filters.' . ($choice === 'custom' ? 'custom' : 'days' . $choice)) }}</option>
            @endforeach
        </select>
    </label>
    <div class="overview-custom-dates" data-overview-custom>
        <label>
            <span>{{ __('dashboard.operational.filters.from') }}</span>
            <input type="date" name="from" value="{{ $period->start->format('Y-m-d') }}" max="{{ $period->today->format('Y-m-d') }}">
        </label>
        <label>
            <span>{{ __('dashboard.operational.filters.to') }}</span>
            <input type="date" name="to" value="{{ $period->end->format('Y-m-d') }}" max="{{ $period->today->format('Y-m-d') }}">
        </label>
    </div>
    <button type="submit" class="overview-apply" data-busy-label="{{ __('common.feedback.actions.filtering') }}">{{ __('dashboard.operational.filters.apply') }}</button>
</form>
