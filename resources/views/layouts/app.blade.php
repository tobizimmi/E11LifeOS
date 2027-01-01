<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}" {{ \App\Support\DisplaySettings::attributes(auth()->user()) }}>
    <head>
        <meta charset="utf-8">
        <meta name="viewport" content="width=device-width, initial-scale=1">
        <meta name="csrf-token" content="{{ csrf_token() }}">

        <title>{{ config('app.name', 'Laravel') }}</title>

        <!-- PWA (app.url()/asset() so this also works when deployed under a URL path, e.g. /E11LifeOS) -->
        <meta name="app-base-url" content="{{ url('/') }}">
        @if (\App\Support\SpeechToText::isReady())
            <meta name="e11-speech" content="{{ route('speech.transcribe') }}">
        @endif
        <meta name="e11-authenticated" content="1">
        <meta name="e11-version" content="{{ \App\Support\AppVersion::label() }}">
        <meta name="e11-offline-sent" content="{{ __(':count entries captured offline were sent') }}">
        <link rel="manifest" href="{{ asset('manifest.json') }}">
        <meta name="theme-color" content="#ffffff" media="(prefers-color-scheme: light)">
        <meta name="theme-color" content="#161618" media="(prefers-color-scheme: dark)">
        <link rel="icon" href="{{ asset('icons/icon.svg') }}" type="image/svg+xml">
        <link rel="alternate icon" href="{{ asset('favicon.ico') }}">
        <link rel="apple-touch-icon" href="{{ asset('icons/apple-touch-icon.png') }}">

        {{-- Run full-screen (without browser chrome) when added to the home screen on iOS and Android. --}}
        <meta name="mobile-web-app-capable" content="yes">
        <meta name="apple-mobile-web-app-capable" content="yes">
        <meta name="apple-mobile-web-app-status-bar-style" content="black-translucent">
        <meta name="apple-mobile-web-app-title" content="E11LifeOS">

        <!-- Fonts -->
        <link rel="preconnect" href="https://fonts.bunny.net">
        <link href="https://fonts.bunny.net/css?family=figtree:400,500,600&display=swap" rel="stylesheet" />

        <!-- Scripts -->
        @include('layouts.asset-rescue')
        @vite(['resources/css/app.css', 'resources/js/app.js'])
    </head>
    <body class="font-sans antialiased bg-gray-50 dark:bg-gray-950">
        <a href="#main-content" class="sr-only focus:not-sr-only focus:fixed focus:left-3 focus:top-3 focus:z-[100] focus:rounded-md focus:bg-indigo-600 focus:px-4 focus:py-2 focus:text-sm focus:font-medium focus:text-white">{{ __('Skip to content') }}</a>
        <div class="min-h-screen overflow-x-clip bg-gray-50 dark:bg-gray-950">
            <livewire:layout.navigation />
            {{-- Tasks and inbox entries open in place from any page: links with data-open-task / data-open-inbox="id" (app.js) --}}
            <livewire:tasks.quick-sheet />
            <livewire:inbox.quick-sheet />
            <livewire:tasks.replan />
            <livewire:layout.undo />

            {{-- Shown while the device is offline (the shopping list stays readable from the cache). --}}
            <div
                x-data="{ online: navigator.onLine, waiting: window.E11Offline?.items().length ?? 0 }"
                x-on:online.window="online = true"
                x-on:offline.window="online = false"
                x-on:offline-queue.window="waiting = $event.detail.count"
                x-show="! online || waiting > 0"
                x-cloak
                role="status"
                class="lg:ps-64 sticky top-14 lg:top-0 z-20 bg-amber-100 dark:bg-amber-900/60 px-4 py-2 text-center text-sm text-amber-900 dark:text-amber-100"
            >
                <span x-show="! online">{{ __('You are offline – you see the last loaded state. New inbox entries and tasks are kept and sent once you are online.') }}</span>
                <span x-show="waiting > 0" x-text="@js(__('Waiting to be sent: :count')).replace(':count', waiting)"></span>
            </div>

            @php($levelArea = auth()->check() ? \App\Support\ViewLevel::areaOf(auth()->user(), request()->route()?->getName()) : null)
            <div class="lg:ps-64" data-view-level="{{ \App\Support\ViewLevel::of(auth()->user(), $levelArea) }}">
                <!-- Page Heading -->
                @if (isset($header))
                    {{-- Large title on phones; once it scrolls away, the top bar shows it small (e11Chrome). Its menus open above the page, below the bars. --}}
                    <header data-page-header class="relative z-20 border-b border-gray-200/70 bg-white/60 backdrop-blur-sm dark:border-gray-800 dark:bg-gray-900/60"
                        x-data
                        x-init="$store.chrome.watch($el)">
                        @php($hasGuide = auth()->check() && \App\Support\Guide::keyFor(auth()->user(), request()->route()?->getName()) !== null)
                        <div @class(['max-w-7xl mx-auto px-4 pt-3 pb-4 sm:px-6 lg:px-8 lg:py-5', 'flex items-center gap-1 sm:gap-2' => $hasGuide])>
                            @if ($hasGuide)
                                <div class="min-w-0 flex-1">{{ $header }}</div>
                                @if ($levelArea)<x-view-level :area="$levelArea" />@endif
                                <x-help-button class="-me-2" />
                            @else
                                {{ $header }}
                            @endif
                        </div>
                    </header>
                @endif

                @auth
                    <livewire:guide.panel />
                @endauth

                <!-- Page Content (room for the tab bar on phones) -->
                <main id="main-content" tabindex="-1" class="pb-20 focus:outline-hidden lg:pb-0">
                    {{ $slot }}
                </main>

                <!-- Short confirmations dispatched by components ($this->dispatch('toast', message: ...)) -->
                <div
                    x-data="{ message: '', action: null, visible: false, timer: null }"
                    @if ($flashed = session('toast')) x-init="$nextTick(() => $dispatch('toast', {{ \Illuminate\Support\Js::from($flashed) }}))" @endif
                    x-on:toast.window="message = $event.detail.message; action = $event.detail.action ?? null; visible = true; clearTimeout(timer); timer = setTimeout(() => visible = false, $event.detail.stay ? 20000 : (action ? 6000 : 4000))"
                    x-show="visible"
                    x-cloak
                    x-transition.opacity
                    role="status"
                    aria-live="polite"
                    class="fixed bottom-20 w-max max-w-[calc(100vw-2rem)] lg:bottom-4 left-1/2 z-50 -translate-x-1/2 flex items-center gap-3 rounded-lg bg-gray-900 px-4 py-2 text-sm text-white shadow-lg dark:bg-gray-100 dark:text-gray-900"
                >
                    <span x-text="message"></span>
                    {{-- Optional action, e.g. "Undo": dispatches a Livewire event ($this->dispatch('toast', message: ..., action: ['label' => ..., 'event' => ..., 'params' => [...]])) --}}
                    <button type="button" x-show="action" x-text="action?.label" x-on:click="Livewire.dispatch(action.event, action.params ?? {}); visible = false" class="font-semibold text-indigo-300 dark:text-indigo-700 hover:underline"></button>
                </div>
            </div>

            {{-- An open app keeps its old page after an update: offer the new one when coming back to it (app.js, e11Update). --}}
            <div x-data="e11Update" x-show="ready" x-cloak x-transition.opacity role="status" class="fixed bottom-20 left-1/2 z-50 flex w-max max-w-[calc(100vw-2rem)] -translate-x-1/2 items-center gap-3 rounded-2xl bg-gray-900 py-2 ps-4 pe-2 text-sm text-white shadow-lg lg:bottom-4 dark:bg-gray-100 dark:text-gray-900">
                <span>{{ __('A new version is ready.') }}</span>
                <button type="button" x-on:click="window.location.reload()" class="min-h-10 rounded-lg px-3 font-semibold text-indigo-300 dark:text-indigo-700">{{ __('Reload') }}</button>
                <button type="button" x-on:click="later()" class="flex h-10 w-10 items-center justify-center rounded-full" aria-label="{{ __('Later') }}"><x-icon name="x-mark" class="h-4 w-4" stroke-width="2" /></button>
            </div>

            {{-- Covers the page when the protected areas closed while it was open, or a tap needs Face ID (app.js, vaultSheet). --}}
            @auth
                @if (\App\Support\Security\Vault::on(auth()->user()) || request()->routeIs('profile'))
                    <x-vault-sheet />
                @endif
            @endauth

            {{-- Keyboard shortcuts: "/" search, "g" + letter to jump, "?" for this overview --}}
            <div
                x-data="{
                    help: false,
                    pending: null,
                    routes: @js(['h' => route('dashboard'), 't' => route('tasks.index'), 'k' => route('calendar.index'), 'e' => route('shopping-list.index'), 'i' => route('inbox.index'), 'p' => route('pages.index'), 'r' => route('recipes.index'), 'f' => route('finance.index'), 'c' => route('collections.index')]),
                    typing(event) { return event.target.closest('input, textarea, select, [contenteditable], .ProseMirror') },
                    key(event) {
                        if (event.metaKey || event.ctrlKey || event.altKey || this.typing(event)) return;
                        if (this.pending === 'g' && this.routes[event.key]) { event.preventDefault(); this.pending = null; Livewire.navigate(this.routes[event.key]); return; }
                        this.pending = null;
                        if (event.key === '/') { event.preventDefault(); $dispatch('open-search') }
                        else if (event.key === 'n') { event.preventDefault(); $dispatch('open-create') }
                        else if (event.key === '?') { event.preventDefault(); this.help = ! this.help }
                        else if (event.key === 'g') { this.pending = 'g'; setTimeout(() => this.pending = null, 1200) }
                    },
                }"
                x-on:keydown.window="key($event)"
                x-on:keydown.escape.window="help = false"
            >
                <div x-show="help" x-cloak x-transition.opacity class="fixed inset-0 z-50 flex items-center justify-center bg-gray-900/40 p-4" x-on:click.self="help = false" role="dialog" aria-modal="true" aria-label="{{ __('Keyboard shortcuts') }}">
                    <div class="w-full max-w-md rounded-2xl bg-white p-5 shadow-xl dark:bg-gray-800">
                        <div class="flex items-center justify-between">
                            <h2 class="font-semibold text-gray-900 dark:text-gray-100">⌨️ {{ __('Keyboard shortcuts') }}</h2>
                            <button type="button" x-on:click="help = false" class="text-xl text-gray-500 dark:text-gray-400" aria-label="{{ __('Close') }}">×</button>
                        </div>
                        <dl class="mt-4 grid grid-cols-[auto_1fr] gap-x-4 gap-y-2 text-sm">
                            @foreach ([['Ctrl K · /', __('Search, jump to or create')], ['N', __('Create something new')], ['G H', __('Dashboard')], ['G T', __('To-Do')], ['G K', __('Calendar')], ['G E', __('Shopping List')], ['G I', __('Inbox')], ['G P', __('Pages')], ['G C', __('Collections')], ['G R', __('Recipes')], ['G F', __('Finances')], ['?', __('This overview')], ['Esc', __('Close')]] as [$shortcut, $meaning])
                                <dt><kbd class="rounded-sm border border-gray-200 bg-gray-50 px-1.5 py-0.5 font-mono text-xs text-gray-700 dark:border-gray-600 dark:bg-gray-900 dark:text-gray-200">{{ $shortcut }}</kbd></dt>
                                <dd class="text-gray-700 dark:text-gray-300">{{ $meaning }}</dd>
                            @endforeach
                        </dl>
                    </div>
                </div>
            </div>
        </div>
        @auth
            @if (\App\Http\Controllers\IdleLogoutController::appliesTo(request()))
                {{-- Signs this browser out after the idle time (security.idle_minutes), unless signed in with "remember me"; the timer lives in app.js. --}}
                <form id="idle-logout" method="POST" action="{{ route('logout.idle') }}" class="hidden" data-idle-minutes="{{ (int) config('security.idle_minutes') }}" data-navigate-once>@csrf</form>
            @endif
        @endauth
    </body>
</html>
