{{--
    Mailboxes with their folders: a rail at the side on large screens, a popup on phones.
    Rendered inside the mail component ($this) and the Alpine scope { boxes, expanded }.
--}}
@php($inboxUnread = fn (int $id): int => collect($this->folderTree[$id] ?? [])->firstWhere('name', 'INBOX')['unread'] ?? 0)
<ul class="space-y-0.5 text-sm">
    @if ($this->accounts->count() > 1)
        @php($total = $this->accounts->sum(fn ($account) => $inboxUnread($account->id)))
        <li>
            <button type="button" wire:click="selectAll" x-on:click="boxes = false" @if ($this->isUnified) aria-current="true" @endif
                @class(['flex min-h-10 w-full items-center gap-2 rounded-lg px-2 text-left font-medium', 'bg-indigo-50 text-indigo-700 dark:bg-indigo-900/40 dark:text-indigo-200' => $this->isUnified, 'text-gray-800 hover:bg-gray-100 dark:text-gray-100 dark:hover:bg-gray-800' => ! $this->isUnified])>
                <x-icon name="inbox" class="h-5 w-5 shrink-0" />
                <span class="min-w-0 flex-1 truncate">{{ __('All inboxes') }}</span>
                @if ($total > 0)<span class="shrink-0 rounded-full bg-indigo-600 px-1.5 text-xs text-white">{{ $total }}</span>@endif
            </button>
        </li>
    @endif

    @foreach ($this->accounts as $account)
        @php($current = $this->selectedAccount?->id === $account->id)
        <li wire:key="box{{ $account->id }}">
            <div class="flex items-center rounded-lg hover:bg-gray-100 dark:hover:bg-gray-800">
                <button type="button" x-on:click="expanded = expanded === {{ $account->id }} ? null : {{ $account->id }}" :aria-expanded="expanded === {{ $account->id }}"
                    class="flex h-10 w-8 shrink-0 items-center justify-center text-gray-500 dark:text-gray-400" aria-label="{{ __('Folders of :name', ['name' => $account->label]) }}">
                    <span class="transition-transform" :class="{ 'rotate-90': expanded === {{ $account->id }} }" aria-hidden="true"><x-icon name="chevron-right" class="h-4 w-4" /></span>
                </button>
                <button type="button" wire:click="selectAccount({{ $account->id }})" x-on:click="expanded = {{ $account->id }}; boxes = false"
                    class="flex min-h-10 min-w-0 flex-1 items-center gap-2 pe-2 text-left text-gray-800 dark:text-gray-100">
                    <span class="h-3 w-3 shrink-0 rounded-full" style="background-color: {{ $account->displayColor() }}" aria-hidden="true"></span>
                    <span class="min-w-0 flex-1 truncate {{ $current ? 'font-semibold' : '' }}">{{ $account->label }}</span>
                    @if ($account->last_error)<span class="shrink-0 text-amber-500" title="{{ __('Last error') }}">⚠</span>@endif
                    @if ($inboxUnread($account->id) > 0)<span class="shrink-0 text-xs text-gray-500 dark:text-gray-400">{{ $inboxUnread($account->id) }}</span>@endif
                </button>
            </div>
            <ul x-show="expanded === {{ $account->id }}" x-cloak class="ms-4 space-y-0.5 border-s-2 ps-2" style="border-color: {{ $account->displayColor() }}">
                @foreach ($this->folderTree[$account->id] ?? [] as $entry)
                    @php($active = $current && $folder === $entry['name'])
                    <li>
                        <button type="button" wire:click="openFolder(@js($entry['name']), {{ $account->id }})" x-on:click="boxes = false" @if ($active) aria-current="true" @endif
                            @class(['flex min-h-9 w-full items-center gap-2 rounded-lg px-2 text-left', 'bg-indigo-50 font-medium text-indigo-700 dark:bg-indigo-900/40 dark:text-indigo-200' => $active, 'text-gray-600 hover:bg-gray-100 dark:text-gray-300 dark:hover:bg-gray-800' => ! $active])>
                            <span class="min-w-0 flex-1 truncate">{{ __($entry['name']) }}</span>
                            @if ($entry['unread'] > 0)<span class="shrink-0 text-xs text-gray-500 dark:text-gray-400">{{ $entry['unread'] }}</span>@endif
                        </button>
                    </li>
                @endforeach
                <li>
                    <button type="button" wire:click="editAccount({{ $account->id }})" x-on:click="boxes = false" class="flex min-h-9 w-full items-center gap-2 rounded-lg px-2 text-left text-xs text-gray-500 hover:bg-gray-100 dark:text-gray-400 dark:hover:bg-gray-800">
                        <x-icon name="adjustments-horizontal" class="h-4 w-4 shrink-0" /> {{ __('Settings & colour') }}
                    </button>
                </li>
            </ul>
        </li>
    @endforeach
    <li>
        <button type="button" wire:click="newAccount" x-on:click="boxes = false" class="mt-1 flex min-h-10 w-full items-center gap-2 rounded-lg px-2 text-left text-gray-600 hover:bg-gray-100 dark:text-gray-300 dark:hover:bg-gray-800"><x-icon name="plus" class="h-4 w-4 shrink-0" /> {{ __('Add mail account') }}</button>
    </li>
</ul>
