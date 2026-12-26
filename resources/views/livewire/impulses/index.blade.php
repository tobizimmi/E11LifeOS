<?php

use App\Livewire\Concerns\InteractsWithHousehold;
use App\Support\Birkenbihl;
use Illuminate\Support\Str;
use Livewire\Attributes\Layout;
use Livewire\Volt\Component;

/**
 * Learning area with short impulses in the spirit of Vera F. Birkenbihl's publicly known methods
 * ("gehirn-gerechtes Lernen"). Personal: each member marks impulses as read or kept. Today's impulse
 * is highlighted and also shown on the dashboard.
 */
new #[Layout('layouts.app')] class extends Component
{
    use InteractsWithHousehold;

    public bool $onlyKept = false;

    public string $newNote = '';

    private const MAX_NOTES = 50;

    protected function requiresHousehold(): bool
    {
        return false;
    }

    /**
     * Stores a patch into the user's focus_data (shared store for the whole focus area).
     *
     * @param  array<string, mixed>  $patch
     */
    private function saveFocus(array $patch): void
    {
        $user = $this->currentUser();
        $user->forceFill(['focus_data' => [...($user->focus_data ?? []), ...$patch]])->save();
    }

    /**
     * Marks (or unmarks) today's impulse as seen; drives the learning streak.
     */
    public function toggleSeenToday(): void
    {
        $data = $this->currentUser()->focus_data ?? [];
        $log = array_values(array_filter((array) ($data['impulse_log'] ?? []), 'is_string'));
        $today = now()->toDateString();

        $log = in_array($today, $log, true)
            ? array_values(array_diff($log, [$today]))
            : array_slice([...$log, $today], -120);

        $this->saveFocus(['impulse_log' => $log]);
    }

    /**
     * Consecutive days (ending today or yesterday) the impulse was marked seen.
     *
     * @param  array<int, string>  $log
     */
    private function streak(array $log): int
    {
        $seen = array_flip($log);
        $cursor = now()->startOfDay();

        if (! isset($seen[$cursor->toDateString()])) {
            $cursor->subDay();
        }

        $streak = 0;

        while (isset($seen[$cursor->toDateString()])) {
            $streak++;
            $cursor->subDay();
        }

        return $streak;
    }

    public function addNote(): void
    {
        $text = trim($this->newNote);
        $data = $this->currentUser()->focus_data ?? [];
        $notes = array_values(array_filter((array) ($data['notes'] ?? []), 'is_array'));

        if ($text === '' || count($notes) >= self::MAX_NOTES) {
            $this->reset('newNote');

            return;
        }

        $notes[] = ['id' => (string) Str::random(8), 'text' => mb_substr($text, 0, 2000), 'created' => now()->toDateString()];
        $this->saveFocus(['notes' => $notes]);
        $this->reset('newNote');
    }

    public function toggleReminder(): void
    {
        $data = $this->currentUser()->focus_data ?? [];
        $this->saveFocus(['impulse_reminder' => ! (bool) ($data['impulse_reminder'] ?? false)]);
    }

    public function removeNote(string $id): void
    {
        $data = $this->currentUser()->focus_data ?? [];
        $notes = array_values(array_filter(
            (array) ($data['notes'] ?? []),
            fn ($note) => is_array($note) && ($note['id'] ?? null) !== $id,
        ));

        $this->saveFocus(['notes' => $notes]);
    }

    /**
     * @return array<int, string>
     */
    private function listOf(string $kind): array
    {
        $data = $this->currentUser()->focus_data ?? [];

        return array_values(array_filter((array) ($data[$kind] ?? []), 'is_string'));
    }

    private function toggle(string $kind, string $key): void
    {
        if (Birkenbihl::method($key) === null) {
            return;
        }

        $user = $this->currentUser();
        $data = $user->focus_data ?? [];
        $current = array_values(array_filter((array) ($data[$kind] ?? []), 'is_string'));
        $data[$kind] = in_array($key, $current, true)
            ? array_values(array_diff($current, [$key]))
            : [...$current, $key];

        $user->forceFill(['focus_data' => $data])->save();
    }

    public function toggleRead(string $key): void
    {
        $this->toggle('read', $key);
    }

    public function toggleKept(string $key): void
    {
        $this->toggle('kept', $key);
    }

    /**
     * @return array<string, mixed>
     */
    public function with(): array
    {
        $kept = $this->listOf('kept');
        $methods = collect(Birkenbihl::methods());
        $data = $this->currentUser()->focus_data ?? [];
        $log = array_values(array_filter((array) ($data['impulse_log'] ?? []), 'is_string'));

        return [
            'methods' => ($this->onlyKept ? $methods->filter(fn (array $method) => in_array($method['key'], $kept, true)) : $methods)->values(),
            'today' => Birkenbihl::impulseFor(now()),
            'read' => $this->listOf('read'),
            'kept' => $kept,
            'keptCount' => count($kept),
            'seenToday' => in_array(now()->toDateString(), $log, true),
            'streak' => $this->streak($log),
            'notes' => array_reverse(array_values(array_filter((array) ($data['notes'] ?? []), 'is_array'))),
            'reminderOn' => (bool) ($data['impulse_reminder'] ?? false),
            'readCount' => count($this->listOf('read')),
            'methodCount' => $methods->count(),
        ];
    }
}; ?>

<div>
    <x-slot name="header">
        <h2 class="font-semibold text-xl text-gray-800 dark:text-gray-200 leading-tight">💡 {{ __('Impulses (Birkenbihl)') }}</h2>
    </x-slot>

    <div class="mx-auto max-w-3xl space-y-5 p-4 sm:p-6">
        <x-focus-way module="impulses" />
        @php($intro = \App\Support\Birkenbihl::intro())
        <details class="group rounded-2xl bg-white p-4 shadow-xs dark:bg-gray-800">
            <summary class="flex cursor-pointer items-center justify-between text-sm font-medium text-gray-800 marker:content-none dark:text-gray-100">
                <span>ℹ️ {{ $intro['title'] }}</span>
                <span class="text-gray-500 dark:text-gray-400 transition group-open:rotate-180" aria-hidden="true">⌄</span>
            </summary>
            <p class="mt-2 text-sm leading-relaxed text-gray-600 dark:text-gray-300">{{ $intro['body'] }}</p>
        </details>

        {{-- Today's impulse --}}
        <section class="rounded-2xl bg-gradient-to-br from-indigo-500 to-violet-600 p-5 text-white shadow-xs">
            <div class="flex items-start justify-between gap-3">
                <p class="text-xs font-semibold uppercase tracking-wide text-indigo-100">{{ __('Today\'s impulse') }}</p>
                @if ($streak > 0)
                    <span class="shrink-0 rounded-full bg-white/20 px-2.5 py-0.5 text-xs font-semibold">🔥 {{ trans_choice(':count day|:count days', $streak) }}</span>
                @endif
            </div>
            <h3 class="mt-1 text-lg font-semibold">{{ $today['icon'] }} {{ $today['title'] }}</h3>
            <p class="mt-1 text-sm text-indigo-50">{{ $today['tip'] }}</p>
            <button type="button" wire:click="toggleSeenToday" @class(['mt-3 rounded-lg px-3 py-1.5 text-sm font-medium transition', 'bg-white text-indigo-700' => $seenToday, 'bg-white/15 text-white hover:bg-white/25' => ! $seenToday])>
                {{ $seenToday ? '✓ '.__('Done today') : __('Mark as done today') }}
            </button>
        </section>

        {{-- Progress, reminder & exercises --}}
        <section class="rounded-2xl bg-white p-4 shadow-xs dark:bg-gray-800">
            <div class="grid grid-cols-3 gap-2 text-center">
                <div class="rounded-xl bg-gray-50 py-2 dark:bg-gray-900/40">
                    <p class="text-lg font-semibold text-gray-900 dark:text-gray-100">{{ $readCount }}/{{ $methodCount }}</p>
                    <p class="text-xs text-gray-500 dark:text-gray-400">{{ __('Read') }}</p>
                </div>
                <div class="rounded-xl bg-gray-50 py-2 dark:bg-gray-900/40">
                    <p class="text-lg font-semibold text-gray-900 dark:text-gray-100">{{ $keptCount }}</p>
                    <p class="text-xs text-gray-500 dark:text-gray-400">{{ __('Kept') }}</p>
                </div>
                <div class="rounded-xl bg-gray-50 py-2 dark:bg-gray-900/40">
                    <p class="text-lg font-semibold text-gray-900 dark:text-gray-100">🔥 {{ $streak }}</p>
                    <p class="text-xs text-gray-500 dark:text-gray-400">{{ __('Day streak') }}</p>
                </div>
            </div>
            <div class="mt-3 flex flex-wrap items-center justify-between gap-2 border-t border-gray-100 pt-3 dark:border-gray-700">
                <a href="{{ route('learn-tools.index') }}" wire:navigate class="rounded-lg bg-indigo-50 px-3 py-1.5 text-sm font-medium text-indigo-700 hover:bg-indigo-100 dark:bg-indigo-900/40 dark:text-indigo-200">🛠️ {{ __('Practice exercises') }}</a>
                <button type="button" wire:click="toggleReminder" @class(['rounded-lg px-3 py-1.5 text-sm', 'bg-emerald-100 text-emerald-800 dark:bg-emerald-900/40 dark:text-emerald-200' => $reminderOn, 'text-gray-600 ring-1 ring-gray-300 hover:bg-gray-50 dark:text-gray-300 dark:ring-gray-600' => ! $reminderOn])>
                    {{ $reminderOn ? '🔔 '.__('Daily reminder on') : '🔕 '.__('Remind me daily') }}
                </button>
            </div>
        </section>

        <div class="flex items-center justify-between">
            <h3 class="text-sm font-semibold uppercase tracking-wide text-gray-500 dark:text-gray-400">{{ __('All impulses') }}</h3>
            @if ($keptCount > 0 || $onlyKept)
                <button type="button" wire:click="$toggle('onlyKept')" class="text-sm text-indigo-600 hover:underline dark:text-indigo-400">{{ $onlyKept ? __('Show all') : __('Only kept (:count)', ['count' => $keptCount]) }}</button>
            @endif
        </div>

        <div class="space-y-2">
            @forelse ($methods as $method)
                @php($diagram = \App\Support\Birkenbihl::diagram($method['key']))
                @php($extras = \App\Support\Birkenbihl::extras($method['key']))
                <div class="rounded-2xl bg-white p-4 shadow-xs dark:bg-gray-800" wire:key="m-{{ $method['key'] }}" x-data="{ open: false }">
                    <div class="flex items-start gap-3">
                        <span class="text-2xl" aria-hidden="true">{{ $method['icon'] }}</span>
                        <div class="min-w-0 flex-1">
                            <h4 @class(['font-medium text-gray-900 dark:text-gray-100', 'line-through opacity-60' => in_array($method['key'], $read, true)])>{{ $method['title'] }}</h4>
                            <p class="mt-0.5 text-sm text-gray-600 dark:text-gray-300">{{ $method['summary'] }}</p>
                            <p class="mt-1.5 text-sm font-medium text-indigo-700 dark:text-indigo-300">💡 {{ $method['tip'] }}</p>
                        </div>
                    </div>

                    {{-- Deep-dive: longer explanation, exercise and a diagram --}}
                    <div x-show="open" x-collapse x-cloak class="mt-3 space-y-3 border-t border-gray-100 pt-3 dark:border-gray-700">
                        <p class="text-sm leading-relaxed text-gray-700 dark:text-gray-200">{{ $method['detail'] }}</p>
                        <div class="rounded-xl bg-indigo-50 p-3 dark:bg-indigo-900/30">
                            <p class="text-xs font-semibold uppercase tracking-wide text-indigo-500 dark:text-indigo-300">{{ __('Try it') }}</p>
                            <p class="mt-1 text-sm text-indigo-900 dark:text-indigo-100">{{ $method['practice'] }}</p>
                        </div>
                        @if ($extras)
                            <div class="grid gap-2 sm:grid-cols-2">
                                <div class="rounded-xl bg-emerald-50 p-3 dark:bg-emerald-900/20">
                                    <p class="text-xs font-semibold uppercase tracking-wide text-emerald-600 dark:text-emerald-300">✅ {{ __('Example') }}</p>
                                    <p class="mt-1 text-sm text-emerald-900 dark:text-emerald-100">{{ $extras['example'] }}</p>
                                </div>
                                <div class="rounded-xl bg-amber-50 p-3 dark:bg-amber-900/20">
                                    <p class="text-xs font-semibold uppercase tracking-wide text-amber-600 dark:text-amber-300">⚠️ {{ __('Common mistake') }}</p>
                                    <p class="mt-1 text-sm text-amber-900 dark:text-amber-100">{{ $extras['pitfall'] }}</p>
                                </div>
                            </div>
                        @endif
                        @if ($diagram)
                            <div class="rounded-xl border border-gray-100 bg-gray-50/60 p-3 text-indigo-600 dark:border-gray-700 dark:bg-gray-900/40 dark:text-indigo-300">
                                {!! $diagram !!}
                            </div>
                        @endif
                    </div>

                    <div class="mt-3 flex flex-wrap items-center gap-2 border-t border-gray-100 pt-3 dark:border-gray-700">
                        <button type="button" @click="open = ! open" class="flex items-center gap-1 rounded-lg px-3 py-1.5 text-sm font-medium text-indigo-600 ring-1 ring-indigo-200 hover:bg-indigo-50 dark:text-indigo-300 dark:ring-indigo-800 dark:hover:bg-indigo-900/30">
                            <span x-text="open ? '{{ __('Show less') }}' : '{{ __('Learn more') }}'"></span>
                            <span x-show="! open" aria-hidden="true">↓</span>
                            <span x-show="open" aria-hidden="true">↑</span>
                        </button>
                        <button type="button" wire:click="toggleKept('{{ $method['key'] }}')" @class(['rounded-lg px-3 py-1.5 text-sm', 'bg-amber-100 text-amber-800 dark:bg-amber-900/40 dark:text-amber-200' => in_array($method['key'], $kept, true), 'text-gray-600 ring-1 ring-gray-300 hover:bg-gray-50 dark:text-gray-300 dark:ring-gray-600 dark:hover:bg-gray-700' => ! in_array($method['key'], $kept, true)])>{{ in_array($method['key'], $kept, true) ? '★ '.__('Kept') : '☆ '.__('Keep') }}</button>
                        <button type="button" wire:click="toggleRead('{{ $method['key'] }}')" @class(['rounded-lg px-3 py-1.5 text-sm', 'bg-emerald-100 text-emerald-800 dark:bg-emerald-900/40 dark:text-emerald-200' => in_array($method['key'], $read, true), 'text-gray-600 ring-1 ring-gray-300 hover:bg-gray-50 dark:text-gray-300 dark:ring-gray-600 dark:hover:bg-gray-700' => ! in_array($method['key'], $read, true)])>{{ in_array($method['key'], $read, true) ? '✓ '.__('Read') : __('Mark as read') }}</button>
                    </div>
                </div>
            @empty
                <p class="rounded-2xl bg-white p-5 text-sm text-gray-500 shadow-xs dark:bg-gray-800 dark:text-gray-400">{{ __('Nothing kept yet – tap "Keep" on an impulse to collect your favourites here.') }}</p>
            @endforelse
        </div>

        {{-- My own notes --}}
        <section class="rounded-2xl bg-white p-4 shadow-xs dark:bg-gray-800">
            <h3 class="text-sm font-semibold uppercase tracking-wide text-gray-500 dark:text-gray-400">📝 {{ __('My notes') }}</h3>
            <p class="mt-0.5 text-xs text-gray-500 dark:text-gray-400">{{ __('Your own insights, methods and reminders for learning.') }}</p>

            <form wire:submit="addNote" class="mt-3 flex items-start gap-2">
                <textarea wire:model="newNote" rows="2" maxlength="2000" placeholder="{{ __('Write down what you want to remember …') }}" class="min-w-0 flex-1 rounded-lg border-gray-300 text-sm dark:border-gray-600 dark:bg-gray-900 dark:text-gray-100"></textarea>
                <button type="submit" class="shrink-0 rounded-lg bg-indigo-600 px-3 py-2 text-sm font-medium text-white hover:bg-indigo-700">{{ __('Add') }}</button>
            </form>

            @if ($notes !== [])
                <ul class="mt-3 space-y-2">
                    @foreach ($notes as $note)
                        <li wire:key="note-{{ $note['id'] }}" class="group flex items-start gap-2 rounded-xl bg-gray-50 p-3 dark:bg-gray-900/40">
                            <div class="min-w-0 flex-1">
                                <p class="whitespace-pre-line break-words text-sm text-gray-800 dark:text-gray-100">{{ $note['text'] }}</p>
                                @if (! empty($note['created']))
                                    <p class="mt-1 text-xs text-gray-500 dark:text-gray-400">{{ \Illuminate\Support\Carbon::parse($note['created'])->format('d.m.Y') }}</p>
                                @endif
                            </div>
                            <button type="button" wire:click="removeNote('{{ $note['id'] }}')" class="shrink-0 text-gray-500 dark:text-gray-400 hover:text-red-600 sm:opacity-0 sm:group-hover:opacity-100" aria-label="{{ __('Remove') }}">×</button>
                        </li>
                    @endforeach
                </ul>
            @endif
        </section>

        <p class="text-xs text-gray-500 dark:text-gray-400">{{ __('Based on the approaches of Vera F. Birkenbihl. Original summaries for learning purposes.') }}</p>
    </div>
</div>
