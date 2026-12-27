<?php

use App\Models\SecurityEvent;
use App\Models\User;
use App\Support\Security\LoginLock;
use App\Support\Security\SecurityLog;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Url;
use Livewire\Volt\Component;
use Livewire\WithPagination;

/**
 * Admin › Sign-ins: every sign-in and failed attempt of all accounts, and the accounts blocked right
 * now. Only who, when, how and from where – never content.
 */
new #[Layout('layouts.app')] class extends Component
{
    use WithPagination;

    /** all, ok or failed */
    #[Url]
    public string $view = 'all';

    #[Url(as: 'q')]
    public string $search = '';

    public function mount(): void
    {
        $this->authorize('admin');
    }

    public function updated(string $property): void
    {
        if (in_array($property, ['view', 'search'], true)) {
            $this->resetPage();
        }
    }

    public function unlock(int $id): void
    {
        $this->authorize('admin');
        $user = User::findOrFail($id);
        LoginLock::lift($user);
        SecurityLog::record(Auth::user(), 'admin_action', details: 'login_unlocked user #'.$user->id);
        SecurityLog::record($user, 'login_unlocked', details: '#'.Auth::id());
        $this->dispatch('toast', message: __(':name can sign in again.', ['name' => $user->name]));
    }

    public function with(): array
    {
        $this->authorize('admin');
        $names = match ($this->view) {
            'ok' => SecurityLog::LOGINS,
            'failed' => SecurityLog::FAILED_LOGINS,
            default => [...SecurityLog::LOGINS, ...SecurityLog::FAILED_LOGINS, 'login_unlocked'],
        };
        $term = trim($this->search);
        $recentlyBlocked = SecurityEvent::where('event', 'lockout')->where('created_at', '>=', now()->subHours(2))->distinct()->pluck('user_id');

        return [
            'labels' => SecurityLog::events(),
            'events' => SecurityEvent::whereIn('event', $names)->with('user:id,name,email')
                ->when($term !== '', fn ($query) => $query->whereHas('user', fn ($query) => $query->where('name', 'like', '%'.$term.'%')->orWhere('email', 'like', '%'.$term.'%')))
                ->latest('created_at')->latest('id')->paginate(50),
            'blocked' => User::whereIn('id', $recentlyBlocked)->orderBy('name')->get()
                ->map(fn (User $user): array => ['user' => $user, 'minutes' => LoginLock::minutesLeftFor($user)])
                ->filter(fn (array $entry): bool => $entry['minutes'] > 0),
        ];
    }
}; ?>

<div>
    <x-slot name="header">
        <h2 class="font-semibold text-xl text-gray-800 dark:text-gray-200 leading-tight">{{ __('Administration') }}</h2>
        <x-admin-nav />
    </x-slot>

    <div class="py-8" wire:poll.visible.60s>
        <div class="mx-auto max-w-4xl space-y-4 px-4 sm:px-6 lg:px-8">
            <x-section-nav tab-property="view" :active="$view" :label="__('Sign-ins')" :groups="['' => ['all' => ['📋', __('All')], 'ok' => ['🔑', __('Successful')], 'failed' => ['⛔', __('Failed')]]]" />
            <p class="text-sm text-gray-600 dark:text-gray-400">{{ __('After :count wrong passwords an account is blocked for 15 minutes, then for 30 and 60. Passkeys and approved browsers are not affected.', ['count' => \App\Support\Security\LoginLock::MAX_FAILURES]) }}</p>

            @foreach ($blocked as $entry)
                <div wire:key="blocked-{{ $entry['user']->id }}" class="flex flex-wrap items-center justify-between gap-3 rounded-2xl bg-amber-50 p-4 text-sm dark:bg-amber-900/30">
                    <p class="text-amber-900 dark:text-amber-100"><span class="font-medium">🚫 {{ $entry['user']->name }}</span> · {{ __('blocked for :minutes more minutes', ['minutes' => $entry['minutes']]) }}</p>
                    <x-secondary-button type="button" wire:click="unlock({{ $entry['user']->id }})">{{ __('Unlock now') }}</x-secondary-button>
                </div>
            @endforeach

            <input type="search" wire:model.live.debounce.300ms="search" class="block w-full rounded-md border-gray-300 text-sm shadow-xs dark:border-gray-700 dark:bg-gray-900 dark:text-gray-200" placeholder="{{ __('Search name or e-mail') }}" aria-label="{{ __('Search') }}">

            <ul class="divide-y divide-gray-100 rounded-2xl bg-white text-sm shadow-xs dark:divide-gray-700 dark:bg-gray-800">
                @forelse ($events as $event)
                    @php($failed = in_array($event->event, \App\Support\Security\SecurityLog::FAILED_LOGINS, true))
                    <li class="flex flex-wrap items-baseline justify-between gap-x-3 gap-y-1 px-4 py-2.5" wire:key="event-{{ $event->id }}">
                        <span class="min-w-0">
                            <span class="font-medium text-gray-900 dark:text-gray-100">{{ $event->user?->name ?? __('Deleted account') }}</span>
                            <span @class(['block', 'text-red-700 dark:text-red-300' => $failed, 'text-gray-600 dark:text-gray-300' => ! $failed])>{{ $labels[$event->event]['icon'] ?? '' }} {{ $labels[$event->event]['label'] ?? $event->event }}</span>
                        </span>
                        <span class="text-xs text-gray-500 dark:text-gray-400">{{ $event->created_at->format('d.m.Y H:i') }} · {{ $event->device }} · {{ $event->ip_address }}</span>
                    </li>
                @empty
                    <li class="px-4 py-3 text-gray-500 dark:text-gray-400">{{ __('Nothing found.') }}</li>
                @endforelse
            </ul>
            {{ $events->links() }}
            <p class="text-xs text-gray-500 dark:text-gray-400">{{ __('Kept for :days days (Server settings › Security). Attempts with an address that has no account are blocked too, but not listed.', ['days' => config('security.log_days')]) }}</p>
        </div>
    </div>
</div>
