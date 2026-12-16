<?php

use App\Livewire\Concerns\InteractsWithHousehold;
use App\Models\FocusEntry;
use App\Models\Habit;
use App\Models\JournalEntry;
use App\Models\OdysseyPlan;
use App\Models\ReflectionEntry;
use App\Support\Birkenbihl;
use App\Support\Life\HabitTracker;
use Livewire\Attributes\Layout;
use Livewire\Volt\Component;

/**
 * The "Focus & future" overview: today's impulse, next goal steps, today's habits and time boxing,
 * recent journal entries and the member's personal values / guiding principles – all in one place.
 */
new #[Layout('layouts.app')] class extends Component
{
    use InteractsWithHousehold;

    public string $newValue = '';

    private const MAX_VALUES = 12;

    /**
     * @return list<string>
     */
    private function values(): array
    {
        $data = $this->currentUser()->focus_data ?? [];

        return array_values(array_filter((array) ($data['values'] ?? []), 'is_string'));
    }

    public function addValue(): void
    {
        $value = mb_substr(trim($this->newValue), 0, 120);

        if ($value === '') {
            return;
        }

        $user = $this->currentUser();
        $values = $this->values();

        if (! in_array($value, $values, true) && count($values) < self::MAX_VALUES) {
            $data = $user->focus_data ?? [];
            $data['values'] = [...$values, $value];
            $user->forceFill(['focus_data' => $data])->save();
        }

        $this->reset('newValue');
    }

    public function removeValue(int $index): void
    {
        $user = $this->currentUser();
        $values = $this->values();
        unset($values[$index]);

        $data = $user->focus_data ?? [];
        $data['values'] = array_values($values);
        $user->forceFill(['focus_data' => $data])->save();
    }

    /**
     * @return array<string, mixed>
     */
    public function with(): array
    {
        $user = $this->currentUser();

        $habits = HabitTracker::active($user)->filter(fn (Habit $habit) => $habit->isDueOn(today()));
        $logs = HabitTracker::logs($habits);
        $habitRows = $habits->map(fn (Habit $habit) => [
            'name' => $habit->name,
            'icon' => $habit->icon,
            'done' => $habit->isFulfilledBy($logs[$habit->id][today()->toDateString()] ?? 0),
        ])->values();

        return [
            'impulse' => Birkenbihl::impulseFor(now()),
            'odysseySteps' => OdysseyPlan::where('user_id', $user->id)->get()
                ->filter(fn (OdysseyPlan $plan) => trim((string) $plan->next_step) !== '')
                ->map(fn (OdysseyPlan $plan) => ['label' => OdysseyPlan::variants()[$plan->variant]['label'] ?? $plan->variant, 'step' => (string) $plan->next_step])
                ->values(),
            'habitRows' => $habitRows,
            'habitsDone' => $habitRows->where('done', true)->count(),
            'focusToday' => FocusEntry::where('user_id', $user->id)->whereDate('date', today()->toDateString())
                ->where(fn ($query) => $query->where('is_mit', true)->orWhereNotNull('start_minute'))
                ->orderByRaw('start_minute is null')->orderBy('start_minute')->orderBy('position')->get(),
            'journalRecent' => JournalEntry::where('user_id', $user->id)->orderByDesc('date')->limit(3)->get(),
            'values' => $this->values(),
            'reflectionRecent' => ReflectionEntry::query()->forUser($user)
                ->whereIn('kind', [ReflectionEntry::KIND_AUFREGER, ReflectionEntry::KIND_GRATITUDE, ReflectionEntry::KIND_RETRO, ReflectionEntry::KIND_ABC])
                ->latest()->limit(5)->get(),
        ];
    }
}; ?>

@php($card = 'rounded-2xl bg-white p-5 shadow-xs dark:bg-gray-800')

<div>
    <x-slot name="header">
        <h2 class="font-semibold text-xl text-gray-800 dark:text-gray-200 leading-tight">🧭 {{ __('Focus overview') }}</h2>
    </x-slot>

    <div class="mx-auto max-w-3xl space-y-4 p-4 sm:p-6">
        {{-- Impulse --}}
        <a href="{{ route('impulses.index') }}" wire:navigate class="block rounded-2xl bg-gradient-to-br from-indigo-500 to-violet-600 p-5 text-white shadow-xs">
            <p class="text-xs font-semibold uppercase tracking-wide text-indigo-100">💡 {{ __('Today\'s impulse') }}</p>
            <h3 class="mt-1 font-semibold">{{ $impulse['icon'] }} {{ $impulse['title'] }}</h3>
            <p class="mt-0.5 text-sm text-indigo-50">{{ $impulse['tip'] }}</p>
        </a>

        <div class="grid gap-4 sm:grid-cols-2">
            {{-- Next goal steps --}}
            <section class="{{ $card }}">
                <div class="flex items-center justify-between">
                    <h3 class="font-semibold text-gray-900 dark:text-gray-100">🎯 {{ __('Next steps') }}</h3>
                    <a href="{{ route('odyssey.index') }}" wire:navigate class="text-xs text-indigo-600 hover:underline dark:text-indigo-400">{{ __('Goals') }} →</a>
                </div>
                <ul class="mt-2 space-y-1 text-sm">
                    @forelse ($odysseySteps as $step)
                        <li class="text-gray-700 dark:text-gray-300"><span class="text-gray-400">{{ $step['label'] }}:</span> {{ $step['step'] }}</li>
                    @empty
                        <li class="text-gray-500 dark:text-gray-400">{{ __('No next step set. Define one in your goal plan.') }}</li>
                    @endforelse
                </ul>
            </section>

            {{-- Habits today --}}
            <section class="{{ $card }}">
                <div class="flex items-center justify-between">
                    <h3 class="font-semibold text-gray-900 dark:text-gray-100">🔥 {{ __('Routine today') }}</h3>
                    <a href="{{ route('routine.index') }}" wire:navigate class="text-xs text-indigo-600 hover:underline dark:text-indigo-400">{{ __('Routine') }} →</a>
                </div>
                @if ($habitRows->isNotEmpty())
                    <p class="mt-1 text-sm text-gray-500 dark:text-gray-400">{{ __(':done of :total done', ['done' => $habitsDone, 'total' => $habitRows->count()]) }}</p>
                    <ul class="mt-2 space-y-1 text-sm">
                        @foreach ($habitRows as $row)
                            <li @class(['text-gray-700 dark:text-gray-300', 'line-through text-gray-400' => $row['done']])>{{ $row['done'] ? '✓' : '○' }} {{ $row['icon'] }} {{ $row['name'] }}</li>
                        @endforeach
                    </ul>
                @else
                    <p class="mt-2 text-sm text-gray-500 dark:text-gray-400">{{ __('No habits for today.') }}</p>
                @endif
            </section>

            {{-- Time boxing today --}}
            <section class="{{ $card }}">
                <div class="flex items-center justify-between">
                    <h3 class="font-semibold text-gray-900 dark:text-gray-100">⏱️ {{ __('Today\'s focus') }}</h3>
                    <a href="{{ route('focus.index') }}" wire:navigate class="text-xs text-indigo-600 hover:underline dark:text-indigo-400">{{ __('Time boxing') }} →</a>
                </div>
                <ul class="mt-2 space-y-1 text-sm">
                    @forelse ($focusToday as $entry)
                        <li @class(['text-gray-700 dark:text-gray-300', 'line-through text-gray-400' => $entry->done])>{{ $entry->is_mit ? '⭐' : '•' }} {{ $entry->title }}</li>
                    @empty
                        <li class="text-gray-500 dark:text-gray-400">{{ __('Nothing planned yet for today.') }}</li>
                    @endforelse
                </ul>
            </section>

            {{-- Recent journal --}}
            <section class="{{ $card }}">
                <div class="flex items-center justify-between">
                    <h3 class="font-semibold text-gray-900 dark:text-gray-100">📔 {{ __('Journal') }}</h3>
                    <a href="{{ route('journal.index') }}" wire:navigate class="text-xs text-indigo-600 hover:underline dark:text-indigo-400">{{ __('Open') }} →</a>
                </div>
                <ul class="mt-2 space-y-1 text-sm">
                    @forelse ($journalRecent as $entry)
                        <li class="text-gray-700 dark:text-gray-300">{{ $entry->date?->isoFormat('dd, DD.MM.') }} @if ($entry->mood)· {{ ['😔','😕','😐','🙂','😄'][$entry->mood - 1] ?? '' }}@endif</li>
                    @empty
                        <li class="text-gray-500 dark:text-gray-400">{{ __('No entries yet.') }}</li>
                    @endforelse
                </ul>
            </section>
        </div>

        {{-- Recent reflections --}}
        <section class="{{ $card }}">
            <div class="flex items-center justify-between">
                <h3 class="font-semibold text-gray-900 dark:text-gray-100">🪞 {{ __('Recent reflections') }}</h3>
                <a href="{{ route('reflect.index') }}" wire:navigate class="text-xs text-indigo-600 hover:underline dark:text-indigo-400">{{ __('Open') }} →</a>
            </div>
            <ul class="mt-2 space-y-1.5 text-sm">
                @forelse ($reflectionRecent as $entry)
                    @php($badge = $entry->badge())
                    <li class="flex items-baseline gap-2">
                        <span class="shrink-0" aria-hidden="true">{{ $badge['icon'] }}</span>
                        <span class="min-w-0 flex-1 truncate text-gray-700 dark:text-gray-300"><span class="text-gray-400">{{ $badge['label'] }}:</span> {{ $entry->title ?: '—' }}</span>
                        <span class="shrink-0 text-xs text-gray-400 dark:text-gray-500">{{ $entry->created_at?->isoFormat('DD.MM.') }}</span>
                    </li>
                @empty
                    <li class="text-gray-500 dark:text-gray-400">{{ __('No reflections yet – start with a trigger or three good things.') }}</li>
                @endforelse
            </ul>
        </section>

        {{-- Values & guiding principles --}}
        <section class="{{ $card }}">
            <h3 class="font-semibold text-gray-900 dark:text-gray-100">🧭 {{ __('Values & guiding principles') }}</h3>
            <p class="mt-0.5 text-sm text-gray-500 dark:text-gray-400">{{ __('What matters to you – your compass for decisions.') }}</p>
            <div class="mt-3 flex flex-wrap gap-2">
                @forelse ($values as $index => $value)
                    <span class="group inline-flex items-center gap-1.5 rounded-full bg-indigo-50 px-3 py-1 text-sm text-indigo-800 dark:bg-indigo-900/40 dark:text-indigo-200" wire:key="val-{{ $index }}">
                        {{ $value }}
                        <button type="button" wire:click="removeValue({{ $index }})" class="text-indigo-400 hover:text-red-600" aria-label="{{ __('Remove') }}">✕</button>
                    </span>
                @empty
                    <p class="text-sm text-gray-400">{{ __('No values yet – add what you want to stand for.') }}</p>
                @endforelse
            </div>
            <form wire:submit="addValue" class="mt-3 flex gap-2">
                <input type="text" wire:model="newValue" maxlength="120" class="min-w-0 flex-1 rounded-lg border-gray-300 text-sm dark:border-gray-700 dark:bg-gray-900 dark:text-gray-200" placeholder="{{ __('e.g. honesty, health, family …') }}">
                <x-secondary-button type="submit">+ {{ __('Add') }}</x-secondary-button>
            </form>
        </section>

        <div class="flex flex-wrap gap-2 text-sm">
            <a href="{{ route('reflect.index') }}" wire:navigate class="rounded-lg px-3 py-1.5 text-indigo-600 ring-1 ring-indigo-200 hover:bg-indigo-50 dark:text-indigo-300 dark:ring-indigo-800 dark:hover:bg-indigo-900/30">🪞 {{ __('Reflection') }}</a>
            <a href="{{ route('mandala.index') }}" wire:navigate class="rounded-lg px-3 py-1.5 text-indigo-600 ring-1 ring-indigo-200 hover:bg-indigo-50 dark:text-indigo-300 dark:ring-indigo-800 dark:hover:bg-indigo-900/30">🎯 {{ __('Goal plan (Mandala)') }}</a>
        </div>
    </div>
</div>
