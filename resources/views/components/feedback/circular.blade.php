{{--
    Progresso circular. "value" é a fração de 0 a 1 vinda de dados reais; null deixa o anel girando (indeterminado).
    Com "showValue" o número aparece no centro. Atualize pelo JavaScript com GrupizoFeedback.progress(elemento, valor).
--}}
@props(['value' => null, 'size' => 'md', 'label' => null, 'showValue' => false])
@php
    $ratio = is_int($value) || is_float($value) ? max(0.0, min(1.0, (float) $value)) : null;
    $percent = $ratio === null ? null : (int) round($ratio * 100);
@endphp
<span
    {{ $attributes->class(['gz-circular', 'gz-circular--sm' => $size === 'sm', 'gz-circular--lg' => $size === 'lg', 'is-indeterminate' => $ratio === null]) }}
    role="progressbar"
    @if (is_string($label) && $label !== '') aria-label="{{ $label }}" @endif
    @if ($percent !== null) aria-valuemin="0" aria-valuemax="100" aria-valuenow="{{ $percent }}" @endif
><svg viewBox="0 0 40 40" aria-hidden="true"><circle class="gz-circular__track" cx="20" cy="20" r="17" /><circle class="gz-circular__value" cx="20" cy="20" r="17" pathLength="100" stroke-dasharray="100" stroke-dashoffset="{{ $percent === null ? 72 : 100 - $percent }}" /></svg>@if ($showValue && $percent !== null)<strong aria-hidden="true">{{ $percent }}%</strong>@endif</span>
