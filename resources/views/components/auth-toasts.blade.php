@php
    $authToasts = array_values(array_filter([
        ['type' => 'success', 'message' => session('success'), 'duration' => 5000, 'role' => 'status', 'live' => 'polite', 'icon' => 'circle-check'],
        ['type' => 'error', 'message' => session('error'), 'duration' => 5000, 'role' => 'alert', 'live' => 'assertive', 'icon' => 'circle-x'],
        ['type' => 'info', 'message' => session('info'), 'duration' => 5000, 'role' => 'status', 'live' => 'polite', 'icon' => 'info'],
        ['type' => 'warning', 'message' => session('warning'), 'duration' => 5000, 'role' => 'status', 'live' => 'polite', 'icon' => 'triangle-alert'],
    ], static fn (array $toast): bool => is_string($toast['message']) && $toast['message'] !== ''));
@endphp
@if ($authToasts !== [])
    <div class="grupizo-toast-container" aria-label="{{ __('common.notifications') }}">
        @foreach ($authToasts as $toast)
            <div class="grupizo-toast is-{{ $toast['type'] }}" role="{{ $toast['role'] }}" aria-live="{{ $toast['live'] }}" aria-atomic="true" data-auth-toast data-toast-type="{{ $toast['type'] }}" data-toast-duration="{{ (int) $toast['duration'] }}">
                <span class="grupizo-toast-icon" aria-hidden="true"><x-dynamic-component :component="'lucide-' . $toast['icon']" /></span>
                <span class="grupizo-toast-message">{{ $toast['message'] }}</span>
                <button class="grupizo-toast-close" type="button" data-toast-close aria-label="{{ __('common.close') }}">×</button>
            </div>
        @endforeach
    </div>
@endif
