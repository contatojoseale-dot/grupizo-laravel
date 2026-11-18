@props(['files' => []])
@php
    /** @var list<string> $stylesheetUrls */
    $stylesheetUrls = \App\Support\AssetVersion::stylesheetUrls($files);
@endphp
@foreach ($stylesheetUrls as $stylesheetUrl)
    <link rel="stylesheet" href="{{ $stylesheetUrl }}">
@endforeach
