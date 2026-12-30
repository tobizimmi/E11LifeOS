<?php

use App\Livewire\Concerns\DeletesWithUndo;
use App\Livewire\Concerns\InteractsWithHousehold;
use App\Models\Contact;
use App\Models\ContactNote;
use App\Models\Item;
use App\Support\People\PersonNotes;
use App\Support\People\PersonOverview;
use App\Support\Security\Vault;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Locked;
use Livewire\Volt\Component;

/**
 * What not to forget about a person, everything that was between you, and what comes next.
 */
new class extends Component
{
    use DeletesWithUndo, InteractsWithHousehold;

    #[Locked]
    public int $contactId;

    public string $filter = '';

    public int $shown = 15;

    public bool $writing = false;

    #[Locked]
    public ?int $noteId = null;

    /**
     * @var array{kind: string, direction: string, body: string, happened_at: string, pinned: bool, on_call: bool, confidential: bool, shared: bool, remind_on: string, done: bool}
     */
    public array $note = ['kind' => 'note', 'direction' => '', 'body' => '', 'happened_at' => '', 'pinned' => false, 'on_call' => false, 'confidential' => false, 'shared' => false, 'remind_on' => '', 'done' => false];

    /** The note that becomes a task or a gift idea. */
    #[Locked]
    public ?int $turningId = null;

    public string $turnInto = 'task';

    public string $turnTitle = '';

    public string $turnDue = '';

    public function mount(): void
    {
        $this->resolveHousehold();
        $this->person();
    }

    private function person(): Contact
    {
        return Contact::query()->visibleTo($this->currentUser(), (int) $this->householdId)->find($this->contactId) ?? abort(404);
    }

    public function write(string $kind = 'note', bool $pinned = false): void
    {
        abort_unless(in_array($kind, ContactNote::KINDS, true), 404);

        $this->reset('note', 'noteId', 'turningId');
        $this->resetValidation();
        $this->note = [...$this->note, 'kind' => $kind, 'direction' => $kind === ContactNote::CALL ? 'in' : '', 'happened_at' => now()->format('Y-m-d\TH:i'), 'pinned' => $pinned];
        $this->writing = true;
    }

    public function edit(int $id): void
    {
        $note = PersonNotes::own(Auth::user(), (int) $this->householdId, $id);

        if ($note->confidential) {
            Vault::demand(Auth::user());
        }

        $this->resetValidation();
        $this->turningId = null;
        $this->noteId = $note->id;
        $this->note = [
            'kind' => $note->kind, 'direction' => (string) $note->direction, 'body' => (string) $note->body, 'happened_at' => $note->happened_at->format('Y-m-d\TH:i'), 'pinned' => $note->pinned,
            'on_call' => $note->on_call, 'confidential' => $note->confidential, 'shared' => $note->visibility === Item::VISIBILITY_SHARED, 'remind_on' => (string) $note->remind_on?->toDateString(), 'done' => $note->done_at !== null,
        ];
        $this->writing = true;
    }

    public function save(): void
    {
        $data = $this->validate(collect(PersonNotes::rules())->mapWithKeys(fn (array $rules, string $field) => ['note.'.$field => $field === 'body' && $this->note['kind'] === ContactNote::NOTE ? ['required', 'string', 'max:10000'] : $rules])->all(), attributes: ['note.body' => __('Text')])['note'];
        $data = array_map(fn (mixed $value): mixed => $value === '' ? null : $value, $data);
        $data['direction'] = $data['kind'] === ContactNote::CALL ? $data['direction'] : null;

        PersonNotes::save($this->person(), Auth::user(), $data, $this->noteId ? PersonNotes::own(Auth::user(), (int) $this->householdId, $this->noteId) : null);

        $this->closeForm();
        $this->dispatch('person-changed');
    }

    public function closeForm(): void
    {
        $this->reset('writing', 'noteId', 'note');
    }

    public function toggleDone(int $id): void
    {
        $note = PersonNotes::own(Auth::user(), (int) $this->householdId, $id);
        $note->update(['done_at' => $note->done_at ? null : now()]);
    }

    /** Shows a point when the person calls, or no longer. */
    public function toggleOnCall(int $id): void
    {
        $note = PersonNotes::own(Auth::user(), (int) $this->householdId, $id);

        if (! $note->confidential) {
            $note->update(['on_call' => ! $note->on_call]);
        }
    }

    /** Whoever wants to see it again means that it is not done. */
    public function updatedNote(mixed $value, string $key): void
    {
        if ($value && in_array($key, ['on_call', 'pinned'], true)) {
            $this->note['done'] = false;
        }
    }

    public function delete(int $id): void
    {
        $this->deleteWithUndo(PersonNotes::own(Auth::user(), (int) $this->householdId, $id));
        $this->closeForm();
    }

    public function turn(int $id): void
    {
        $note = PersonNotes::own(Auth::user(), (int) $this->householdId, $id);

        if ($note->confidential) {
            Vault::demand(Auth::user());
        }

        $this->closeForm();
        $this->turningId = $note->id;
        $this->turnInto = 'task';
        $this->turnTitle = mb_substr(trim((string) preg_replace('/\s+/', ' ', (string) $note->body)), 0, 200);
        $this->turnDue = '';
    }

    public function closeTurn(): void
    {
        $this->reset('turningId', 'turnTitle', 'turnDue');
    }

    public function turnNow(): void
    {
        $this->validate(['turnTitle' => ['required', 'string', 'max:255'], 'turnInto' => ['in:task,gift'], 'turnDue' => ['nullable', 'date']], attributes: ['turnTitle' => __('Title')]);
        $note = PersonNotes::own(Auth::user(), (int) $this->householdId, (int) $this->turningId);

        if ($this->turnInto === 'gift') {
            PersonNotes::toGift($note, Auth::user(), $this->turnTitle);
            $this->dispatch('person-changed');
        } else {
            PersonNotes::toTask($note, Auth::user(), $this->turnTitle, $this->turnDue ?: null);
        }

        $this->dispatch('toast', message: $this->turnInto === 'gift' ? __('Added to the gift ideas.') : __('Task created.'));
        $this->closeTurn();
    }

    public function with(): array
    {
        $overview = (new PersonOverview($this->person(), Auth::user(), (int) $this->householdId, PersonNotes::open(Auth::user())))->all();
        $timeline = array_values(array_filter($overview['timeline'], fn (array $entry): bool => $this->filter === '' || $entry['kind'] === $this->filter));

        return ['remember' => $overview['remember'], 'upcoming' => $overview['upcoming'], 'timeline' => array_slice($timeline, 0, $this->shown), 'more' => count($timeline) > $this->shown];
    }
}; ?>

@php
    $input = 'mt-1 block w-full rounded-md border-gray-300 text-sm shadow-xs dark:border-gray-700 dark:bg-gray-900 dark:text-gray-300';
    $chip = 'inline-flex min-h-10 items-center gap-1.5 rounded-full px-3 text-sm ring-1 ring-gray-200 hover:bg-gray-50 dark:ring-gray-600 dark:hover:bg-gray-700';
    $directions = ['in' => __('Incoming'), 'out' => __('Outgoing'), 'missed' => __('Missed')];
@endphp

<div class="space-y-5" x-data x-on:vault-opened.window="$wire.$refresh()">
    <div class="flex flex-wrap gap-2">
        <button type="button" wire:click="write('note')" class="{{ $chip }}">📝 {{ __('Note') }}</button>
        <button type="button" wire:click="write('call')" class="{{ $chip }}">📞 {{ __('Phone call') }}</button>
        <button type="button" wire:click="write('meeting')" class="{{ $chip }}">🤝 {{ __('Meeting') }}</button>
    </div>

    <section aria-labelledby="remember-{{ $contactId }}" class="rounded-xl bg-amber-50 p-4 dark:bg-amber-900/20">
        <div class="flex items-center justify-between gap-2">
            <h4 id="remember-{{ $contactId }}" class="font-semibold text-gray-900 dark:text-gray-100">📌 {{ __('Do not forget') }}</h4>
            <button type="button" wire:click="write('note', true)" class="-my-2 inline-flex size-10 items-center justify-center rounded-full text-gray-600 hover:bg-amber-100 dark:text-gray-300 dark:hover:bg-amber-900/40" aria-label="{{ __('Add a point') }}"><x-icon name="plus" class="h-5 w-5" /></button>
        </div>
        <ul class="mt-2 space-y-2 text-sm">
            @forelse ($remember as $entry)
                <li wire:key="{{ $entry['key'] }}" class="flex items-start gap-3">
                    @if ($entry['mine'])
                        <input type="checkbox" wire:click="toggleDone({{ $entry['note_id'] }})" class="mt-0.5 rounded-sm border-gray-400 text-indigo-600 dark:border-gray-500 dark:bg-gray-900" aria-label="{{ __('Done') }}: {{ $entry['title'] }}">
                        <button type="button" wire:click="edit({{ $entry['note_id'] }})" class="min-w-0 flex-1 text-left">
                            <span class="block whitespace-pre-line text-gray-900 dark:text-gray-100">{{ $entry['title'] }}</span>
                            <span class="block text-xs text-gray-600 dark:text-gray-400">{{ collect([$entry['on_call'] ? '📱 '.__('Shown when they call') : null, $entry['remind_on'] ? '🔔 '.\Illuminate\Support\Carbon::parse($entry['remind_on'])->format('d.m.Y') : null, $entry['confidential'] ? '🔒 '.__('Confidential') : null, $entry['shared'] ? __('Shared with the household') : null])->filter()->implode(' · ') }}</span>
                        </button>
                        @unless ($entry['confidential'])
                            <button type="button" wire:click="toggleOnCall({{ $entry['note_id'] }})" aria-pressed="{{ $entry['on_call'] ? 'true' : 'false' }}" title="{{ __('Show on the iPhone when they call') }}" aria-label="{{ __('Show on the iPhone when they call') }}: {{ $entry['title'] }}" @class(['-my-1.5 inline-flex size-10 shrink-0 items-center justify-center rounded-full', 'bg-indigo-600 text-white' => $entry['on_call'], 'text-gray-500 hover:bg-amber-100 dark:text-gray-400 dark:hover:bg-amber-900/40' => ! $entry['on_call']])><span aria-hidden="true">📞</span></button>
                        @endunless
                    @else
                        <span class="min-w-0 flex-1 whitespace-pre-line text-gray-900 dark:text-gray-100">{{ $entry['title'] }} <span class="text-xs text-gray-600 dark:text-gray-400">{{ $entry['by'] }}</span></span>
                    @endif
                </li>
            @empty
                <li class="text-gray-600 dark:text-gray-400">{{ __('For example “ask about the move” or “does not eat meat”.') }}</li>
            @endforelse
        </ul>
    </section>

    @if ($upcoming !== [])
        <section>
            <h4 class="font-semibold text-gray-900 dark:text-gray-100">🗓️ {{ __('Coming up') }}</h4>
            <ul class="mt-2 space-y-1.5 text-sm">
                @foreach ($upcoming as $index => $row)
                    <li wire:key="upcoming-{{ $index }}-{{ $row['type'] }}-{{ $row['id'] }}" class="flex items-baseline gap-2 text-gray-900 dark:text-gray-100">
                        <span @class(['w-20 shrink-0 tabular-nums', 'text-red-700 dark:text-red-300' => $row['date'] < today()->toDateString(), 'text-gray-500 dark:text-gray-400' => $row['date'] >= today()->toDateString()])>{{ \Illuminate\Support\Carbon::parse($row['date'])->format('d.m.y') }}</span>
                        <span class="min-w-0">{{ $row['icon'] }} @if ($row['url'])<a href="{{ $row['url'] }}" wire:navigate class="hover:underline">{{ $row['title'] }}</a>@else{{ $row['title'] }}@endif</span>
                    </li>
                @endforeach
            </ul>
        </section>
    @endif

    <section>
        <div class="flex flex-wrap items-center justify-between gap-2">
            <h4 class="font-semibold text-gray-900 dark:text-gray-100">🕑 {{ __('History') }}</h4>
            <select wire:model.live="filter" class="rounded-md border-gray-300 py-1.5 text-sm dark:border-gray-700 dark:bg-gray-900 dark:text-gray-300" aria-label="{{ __('Show') }}">
                <option value="">{{ __('Everything') }}</option>
                @foreach (ContactNote::kinds() as $key => $kind)
                    <option value="{{ $key }}">{{ $kind['label'] }}</option>
                @endforeach
                <option value="mail">{{ __('Mail') }}</option>
            </select>
        </div>
        <ul class="mt-2 divide-y divide-gray-100 text-sm dark:divide-gray-700">
            @forelse ($timeline as $entry)
                <li wire:key="{{ $entry['key'] }}" class="flex items-start gap-3 py-2.5">
                    <span aria-hidden="true">{{ $entry['icon'] }}</span>
                    <div class="min-w-0 flex-1">
                        @if ($entry['url'])
                            <a href="{{ $entry['url'] }}" wire:navigate class="block text-gray-900 hover:underline dark:text-gray-100">{{ $entry['title'] }}</a>
                        @elseif ($entry['title'] !== '')
                            <p @class(['whitespace-pre-line', 'text-gray-500 dark:text-gray-400' => $entry['done'], 'text-gray-900 dark:text-gray-100' => ! $entry['done']])>{{ $entry['title'] }}</p>
                        @endif
                        <p class="text-xs text-gray-500 dark:text-gray-400">{{ collect([\Illuminate\Support\Carbon::parse($entry['at'])->timezone(config('app.timezone'))->translatedFormat('j. M Y, H:i'), $entry['label'], $entry['kind'] === 'call' ? ($directions[$entry['direction']] ?? null) : null, $entry['done'] ? __('Done') : null, $entry['confidential'] ? '🔒 '.__('Confidential') : null, $entry['shared'] ? __('Shared with the household') : null, $entry['by']])->filter()->implode(' · ') }}</p>
                    </div>
                    @if ($entry['note_id'] && $entry['mine'])
                        <button type="button" wire:click="turn({{ $entry['note_id'] }})" class="-my-1 inline-flex size-9 shrink-0 items-center justify-center rounded-full text-gray-500 hover:bg-gray-100 dark:text-gray-400 dark:hover:bg-gray-700" aria-label="{{ __('Make a task or gift idea of it') }}" title="{{ __('Make a task or gift idea of it') }}"><x-icon name="arrow-right" class="h-4 w-4" /></button>
                        <button type="button" wire:click="edit({{ $entry['note_id'] }})" class="-my-1 inline-flex size-9 shrink-0 items-center justify-center rounded-full text-gray-500 hover:bg-gray-100 dark:text-gray-400 dark:hover:bg-gray-700" aria-label="{{ __('Edit') }}"><x-icon name="pencil" class="h-4 w-4" /></button>
                    @endif
                </li>
            @empty
                <li class="py-2 text-gray-500 dark:text-gray-400">{{ __('Nothing yet. Calls, meetings, notes and mails appear here.') }}</li>
            @endforelse
        </ul>
        @if ($more)
            <button type="button" wire:click="$set('shown', {{ $shown + 30 }})" class="mt-2 text-sm text-indigo-600 hover:underline dark:text-indigo-400">{{ __('Show more') }}</button>
        @endif
    </section>

    @if ($writing)
        <x-sheet close="closeForm" :label="__('Note')" size="md">
            <x-slot name="header"><h3 class="font-semibold text-gray-900 dark:text-gray-100">{{ $noteId ? __('Edit note') : __('New note') }}</h3></x-slot>
            <form wire:submit="save" id="person-note-form" class="grid gap-3 p-5 sm:grid-cols-2">
                <label class="text-sm text-gray-700 dark:text-gray-300">{{ __('Kind') }}
                    <select wire:model.live="note.kind" class="{{ $input }}">
                        @foreach (ContactNote::kinds() as $key => $kind)
                            <option value="{{ $key }}">{{ $kind['icon'] }} {{ $kind['label'] }}</option>
                        @endforeach
                    </select>
                </label>
                @if ($note['kind'] === 'call')
                    <label class="text-sm text-gray-700 dark:text-gray-300">{{ __('Direction') }}
                        <select wire:model="note.direction" class="{{ $input }}">
                            @foreach ($directions as $key => $label)
                                <option value="{{ $key }}">{{ $label }}</option>
                            @endforeach
                        </select>
                    </label>
                @endif
                <label class="text-sm text-gray-700 dark:text-gray-300">{{ __('When') }}<input type="datetime-local" wire:model="note.happened_at" class="{{ $input }}"><x-input-error :messages="$errors->get('note.happened_at')" /></label>
                <label class="text-sm text-gray-700 sm:col-span-2 dark:text-gray-300">{{ __('Text') }}<textarea wire:model="note.body" rows="4" class="{{ $input }}"></textarea><x-input-error :messages="$errors->get('note.body')" /></label>
                <label class="text-sm text-gray-700 dark:text-gray-300">{{ __('Remind me on') }}<input type="date" wire:model="note.remind_on" class="{{ $input }}"></label>
                <div class="space-y-2.5 text-sm text-gray-700 sm:col-span-2 dark:text-gray-300">
                    @if ($noteId)
                        <label class="flex items-start gap-2"><input type="checkbox" wire:model="note.done" class="mt-0.5 rounded-sm border-gray-300 text-indigo-600"> <span>✅ {{ __('Done') }} <span class="block text-xs text-gray-500 dark:text-gray-400">{{ __('What is done is no longer shown when they call.') }}</span></span></label>
                    @endif
                    <label class="flex items-start gap-2"><input type="checkbox" wire:model.live="note.pinned" class="mt-0.5 rounded-sm border-gray-300 text-indigo-600"> 📌 {{ __('Keep under “Do not forget” until it is done') }}</label>
                    <label class="flex items-start gap-2"><input type="checkbox" wire:model.live="note.confidential" class="mt-0.5 rounded-sm border-gray-300 text-indigo-600"> 🔒 {{ __('Confidential: only opens with the protected areas') }}</label>
                    @unless ($note['confidential'])
                        <label class="flex items-start gap-2"><input type="checkbox" wire:model.live="note.on_call" class="mt-0.5 rounded-sm border-gray-300 text-indigo-600"> <span>📱 {{ __('Show on the iPhone when they call') }} <span class="block text-xs text-gray-500 dark:text-gray-400">{{ __('Others can read along on that screen.') }}</span></span></label>
                        <label class="flex items-start gap-2"><input type="checkbox" wire:model="note.shared" class="mt-0.5 rounded-sm border-gray-300 text-indigo-600"> {{ __('Share with the household') }}</label>
                    @endunless
                </div>
            </form>
            <x-slot name="footer">
                <div class="flex items-center gap-2">
                    <x-primary-button form="person-note-form">{{ __('Save') }}</x-primary-button>
                    <x-secondary-button type="button" wire:click="closeForm">{{ __('Cancel') }}</x-secondary-button>
                    @if ($noteId)<button type="button" wire:click="delete({{ $noteId }})" class="ms-auto text-gray-500 hover:text-red-600 dark:text-gray-400" aria-label="{{ __('Delete') }}"><x-icon name="trash" class="h-5 w-5" /></button>@endif
                </div>
            </x-slot>
        </x-sheet>
    @endif

    @if ($turningId)
        <x-sheet close="closeTurn" :label="__('Make a task or gift idea of it')" size="md">
            <x-slot name="header"><h3 class="font-semibold text-gray-900 dark:text-gray-100">{{ __('Make a task or gift idea of it') }}</h3></x-slot>
            <form wire:submit="turnNow" id="person-turn-form" class="grid gap-3 p-5">
                <label class="text-sm text-gray-700 dark:text-gray-300">{{ __('Becomes') }}
                    <select wire:model.live="turnInto" class="{{ $input }}"><option value="task">✅ {{ __('Task') }}</option><option value="gift">🎁 {{ __('Gift idea') }}</option></select>
                </label>
                <label class="text-sm text-gray-700 dark:text-gray-300">{{ __('Title') }}<input type="text" wire:model="turnTitle" class="{{ $input }}"><x-input-error :messages="$errors->get('turnTitle')" /></label>
                @if ($turnInto === 'task')<label class="text-sm text-gray-700 dark:text-gray-300">{{ __('Due') }}<input type="date" wire:model="turnDue" class="{{ $input }}"></label>@endif
            </form>
            <x-slot name="footer"><x-primary-button form="person-turn-form">{{ __('Create') }}</x-primary-button></x-slot>
        </x-sheet>
    @endif
</div>
