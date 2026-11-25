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
    <x-alert type="error">{{ $resolvedMessages[0] }}</x-alert>
@endif
