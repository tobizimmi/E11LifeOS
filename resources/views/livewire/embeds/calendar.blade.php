<?php

use App\Livewire\Concerns\InteractsWithHousehold;
use App\Support\CalendarEvents;
use App\Support\NoteMarkdown;
use App\Support\QuickCapture;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
use Livewire\Volt\Component;

/**
 * The next days of the calendar inside a page; what is due is added in place.
 */
new class extends Component
{
    use InteractsWithHousehold;

    #[Locked]
    public int $days = 14;

    public string $text = '';

    public string $day = '';

    public function mount(): void
    {
        $this->resolveHousehold();
        $this->day = today()->toDateString();
    }

    #[On('task-updated')]
    public function refreshAfterTaskChange(): void {}

    /**
     * "Dentist 3 pm" on the chosen day; a day in the text counts more.
     */
    public function add(): void
    {
        $this->validate(['text' => ['required', 'string', 'max:500'], 'day' => ['required', 'date_format:Y-m-d']]);
        $task = QuickCapture::task(Auth::user(), (int) $this->householdId, $this->text, $this->day);

        if (! $task) {
            $this->addError('text', __('Please enter a title.'));

            return;
        }

        $due = (string) $task->propertyValue($task->collection->systemProperty('due'));
        $this->reset('text');
        $this->dispatch('toast', message: __(':title added on :date.', ['title' => $task->title, 'date' => Carbon::parse($due)->translatedFormat('l, j. F').($task->due_time ? ', '.$task->due_time : '')]));
    }

    public function with(): array
    {
        $events = collect(CalendarEvents::between(Auth::user(), (int) $this->householdId, today(), today()->addDays($this->days - 1), array_keys(CalendarEvents::sources(Auth::user()))))->take(40);

        return ['groups' => $events->groupBy('date'), 'title' => NoteMarkdown::calendarTitle($this->days)];
    }
}; ?>

<section class="page-live">
    <div class="flex items-center justify-between gap-3 px-3 pt-3">
        <a href="{{ route('calendar.index') }}" wire:navigate class="min-w-0 truncate text-sm font-semibold text-gray-700 hover:underline dark:text-gray-200">📅 {{ $title }}</a>
    </div>
    <ul class="space-y-2 px-3 py-2 text-sm">
        @forelse ($groups as $date => $events)
            <li wire:key="embed-day-{{ $date }}" class="flex gap-3">
                <span class="w-20 shrink-0 py-1 font-medium text-gray-600 dark:text-gray-300">{{ \Illuminate\Support\Carbon::parse($date)->translatedFormat('D, d.m.') }}</span>
                <ul class="min-w-0 flex-1">
                    @foreach ($events as $event)
                        <li class="py-1">@if ($event['time'])<span class="tabular-nums text-gray-500 dark:text-gray-400">{{ $event['time'] }}</span> @endif<a href="{{ $event['url'] }}" @if ($event['task_id']) data-open-task="{{ $event['task_id'] }}" @endif class="break-words text-gray-900 hover:underline dark:text-gray-100">{{ $event['title'] }}</a></li>
                    @endforeach
                </ul>
            </li>
        @empty
            <li class="text-gray-500 dark:text-gray-400">{{ __('Nothing planned.') }}</li>
        @endforelse
    </ul>
    <form wire:submit="add" class="flex flex-wrap items-center gap-2 border-t border-gray-100 px-3 py-2 dark:border-gray-700">
        <input type="text" wire:model="text" maxlength="500" enterkeyhint="done" placeholder="{{ __('Add, e.g. “Dentist 3 pm”') }}" aria-label="{{ __('New appointment') }}" class="min-w-0 flex-1 basis-40 border-0 bg-transparent p-1 text-sm text-gray-900 placeholder:text-gray-400 focus:ring-0 dark:text-gray-100">
        <input type="date" wire:model="day" required aria-label="{{ __('Day') }}" class="rounded-full border-gray-300 py-1.5 text-sm dark:border-gray-600 dark:bg-gray-900 dark:text-gray-100">
        <button type="submit" class="shrink-0 rounded-full p-2 text-indigo-600 hover:bg-indigo-50 dark:text-indigo-400 dark:hover:bg-gray-700" aria-label="{{ __('Add') }}"><x-icon name="plus" class="h-5 w-5" /></button>
        <x-input-error :messages="[...$errors->get('text'), ...$errors->get('day')]" class="basis-full" />
    </form>
</section>
