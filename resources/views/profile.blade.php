@php
    // Which group is open first: where something is missing or was just entered wrongly.
    $needsTwoFactor = session('two-factor-required') || (config('security.require_two_factor') && ! auth()->user()->hasSecondFactor());
    $start = match (true) {
        $needsTwoFactor => 'security',
        $errors->hasAny(['current_password', 'export_password']) => 'data',
        session()->has('status') => 'connections',
        default => 'account',
    };
@endphp

<x-app-layout>
    <x-slot name="header">
        <x-page-header :title="__('Profile & settings')" />
    </x-slot>

    <div class="py-4 sm:py-6">
        <div class="mx-auto max-w-3xl space-y-4 px-4 sm:px-6 lg:px-8"
            x-data="{
                tab: @js($start),
                open(hash) {
                    const id = hash.replace('#', '');
                    const target = id ? document.getElementById(id) : null;
                    const tab = target ? target.closest('[data-tab]')?.dataset.tab : id.replace('tab-', '');
                    if (! tab || ! this.$root.querySelector(`[data-tab='${tab}']`)) return;
                    this.tab = tab;
                    if (target) this.$nextTick(() => target.scrollIntoView({ block: 'start' }));
                },
            }"
            x-init="open(location.hash)"
            x-on:hashchange.window="open(location.hash)">
            @if ($needsTwoFactor)
                <p class="rounded-lg bg-amber-50 p-4 text-sm text-amber-900 dark:bg-amber-900/30 dark:text-amber-100" role="alert">🔐 {{ __('Please set up two-factor authentication below – it is required on this server.') }}</p>
            @endif
            <nav class="-mx-4 overflow-x-auto px-4 sm:mx-0 sm:px-0" aria-label="{{ __('Settings') }}">
                <div class="flex min-w-max gap-1 rounded-xl bg-gray-100 p-1 dark:bg-gray-800">
                    @foreach (['account' => __('Account'), 'security' => __('Login & security'), 'notifications' => __('Notifications'), 'connections' => __('Connections'), 'data' => __('Your data')] as $key => $label)
                        <button type="button" x-on:click="tab = '{{ $key }}'; history.replaceState(history.state, '', '#tab-{{ $key }}')" x-bind:aria-current="tab === '{{ $key }}' ? 'page' : 'false'" class="min-h-10 shrink-0 grow basis-auto rounded-lg px-3 text-sm font-medium whitespace-nowrap" x-bind:class="tab === '{{ $key }}' ? 'bg-white text-gray-900 shadow-xs dark:bg-gray-700 dark:text-gray-100' : 'text-gray-600 dark:text-gray-400'">{{ $label }}</button>
                    @endforeach
                </div>
            </nav>

            <div x-show="tab === 'account'" @if ($start !== 'account') x-cloak @endif data-tab="account" class="space-y-4">
            <div id="display" class="scroll-mt-20 p-4 sm:p-6 bg-white dark:bg-gray-800 shadow-xs rounded-2xl">
                <div class="max-w-xl">
                    <livewire:profile.display-form />
                </div>
            </div>

            <div class="p-4 sm:p-6 bg-white dark:bg-gray-800 shadow-xs rounded-2xl">
                <div class="max-w-xl">
                    <livewire:profile.update-profile-information-form />
                </div>
            </div>

            <div class="p-4 sm:p-6 bg-white dark:bg-gray-800 shadow-xs rounded-2xl">
                <div class="max-w-xl">
                    <livewire:profile.update-password-form />
                </div>
            </div>

            <div class="p-4 sm:p-6 bg-white dark:bg-gray-800 shadow-xs rounded-2xl">
                <div class="max-w-xl">
                    <livewire:profile.delete-user-form />
                </div>
            </div>
            </div>

            <div x-show="tab === 'security'" @if ($start !== 'security') x-cloak @endif data-tab="security" class="space-y-4">
            <div class="p-4 sm:p-6 bg-white dark:bg-gray-800 shadow-xs rounded-2xl">
                <div class="max-w-xl">
                    <livewire:profile.two-factor-form />
                </div>
            </div>

            <div class="p-4 sm:p-6 bg-white dark:bg-gray-800 shadow-xs rounded-2xl">
                <div class="max-w-xl">
                    <livewire:profile.passkeys-form />
                </div>
            </div>

            <div class="p-4 sm:p-6 bg-white dark:bg-gray-800 shadow-xs rounded-2xl">
                <div class="max-w-xl">
                    <livewire:profile.security-form />
                </div>
            </div>

            <div class="p-4 sm:p-6 bg-white dark:bg-gray-800 shadow-xs rounded-2xl">
                <div class="max-w-xl">
                    <livewire:profile.app-devices-form />
                </div>
            </div>
            </div>

            <div x-show="tab === 'notifications'" @if ($start !== 'notifications') x-cloak @endif data-tab="notifications" class="space-y-4">
            <div class="p-4 sm:p-6 bg-white dark:bg-gray-800 shadow-xs rounded-2xl">
                <div class="max-w-xl">
                    <livewire:profile.calm-notifications-form />
                </div>
            </div>

            <div class="p-4 sm:p-6 bg-white dark:bg-gray-800 shadow-xs rounded-2xl">
                <div class="max-w-xl">
                    <livewire:profile.push-notifications-form />
                </div>
            </div>

            <div class="p-4 sm:p-6 bg-white dark:bg-gray-800 shadow-xs rounded-2xl">
                <div class="max-w-xl">
                    <livewire:profile.reminder-settings-form />
                </div>
            </div>

            <div class="p-4 sm:p-6 bg-white dark:bg-gray-800 shadow-xs rounded-2xl">
                <div class="max-w-xl">
                    <livewire:profile.morning-briefing-form />
                </div>
            </div>

            <div class="p-4 sm:p-6 bg-white dark:bg-gray-800 shadow-xs rounded-2xl">
                <div class="max-w-xl">
                    <livewire:profile.weekly-digest-form />
                </div>
            </div>
            </div>

            <div x-show="tab === 'connections'" @if ($start !== 'connections') x-cloak @endif data-tab="connections" class="space-y-4">
            <div class="p-4 sm:p-6 bg-white dark:bg-gray-800 shadow-xs rounded-2xl">
                <div class="max-w-xl">
                    <livewire:profile.paperless-form />
                </div>
            </div>

            <div class="p-4 sm:p-6 bg-white dark:bg-gray-800 shadow-xs rounded-2xl">
                <div class="max-w-xl">
                    <livewire:profile.calendar-feed-form />
                </div>
            </div>

            <div class="p-4 sm:p-6 bg-white dark:bg-gray-800 shadow-xs rounded-2xl">
                <livewire:profile.calendar-sync-form />
            </div>
            </div>

            <div x-show="tab === 'data'" @if ($start !== 'data') x-cloak @endif data-tab="data" class="space-y-4">
            <div class="p-4 sm:p-6 bg-white dark:bg-gray-800 shadow-xs rounded-2xl">
                <livewire:profile.data-overview />
            </div>

            <div class="p-4 sm:p-6 bg-white dark:bg-gray-800 shadow-xs rounded-2xl">
                <section class="space-y-6 max-w-xl">
                    <header>
                        <h2 class="text-lg font-medium text-gray-900 dark:text-gray-100">
                            {{ __('Export your data') }}
                        </h2>
                        <p class="mt-1 text-sm text-gray-600 dark:text-gray-400">
                            {{ __('Download a copy of your account and household data. The file is a ZIP archive encrypted with AES-256 – choose a password to open it (e.g. with 7-Zip, Keka or WinRAR).') }}
                        </p>
                    </header>

                    <form method="POST" action="{{ route('profile.export.encrypted') }}" class="grid gap-3 sm:grid-cols-2">
                        @csrf
                        <div class="sm:col-span-2">
                            <x-input-label for="export_current_password" :value="__('Your current password')" />
                            <x-text-input id="export_current_password" name="current_password" type="password" class="mt-1 block w-full sm:w-1/2" autocomplete="current-password" required />
                            <x-input-error :messages="$errors->get('current_password')" class="mt-1" />
                        </div>
                        <div>
                            <x-input-label for="export_password" :value="__('Password for the file')" />
                            <x-text-input id="export_password" name="export_password" type="password" class="mt-1 block w-full" autocomplete="new-password" required minlength="8" />
                        </div>
                        <div>
                            <x-input-label for="export_password_confirmation" :value="__('Repeat password')" />
                            <x-text-input id="export_password_confirmation" name="export_password_confirmation" type="password" class="mt-1 block w-full" autocomplete="new-password" required minlength="8" />
                        </div>
                        <x-input-error :messages="$errors->get('export_password')" class="sm:col-span-2" />
                        <div class="flex flex-wrap items-center gap-4 sm:col-span-2">
                            <x-primary-button>{{ __('Download encrypted') }}</x-primary-button>
                            <a href="{{ route('profile.export') }}" class="text-sm text-gray-600 underline dark:text-gray-400">{{ __('Unencrypted JSON') }}</a>
                        </div>
                    </form>
                </section>
            </div>
            </div>
        </div>
    </div>
</x-app-layout>
