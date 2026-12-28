{{-- The release includes a local Vite build. Keep all resources on the page origin. --}}
@php
    $build = json_decode(file_get_contents(public_path('build/manifest.json')), true, 512, JSON_THROW_ON_ERROR);
    $root = '/'.trim(request()->getBasePath(), '/');
    $root = rtrim($root, '/');
@endphp
<link rel="stylesheet" href="{{ $root }}/build/{{ $build['resources/css/app.css']['file'] }}">
<script type="module" src="{{ $root }}/build/{{ $build['resources/js/app.js']['file'] }}"></script>
<link rel="stylesheet" href="{{ $root }}/css/gateway-ui.css?v=2">
<script type="module" src="{{ $root }}/gateway-ui.js?v=1"></script>

<script type="module" src="{{ $root }}/gateway-dashboard.js?v=1"></script>
