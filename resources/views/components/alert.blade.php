{{--
    Aviso fixo na página: sucesso, erro, pendente ou informação, com ícone Lucide (nunca um caractere como "!" ou "✓").
    Estilo em public/assets/css/components/feedback.css, carregado no login e no painel.
--}}
@props(['type' => 'error', 'persistent' => false])
@php
    $icon = match ($type) {
        'success' => 'circle-check',
        'pending' => 'loader-circle',
        'info' => 'info',
        default => 'circle-alert',
    };
@endphp
<div {{ $attributes->class(['alert', 'alert-' . $type]) }} role="{{ $type === 'error' ? 'alert' : 'status' }}" @if (!$persistent && $type !== 'pending') data-notification @endif>
    <x-dynamic-component :component="'lucide-' . $icon" class="alert-icon" aria-hidden="true" />
    <div class="alert-message">{{ $slot }}</div>
</div>
