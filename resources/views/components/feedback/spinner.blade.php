{{-- Spinner indeterminado na cor do texto. Com "label" vira um status anunciado; sem ele é decorativo. --}}
@props(['size' => 'md', 'label' => null])
<span
    {{ $attributes->class(['gz-spinner', 'gz-spinner--sm' => $size === 'sm', 'gz-spinner--lg' => $size === 'lg']) }}
    @if (is_string($label) && $label !== '') role="status" aria-label="{{ $label }}" @else aria-hidden="true" @endif
></span>
