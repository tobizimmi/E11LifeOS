@php
    // Which group is open first: where something is missing or was just entered wrongly.
    $needsTwoFactor = session('two-factor-required') || (config('security.require_two_factor') && ! auth()->user()->hasSecondFactor());
    $start = match (true) {
        $needsTwoFactor => 'security',
        $errors->hasAny(['current_password', 'export_password']) => 'data',
        session()->has('status') => 'connections',
        default => 'account',
    };
    $general = [
        'account' => ['user-circle', __('Account & display')], 'security' => ['shield-check', __('Login & security')], 'notifications' => ['bell', __('Notifications')],
        'connections' => ['link', __('Connections')], 'data' => ['archive-box', __('Your data')],
    ];
    $modules = collect(\App\Support\ModuleSettings::for(auth()->user()));
@endphp

<x-app-layout>
    <x-slot name="header">
        <x-page-header :title="__('Profile & settings')" />
    </x-slot>

    <div class="py-4 sm:py-6">
        <div class="mx-auto max-w-6xl space-y-4 px-4 sm:px-6 lg:px-8"
            x-data="{
                tab: @js($start),
                {{-- Phones show the list first, then one part at a time. --}}
                list: @js($start === 'account'),
                search: '',
                show(tab) {
                    this.tab = tab;
                    this.list = false;
                    history.replaceState(history.state, '', '#tab-' + tab);
                    window.scrollTo(0, 0);
                },
                open(hash) {
                    const id = hash.replace('#', '');
                    const target = id ? document.getElementById(id) : null;
                    const tab = target ? target.closest('[data-tab]')?.dataset.tab : id.replace('tab-', '');
                    if (! tab || ! this.$root.querySelector(`[data-tab='${tab}']`)) return;
                    this.tab = tab;
                    this.list = false;
                    if (target) this.$nextTick(() => target.scrollIntoView({ block: 'start' }));
                },
            }"
            x-init="open(location.hash)"
            x-on:hashchange.window="open(location.hash)">
            @if ($needsTwoFactor)
                <p class="rounded-lg bg-amber-50 p-4 text-sm text-amber-900 dark:bg-amber-900/30 dark:text-amber-100" role="alert">🔐 {{ __('Please set up two-factor authentication below – it is required on this server.') }}</p>
            @endif
            <div class="items-start gap-6 lg:grid lg:grid-cols-[17rem_minmax(0,1fr)]">
            <nav x-bind:class="{ 'max-lg:hidden': ! list }" class="space-y-4 lg:sticky lg:top-6 lg:max-h-[calc(100vh-3rem)] lg:overflow-y-auto lg:pb-4 @if ($start !== 'account') max-lg:hidden @endif" aria-label="{{ __('Settings') }}">
                <input type="search" x-model="search" placeholder="{{ __('Search settings …') }}" aria-label="{{ __('Search settings') }}" class="block w-full rounded-xl border-gray-300 text-sm dark:border-gray-600 dark:bg-gray-900 dark:text-gray-200">
                @php($entry = 'flex min-h-11 w-full items-center gap-3 px-4 text-start text-sm font-medium lg:rounded-lg lg:px-3')
                @php($words = ['account' => 'name e-mail passwort schriftgröße kontrast anzeige konto löschen password text size contrast', 'security' => 'zwei-faktor passkey geräte app anmeldung two-factor devices login', 'notifications' => 'push erinnerung briefing wochenrückblick ruhezeiten reminder digest quiet', 'connections' => 'paperless google kalender calendar', 'data' => 'export download speicher storage papierkorb gelöscht wiederherstellen trash'])
                @foreach (collect([['label' => __('General'), 'entries' => collect($general)->map(fn ($row, $key) => ['key' => $key, 'icon' => $row[0], 'label' => $row[1], 'words' => mb_strtolower($row[1]).' '.$words[$key]])->values()]])->concat($modules->groupBy('group')->map(fn ($entries, $group) => ['label' => \App\Support\Navigation::groups()[$group], 'entries' => $entries])->values()) as $section)
                    <div x-data="{ words: @js($section['entries']->pluck('words')) }" x-show="search.trim() === '' || words.some((text) => text.includes(search.trim().toLowerCase()))">
                        <h2 class="mb-1 px-3 text-xs font-semibold text-gray-500 dark:text-gray-400">{{ $section['label'] }}</h2>
                        <div class="overflow-hidden rounded-2xl bg-white shadow-xs max-lg:divide-y max-lg:divide-gray-100 lg:space-y-0.5 lg:bg-transparent lg:shadow-none dark:bg-gray-800 dark:max-lg:divide-gray-700 dark:lg:bg-transparent">
                            @foreach ($section['entries'] as $row)
                                <button type="button" data-settings="{{ $row['key'] }}" x-show="search.trim() === '' || @js($row['words']).includes(search.trim().toLowerCase())" x-on:click="show('{{ $row['key'] }}')" x-bind:aria-current="tab === '{{ $row['key'] }}' ? 'page' : 'false'" class="{{ $entry }}" x-bind:class="tab === '{{ $row['key'] }}' ? 'text-gray-900 lg:bg-white lg:shadow-xs dark:text-gray-100 dark:lg:bg-gray-700' : 'text-gray-700 lg:hover:bg-gray-100 dark:text-gray-300 dark:lg:hover:bg-gray-800'">
                                    <x-icon :name="$row['icon']" class="size-5 shrink-0 text-gray-500 dark:text-gray-400" /><span class="min-w-0 flex-1 truncate">{{ $row['label'] }}</span><x-icon name="chevron-right" class="size-4 shrink-0 text-gray-500 dark:text-gray-400 lg:hidden" />
                                </button>
                            @endforeach
                        </div>
                    </div>
                @endforeach
                <a href="{{ route('navigation.settings', ['edit' => 1]) }}" wire:navigate class="block px-3 py-2 text-sm text-indigo-600 hover:underline dark:text-indigo-400">{{ __('Arrange the menu') }}</a>
            </nav>

            <div x-bind:class="{ 'max-lg:hidden': list }" class="max-w-3xl space-y-4 @if ($start === 'account') max-lg:hidden @endif">
            <button type="button" x-on:click="list = true; window.scrollTo(0, 0)" class="min-h-10 text-sm font-medium text-indigo-600 lg:hidden dark:text-indigo-400">← {{ __('All settings') }}</button>

            <div x-show="tab === 'account'" @if ($start !== 'account') x-cloak @endif data-tab="account" class="space-y-4">
            <div id="display" class="scroll-mt-20 p-4 sm:p-6 bg-white dark:bg-gray-800 shadow-xs rounded-2xl">
                <div class="max-w-xl">
                    <livewire:profile.display-form />
                </div>
            </div>

            @if (auth()->user()->canUseAddon(\App\Support\Addons::FINANCE))
                <div class="p-4 sm:p-6 bg-white dark:bg-gray-800 shadow-xs rounded-2xl">
                    <div class="max-w-xl">
                        <h2 class="text-lg font-medium text-gray-900 dark:text-gray-100">{{ __('My financial goals') }}</h2>
                        <p class="mt-1 text-sm text-gray-600 dark:text-gray-400">{{ __('How much of your net pay everyday life, fun and saving may take, plus goals of your own. Only you can see them.') }}</p>
                        <a href="{{ route('finance.net-pay', ['edit' => 1]) }}" wire:navigate class="mt-3 inline-flex min-h-11 items-center text-sm font-medium text-indigo-700 underline dark:text-indigo-300">{{ __('Change goals') }}</a>
                    </div>
                </div>
            @endif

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

            <div id="vault" class="scroll-mt-20 p-4 sm:p-6 bg-white dark:bg-gray-800 shadow-xs rounded-2xl">
                <div class="max-w-xl">
                    <livewire:profile.vault-form />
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
                <h2 class="text-lg font-medium text-gray-900 dark:text-gray-100">🗑️ {{ __('Trash') }}</h2>
                <p class="mt-1 max-w-xl text-sm text-gray-600 dark:text-gray-400">{{ __('What you delete stays here for 30 days with its files. What the whole household could see, everyone in it can bring back.') }}</p>
                <a href="{{ route('trash.index') }}" wire:navigate class="mt-3 inline-flex min-h-11 items-center text-sm font-medium text-indigo-700 underline dark:text-indigo-300">{{ __('Open the trash') }}</a>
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

            <livewire:settings.modules />
            </div>
            </div>
        </div>
    </div>
</x-app-layout>
