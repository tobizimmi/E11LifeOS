{{-- One living part of a page inside a frame of the editor (PageEmbedController, "Embed" in editor.js). --}}
<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}" {{ \App\Support\DisplaySettings::attributes(auth()->user()) }}>
    <head>
        <meta charset="utf-8">
        <meta name="viewport" content="width=device-width, initial-scale=1">
        <meta name="csrf-token" content="{{ csrf_token() }}">
        <meta name="app-base-url" content="{{ url('/') }}">
        <title>{{ config('app.name') }}</title>
        @vite(['resources/css/app.css', 'resources/js/app.js'])
        @livewireStyles
    </head>
    <body class="e11-frame bg-white font-sans text-gray-900 antialiased dark:bg-gray-800 dark:text-gray-100" x-data="e11Frame">
        <div x-ref="content" class="flow-root pb-1">
            @include('pages.partials.live', ['parts' => $parts, 'pageId' => $pageId])
        </div>
        @livewireScripts
    </body>
</html>
