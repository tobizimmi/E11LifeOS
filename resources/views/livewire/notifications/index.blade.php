<?php

use App\Enums\NotificationCategory;
use App\Support\NotificationTopics;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Layout;
use Livewire\Attributes\On;
use Livewire\Volt\Component;

/**
 * Notification center: everything that was pushed or reminded, also without push or e-mail.
 */
new #[Layout('layouts.app')] class extends Component
{
    public bool $unreadOnly = false;

    /** The lane to filter by (see {@see NotificationCategory}); "" shows every lane. */
    public string $category = '';

    private function find(string $id): DatabaseNotification
    {
        return Auth::user()->notifications()->findOrFail($id);
    }

    /**
     * Marks the entry as read and opens its target.
     */
    public function open(string $id): void
    {
        $notification = $this->find($id);
        $notification->markAsRead();
        $this->dispatch('notifications-read');

        $url = $notification->data['url'] ?? null;

        if (is_string($url) && str_starts_with($url, url('/'))) {
            $this->redirect($url, navigate: true);
        }
    }

    public function toggleRead(string $id): void
    {
        $notification = $this->find($id);
        $notification->read() ? $notification->markAsUnread() : $notification->markAsRead();
        $this->dispatch('notifications-read');
    }

    public function markAllRead(): void
    {
        Auth::user()->unreadNotifications()->update(['read_at' => now()]);
        $this->dispatch('notifications-read');
    }

    /**
     * "Less of this": the topic of this entry only appears here from now on, without a push.
     */
    public function less(string $id): void
    {
        $data = $this->find($id)->data;
        $topic = NotificationTopics::fromUrl($data['url'] ?? null, NotificationCategory::fromValue($data['category'] ?? null));
        $before = NotificationTopics::level(Auth::user(), $topic);
        NotificationTopics::less(Auth::user(), $topic);
        $this->dispatch('toast', message: __('No more pushes about “:topic”. You find them in the app under notifications.', ['topic' => NotificationTopics::topics()[$topic]['label']]), action: ['label' => __('Undo'), 'event' => 'topic-undo', 'params' => ['topic' => $topic, 'level' => $before]]);
    }

    #[On('topic-undo')]
    public function undoLess(string $topic, string $level): void
    {
        NotificationTopics::save(Auth::user(), [$topic => $level]);
    }

    public function calm(): void
    {
        NotificationTopics::saveTimes(Auth::user(), NotificationTopics::DEFAULT_TIMES);
        $this->dispatch('toast', message: __('What can wait now arrives at 8, 13 and 18 o’clock.'));
    }

    public function noCalm(): void
    {
        NotificationTopics::saveTimes(Auth::user(), []);
    }

    public function clearRead(): void
    {
        Auth::user()->readNotifications()->delete();
    }

    public function with(): array
    {
        $notifications = Auth::user()->notifications()
            ->when($this->unreadOnly, fn ($query) => $query->whereNull('read_at'))
            ->when($this->category !== '', fn ($query) => $query->where('data->category', $this->category))
            ->limit(100)->get();

        return [
            'groups' => $notifications->groupBy(fn (DatabaseNotification $notification) => match (true) {
                $notification->created_at->isToday() => __('Today'),
                $notification->created_at->isYesterday() => __('Yesterday'),
                $notification->created_at->gt(now()->subWeek()) => __('This week'),
                default => __('Earlier'),
            }),
            'unreadCount' => Auth::user()->unreadNotifications()->count(),
            'hasRead' => Auth::user()->readNotifications()->exists(),
            'offerCalm' => ! (Auth::user()->notification_prefs['times_asked'] ?? false),
            'pushed' => fn (DatabaseNotification $notification): bool => in_array(NotificationTopics::level(Auth::user(), NotificationTopics::fromUrl($notification->data['url'] ?? null, NotificationCategory::fromValue($notification->data['category'] ?? null))), [NotificationTopics::ALL, NotificationTopics::NOW], true),
            'lanes' => [NotificationCategory::Mail, NotificationCategory::Important],
        ];
    }
}; ?>

<div>
    <x-slot name="header">
        <x-page-header :title="__('Notifications')" />
    </x-slot>

    <div class="py-6">
        <div class="mx-auto max-w-3xl space-y-4 px-4 sm:px-6 lg:px-8">
            @if ($offerCalm)
                <section class="rounded-2xl bg-white p-4 text-sm text-gray-900 shadow-xs dark:bg-gray-800 dark:text-gray-100">
                    <p class="font-semibold">{{ __('Fewer interruptions?') }}</p>
                    <p class="mt-0.5">{{ __('What can wait then arrives as one push at 8, 13 and 18 o’clock. Urgent things still come at once.') }}</p>
                    <div class="mt-1 flex flex-wrap gap-x-5">
                        <button type="button" wire:click="calm" class="min-h-9 font-semibold text-indigo-600 dark:text-indigo-300">{{ __('Yes, three times a day') }}</button>
                        <a href="{{ route('profile') }}#tab-notifications" wire:navigate class="inline-flex min-h-9 items-center text-indigo-600 dark:text-indigo-300">{{ __('Choose myself') }}</a>
                        <button type="button" wire:click="noCalm" class="min-h-9 text-gray-500 dark:text-gray-400">{{ __('Leave as is') }}</button>
                    </div>
                </section>
            @else
                <a href="{{ route('profile') }}#tab-notifications" wire:navigate class="inline-flex min-h-9 items-center text-sm text-indigo-600 underline dark:text-indigo-300">{{ __('Times and topics') }}</a>
            @endif

            <div class="flex flex-wrap items-center gap-2 text-sm">
                <div class="me-auto inline-flex rounded-lg bg-white p-0.5 ring-1 ring-gray-200 dark:bg-gray-800 dark:ring-gray-700" role="group">
                    <button type="button" wire:click="$set('unreadOnly', false)" aria-pressed="{{ $unreadOnly ? 'false' : 'true' }}" @class(['rounded-md px-3 py-1', 'bg-indigo-600 text-white' => ! $unreadOnly, 'text-gray-600 dark:text-gray-300' => $unreadOnly])>{{ __('All') }}</button>
                    <button type="button" wire:click="$set('unreadOnly', true)" aria-pressed="{{ $unreadOnly ? 'true' : 'false' }}" @class(['rounded-md px-3 py-1', 'bg-indigo-600 text-white' => $unreadOnly, 'text-gray-600 dark:text-gray-300' => ! $unreadOnly])>{{ __('Unread') }} @if ($unreadCount)({{ $unreadCount }})@endif</button>
                </div>
                @if ($unreadCount > 0)
                    <x-secondary-button type="button" wire:click="markAllRead">✓ {{ __('Mark all as read') }}</x-secondary-button>
                @endif
                @if ($hasRead)
                    <button type="button" wire:click="clearRead" wire:confirm="{{ __('Delete all read notifications?') }}" class="px-2 text-gray-500 underline hover:text-gray-700 dark:text-gray-400">{{ __('Delete read ones') }}</button>
                @endif
            </div>

            <div class="inline-flex flex-wrap gap-1 rounded-lg bg-white p-0.5 text-sm ring-1 ring-gray-200 dark:bg-gray-800 dark:ring-gray-700" role="group" aria-label="{{ __('Filter by category') }}">
                <button type="button" wire:click="$set('category', '')" aria-pressed="{{ $category === '' ? 'true' : 'false' }}" @class(['rounded-md px-3 py-1', 'bg-indigo-600 text-white' => $category === '', 'text-gray-600 dark:text-gray-300' => $category !== ''])>{{ __('All') }}</button>
                @foreach ($lanes as $lane)
                    <button type="button" wire:click="$set('category', '{{ $lane->value }}')" aria-pressed="{{ $category === $lane->value ? 'true' : 'false' }}" @class(['rounded-md px-3 py-1', 'bg-indigo-600 text-white' => $category === $lane->value, 'text-gray-600 dark:text-gray-300' => $category !== $lane->value])>{{ $lane->icon() }} {{ $lane->label() }}</button>
                @endforeach
            </div>

            @forelse ($groups as $label => $notifications)
                <section wire:key="notification-group-{{ $loop->index }}">
                    <h3 class="mb-2 text-xs font-semibold uppercase tracking-wide text-gray-500 dark:text-gray-400">{{ $label }}</h3>
                    <ul class="divide-y divide-gray-100 overflow-hidden rounded-2xl bg-white shadow-xs dark:divide-gray-700 dark:bg-gray-800">
                        @foreach ($notifications as $notification)
                            @php($shown = \App\Support\InAppNotifications::shown(auth()->user(), $notification))
                            <li wire:key="notification-{{ $notification->id }}" @class(['flex items-start gap-3 px-4 py-3', 'bg-indigo-50/60 dark:bg-indigo-900/20' => $notification->unread()])>
                                <span @class(['mt-2 h-2 w-2 shrink-0 rounded-full', 'bg-indigo-500' => $notification->unread(), 'bg-transparent' => $notification->read()]) aria-hidden="true"></span>
                                <button type="button" wire:click="open('{{ $notification->id }}')" class="min-w-0 flex-1 text-start">
                                    <span @class(['block text-sm text-gray-900 dark:text-gray-100', 'font-semibold' => $notification->unread()])>{!! \App\Support\Symbols::leading($shown['title']) !!}</span>
                                    @if ($shown['body'] !== '')
                                        <span class="mt-0.5 block whitespace-pre-line text-sm text-gray-600 dark:text-gray-300">{{ \Illuminate\Support\Str::limit($shown['body'], 300) }}</span>
                                    @endif
                                    @php($lane = \App\Enums\NotificationCategory::fromValue($notification->data['category'] ?? null))
                                    <span class="mt-1 block text-xs text-gray-500 dark:text-gray-400" title="{{ $notification->created_at->format('d.m.Y H:i') }}">
                                        @if ($lane !== \App\Enums\NotificationCategory::General)<span class="me-1 font-medium text-gray-500 dark:text-gray-400">{{ $lane->icon() }} {{ $lane->label() }}</span>·@endif
                                        {{ $notification->created_at->diffForHumans() }}
                                    </span>
                                </button>
                                <span class="flex shrink-0 flex-col items-end">
                                <button type="button" wire:click="toggleRead('{{ $notification->id }}')" class="shrink-0 rounded-md px-2 py-1 text-xs text-gray-500 hover:bg-gray-100 dark:hover:bg-gray-700" title="{{ $notification->unread() ? __('Mark as read') : __('Mark as unread') }}" aria-label="{{ $notification->unread() ? __('Mark as read') : __('Mark as unread') }}">{{ $notification->unread() ? '✓' : '↺' }}</button>
                                @if ($pushed($notification))<button type="button" wire:click="less('{{ $notification->id }}')" class="min-h-8 px-2 text-xs text-gray-500 underline dark:text-gray-400">{{ __('Less of this') }}</button>@endif
                                </span>
                            </li>
                        @endforeach
                    </ul>
                </section>
            @empty
                <div class="rounded-2xl bg-white p-8 text-center shadow-xs dark:bg-gray-800">
                    <p class="text-3xl" aria-hidden="true">🔕</p>
                    <p class="mt-2 font-medium text-gray-900 dark:text-gray-100">{{ $unreadOnly ? __('Nothing unread.') : __('No notifications yet.') }}</p>
                    <p class="mt-1 text-sm text-gray-500 dark:text-gray-400">{{ __('Reminders, new tasks for you, budget warnings and price alerts appear here – also without push or e-mail.') }}</p>
                </div>
            @endforelse
        </div>
    </div>
</div>
