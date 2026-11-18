@props(['keys' => []])
@php
    /** @var list<string> $keys */
    $messages = app(\App\Domain\I18n\ClientTranslations::class)->messages($keys);
    $nonce = isset($cspNonce) && is_string($cspNonce) ? $cspNonce : '';
@endphp
<script id="grupizo-translations" type="application/json" nonce="{{ $nonce }}">{!! json_encode($messages, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) !!}</script>
<script src="{{ \App\Support\AssetVersion::scriptUrl('i18n.js') }}" defer></script>
