{{--
    Estado de um bloco que depende de dados: "empty" (nada para mostrar), "error" (falhou) ou "offline".
    O slot recebe a ação (por exemplo, o botão de tentar de novo). No JavaScript: GrupizoFeedback.state(...).
--}}
@props(['type' => 'empty', 'title' => null, 'message' => null])
<div {{ $attributes->class(['gz-state']) }} data-state="{{ $type }}" @if ($type !== 'empty') role="alert" @endif>
    @if (is_string($title) && $title !== '')<strong>{{ $title }}</strong>@endif
    @if (is_string($message) && $message !== '')<p>{{ $message }}</p>@endif
    {{ $slot }}
</div>
