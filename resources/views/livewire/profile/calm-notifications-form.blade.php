<?php

use App\Support\NotificationTopics;
use Illuminate\Support\Facades\Auth;
use Livewire\Volt\Component;

/**
 * Fixed times for everything that can wait, and how each topic may be heard.
 */
new class extends Component
{
    public bool $bundled = false;

    /** @var list<string> hours; "" for none */
    public array $times = ['8', '13', '18'];

    public ?string $status = null;

    public function mount(): void
    {
        $times = NotificationTopics::times(Auth::user());
        $this->bundled = $times !== [];

        if ($times !== []) {
            $this->times = array_pad(array_map(strval(...), $times), 3, '');
        }
    }

    public function save(): void
    {
        $data = $this->validate(['bundled' => ['boolean'], 'times' => ['array', 'size:3'], 'times.*' => ['nullable', 'integer', 'between:0,23']]);
        $times = array_map(intval(...), array_filter($data['times'], fn ($hour): bool => $hour !== null && $hour !== ''));

        if ($data['bundled'] && $times === []) {
            $this->addError('times', __('Choose at least one time.'));

            return;
        }

        NotificationTopics::saveTimes(Auth::user(), $data['bundled'] ? array_values($times) : []);
        $this->status = __('Saved.');
    }

    public function setLevel(string $topic, string $level): void
    {
        NotificationTopics::save(Auth::user(), [$topic => $level]);
        $this->status = __('Saved.');
    }

    public function with(): array
    {
        $user = Auth::user();

        return ['topics' => array_map(fn (array $topic, string $key): array => $topic + ['key' => $key, 'level' => NotificationTopics::level($user, $key)], NotificationTopics::topics(), array_keys(NotificationTopics::topics()))];
    }
}; ?>

@php($select = 'rounded-lg border-gray-300 text-sm dark:border-gray-700 dark:bg-gray-900 dark:text-gray-200')
<section id="calm">
    <h2 class="text-lg font-medium text-gray-900 dark:text-gray-100">{{ __('Fewer interruptions') }}</h2>
    <p class="mt-1 text-sm text-gray-600 dark:text-gray-400">{{ __('What can wait arrives as one push at your times. Medication, reminders with a time, price alerts and questions of your home still come at once.') }}</p>
    <form wire:submit="save" class="mt-4 space-y-3 text-sm text-gray-700 dark:text-gray-300">
        <label class="flex min-h-10 items-center gap-2"><input type="checkbox" wire:model.live="bundled" class="rounded-sm border-gray-300 text-indigo-600 dark:border-gray-600 dark:bg-gray-900"> {{ __('Collect and deliver at fixed times') }}</label>
        @if ($bundled)
            <div class="flex flex-wrap items-center gap-2">
                @foreach ([0, 1, 2] as $place)
                    <select wire:model="times.{{ $place }}" class="{{ $select }}" aria-label="{{ __('Time :number', ['number' => $place + 1]) }}">
                        <option value="">–</option>
                        @for ($hour = 5; $hour < 24; $hour++)<option value="{{ $hour }}">{{ sprintf('%02d:00', $hour) }}</option>@endfor
                    </select>
                @endforeach
            </div>
        @endif
        <x-input-error :messages="$errors->get('times')" />
        <x-primary-button type="submit">{{ __('Save') }}</x-primary-button>
    </form>

    <h3 class="mt-6 font-medium text-gray-900 dark:text-gray-100">{{ __('By topic') }}</h3>
    <ul class="mt-2 divide-y divide-gray-100 text-sm dark:divide-gray-700">
        @foreach ($topics as $topic)
            <li class="flex flex-wrap items-center gap-x-3 gap-y-1 py-2" wire:key="topic-{{ $topic['key'] }}">
                <span class="min-w-0 flex-1 basis-40 text-gray-800 dark:text-gray-200">{{ $topic['label'] }}</span>
                <select wire:change="setLevel('{{ $topic['key'] }}', $event.target.value)" class="{{ $select }}" aria-label="{{ $topic['label'] }}">
                    @foreach ([NotificationTopics::ALL => __('Push'), NotificationTopics::NOW => __('Push, always at once'), NotificationTopics::BELL => __('Only in the app'), NotificationTopics::OFF => __('Off')] as $level => $label)
                        @continue($level === NotificationTopics::OFF && $topic['key'] === 'emergency')
                        <option value="{{ $level }}" @selected($topic['level'] === $level)>{{ $label }}</option>
                    @endforeach
                </select>
            </li>
        @endforeach
    </ul>
    @if ($status)<p class="mt-2 text-sm text-gray-700 dark:text-gray-300" role="status">{{ $status }}</p>@endif
</section>
