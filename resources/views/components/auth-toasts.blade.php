@php
    $authToasts = array_values(array_filter([
        ['type' => 'success', 'message' => session('success'), 'duration' => 4000, 'role' => 'status', 'live' => 'polite', 'icon' => '✓'],
        ['type' => 'error', 'message' => session('error'), 'duration' => 0, 'role' => 'alert', 'live' => 'assertive', 'icon' => '!'],
        ['type' => 'info', 'message' => session('info'), 'duration' => 4000, 'role' => 'status', 'live' => 'polite', 'icon' => 'i'],
        ['type' => 'warning', 'message' => session('warning'), 'duration' => 6000, 'role' => 'status', 'live' => 'polite', 'icon' => '!'],
    ], static fn (array $toast): bool => is_string($toast['message']) && $toast['message'] !== ''));
@endphp
@if ($authToasts !== [])
    <div class="grupizo-toast-container" aria-label="{{ __('common.notifications') }}">
        @foreach ($authToasts as $toast)
            <div class="grupizo-toast is-{{ $toast['type'] }}" role="{{ $toast['role'] }}" aria-live="{{ $toast['live'] }}" aria-atomic="true" data-auth-toast data-toast-duration="{{ (int) $toast['duration'] }}">
                <span class="grupizo-toast-icon" aria-hidden="true">{{ $toast['icon'] }}</span>
                <span class="grupizo-toast-message">{{ $toast['message'] }}</span>
                <button class="grupizo-toast-close" type="button" data-toast-close aria-label="{{ __('common.close') }}">×</button>
            </div>
        @endforeach
    </div>
@endif
