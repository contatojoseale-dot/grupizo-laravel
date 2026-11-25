{{--
    Barra de progresso. "value" é a fração de 0 a 1 vinda de dados reais; null deixa a barra indeterminada, para
    quando não há como medir. Atualize pelo JavaScript com GrupizoFeedback.progress(elemento, valor). O valor inicial
    vai em data-progress porque o CSP bloqueia atributo style; feedback.js aplica ao carregar.
--}}
@props(['value' => null, 'label' => null])
@php
    $ratio = is_int($value) || is_float($value) ? max(0.0, min(1.0, (float) $value)) : null;
@endphp
<span
    {{ $attributes->class(['gz-progress', 'is-indeterminate' => $ratio === null]) }}
    role="progressbar"
    @if (is_string($label) && $label !== '') aria-label="{{ $label }}" @endif
    @if ($ratio !== null) aria-valuemin="0" aria-valuemax="100" aria-valuenow="{{ (int) round($ratio * 100) }}" data-progress="{{ $ratio }}" @endif
><span class="gz-progress__bar"></span></span>
