{{-- Indicador de status: idle, processing, success, warning, error ou offline, com o texto do estado. --}}
@props(['state' => 'idle', 'label' => ''])
<span {{ $attributes->class(['gz-status']) }} data-state="{{ $state }}" role="status">{{ $label }}</span>
