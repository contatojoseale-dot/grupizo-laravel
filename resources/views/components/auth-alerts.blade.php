@props(['messages' => []])
@php
    /** @var list<string> $resolvedMessages */
    $resolvedMessages = [];
    foreach ($messages as $message) {
        if (is_string($message) && $message !== '') {
            $resolvedMessages[] = $message;
        }
    }
    if ($resolvedMessages === [] && isset($errors) && $errors->any()) {
        $resolvedMessages[] = (string) $errors->first();
    }
@endphp
@if ($resolvedMessages !== [])
    <div class="alert alert-error" role="alert"><span aria-hidden="true">!</span>{{ $resolvedMessages[0] }}</div>
@endif
