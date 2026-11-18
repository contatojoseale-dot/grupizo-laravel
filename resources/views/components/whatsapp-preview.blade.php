{{--
    Prévia de mensagem do WhatsApp (antes includes/whatsapp-preview.php), usada nas telas de Grupos e de Campanhas.
    Uso: <x-whatsapp-preview :config="['prefix' => 'group-message-phone', 'chatAttributes' => ['data-group-preview-chat' => true], ...]" />
    Só atributos data-* são aceitos, para que a prévia não receba atributos HTML inesperados.
--}}
@props(['config'])
@php
    /** @var array<string, mixed> $config */
    $prefix = (string) ($config['prefix'] ?? '');
    if (preg_match('/^[a-z][a-z0-9-]{1,80}$/', $prefix) !== 1) {
        throw new \LogicException('O prefixo da prévia do WhatsApp é inválido.');
    }
    $dataAttributes = static function (mixed $attributes): string {
        $rendered = [];
        foreach (is_array($attributes) ? $attributes : [] as $name => $value) {
            if (!is_string($name) || preg_match('/^data-[a-z0-9-]{1,80}$/', $name) !== 1 || $value === false || $value === null) {
                continue;
            }
            $rendered[] = $value === true ? $name : $name . '="' . e((string) $value) . '"';
        }

        return $rendered === [] ? '' : ' ' . implode(' ', $rendered);
    };
    $avatarImage = trim((string) ($config['avatarImage'] ?? '/assets/brand/app-icon-256.webp'));
    $avatarClass = trim((string) ($config['avatarClass'] ?? ''));
    // Fotos só por HTTPS ou caminho interno absoluto; sem foto válida aparece a letra do avatar.
    $avatarUrl = $avatarImage === '' ? null : parse_url($avatarImage);
    $secureExternal = is_array($avatarUrl) && ($avatarUrl['scheme'] ?? '') === 'https' && filter_var($avatarImage, FILTER_VALIDATE_URL) !== false;
    $internal = preg_match('#^/(?!/)#', $avatarImage) === 1 && !str_contains($avatarImage, '\\');
    if ($avatarImage !== '' && !$secureExternal && !$internal) {
        $avatarImage = '';
    }
@endphp
<aside class="{{ $prefix }}" aria-label="{{ (string) ($config['label'] ?? __('groups.preview.label')) }}">
    <span class="{{ $prefix }}-speaker"></span>
    <div class="{{ $prefix }}-screen">
        <header>
            <span class="{{ $prefix }}-back" aria-hidden="true">‹</span>
            <span class="{{ $prefix }}-avatar{{ $avatarClass === '' ? '' : ' ' . $avatarClass }}" aria-hidden="true">@if ($avatarImage !== '')<img src="{{ $avatarImage }}" alt="">@else{{ (string) ($config['avatar'] ?? 'G') }}@endif</span>
            <div><strong>{{ (string) ($config['title'] ?? __('campaigns.detail.feedback.comunidades_grupizo')) }}</strong><small>{{ (string) ($config['subtitle'] ?? __('groups.preview.online')) }}</small></div>
            <span class="{{ $prefix }}-menu" aria-hidden="true">⋮</span>
        </header>
        <div class="{{ $prefix }}-chat"{!! $dataAttributes($config['chatAttributes'] ?? []) !!}>
            <span class="{{ $prefix }}-day">{{ (string) ($config['day'] ?? __('groups.preview.today')) }}</span>
            <article><img class="{{ $prefix }}-media" alt="" hidden{!! $dataAttributes($config['mediaAttributes'] ?? []) !!}><div class="{{ $prefix }}-voice" hidden{!! $dataAttributes($config['voiceAttributes'] ?? []) !!}><button type="button" tabindex="-1" aria-hidden="true">▶</button><i aria-hidden="true"></i><em>0:00</em><span aria-hidden="true">♫</span></div>
                <div{!! $dataAttributes($config['textAttributes'] ?? []) !!}>{{ (string) ($config['placeholder'] ?? __('campaigns.detail.interaction.o_texto_da_sua_mensagem_aparecera_aqui')) }}</div><small><span{!! $dataAttributes($config['timeAttributes'] ?? []) !!}>{{ (string) ($config['time'] ?? '--:--') }}</span><b>✓✓</b></small></article>
        </div>
        <footer><span>{{ (string) ($config['footer'] ?? __('groups.send.message')) }}</span><b aria-hidden="true">➤</b></footer>
    </div>
</aside>
