<?php

use App\Livewire\Concerns\InteractsWithHousehold;
use App\Models\HouseholdArea;
use App\Models\HouseholdMember;
use App\Support\Life\HouseholdAreas;
use Livewire\Attributes\On;
use Livewire\Volt\Component;

/**
 * Who looks after what. New shared tasks with one of the words go to that person by themselves.
 */
new class extends Component
{
    use InteractsWithHousehold;

    /** Short version for the weekly talk: only who, no words. */
    public bool $compact = false;

    public ?int $editingId = null;

    public bool $adding = false;

    /** @var array{name: string, icon: string, words: string} */
    public array $form = ['name' => '', 'icon' => '🏷️', 'words' => ''];

    /** @var array<string, mixed>|null */
    #[\Livewire\Attributes\Locked]
    public ?array $removed = null;

    private function area(int $id): HouseholdArea
    {
        return HouseholdArea::where('household_id', $this->householdId)->find($id) ?? abort(404);
    }

    private function isMember(int $userId): bool
    {
        return HouseholdMember::where('household_id', $this->householdId)->where('user_id', $userId)->exists();
    }

    public function addTemplate(string $key): void
    {
        $template = HouseholdAreas::templates()[$key] ?? abort(404);

        if (! HouseholdArea::where('household_id', $this->householdId)->where('name', $template['name'])->exists()) {
            HouseholdArea::create(['household_id' => $this->householdId] + $template);
        }
    }

    public function give(int $id, string $userId): void
    {
        abort_if($userId !== '' && ! $this->isMember((int) $userId), 422);
        $this->area($id)->update(['user_id' => $userId !== '' ? (int) $userId : null]);
    }

    public function add(): void
    {
        $this->reset('form', 'editingId');
        $this->adding = true;
        $this->resetValidation();
    }

    public function edit(int $id): void
    {
        $area = $this->area($id);
        $this->form = ['name' => $area->name, 'icon' => $area->icon, 'words' => implode(', ', $area->words ?? [])];
        $this->editingId = $id;
        $this->adding = false;
        $this->resetValidation();
    }

    public function cancel(): void
    {
        $this->reset('form', 'editingId', 'adding');
    }

    public function save(): void
    {
        $data = $this->validate(['form.name' => ['required', 'string', 'max:60'], 'form.icon' => ['nullable', 'string', 'max:8'], 'form.words' => ['nullable', 'string', 'max:1000']], attributes: ['form.name' => __('Name')])['form'];
        $values = ['name' => trim($data['name']), 'icon' => trim((string) $data['icon']) ?: '🏷️', 'words' => HouseholdAreas::words((string) $data['words']) ?: HouseholdAreas::words($data['name'])];

        $this->editingId ? $this->area($this->editingId)->update($values) : HouseholdArea::create(['household_id' => $this->householdId] + $values);
        $this->cancel();
    }

    public function remove(int $id): void
    {
        $area = $this->area($id);
        $this->removed = $area->only(['user_id', 'name', 'icon', 'words']);
        $area->delete();
        $this->cancel();
        $this->dispatch('toast', message: __('Deleted.'), action: ['label' => __('Undo'), 'event' => 'area-undo']);
    }

    #[On('area-undo')]
    public function undo(): void
    {
        if ($this->removed) {
            HouseholdArea::create(['household_id' => $this->householdId] + $this->removed);
            $this->removed = null;
        }
    }

    public function with(): array
    {
        $areas = HouseholdArea::where('household_id', $this->householdId)->orderBy('name')->get();

        return [
            'areas' => $areas,
            'members' => HouseholdMember::where('household_id', $this->householdId)->with('user:id,name')->get()->pluck('user.name', 'user_id')->filter(),
            'templates' => array_filter(HouseholdAreas::templates(), fn (array $template): bool => ! $areas->contains('name', $template['name'])),
        ];
    }
}; ?>

@php($field = 'min-h-11 rounded-lg border-gray-300 text-sm dark:border-gray-700 dark:bg-gray-900 dark:text-gray-200')
<section id="areas" class="rounded-2xl bg-white p-5 shadow-xs sm:p-6 dark:bg-gray-800">
    <div class="flex items-start justify-between gap-3">
        <div>
            <h3 class="text-lg font-semibold text-gray-900 dark:text-gray-100">{{ __('Who looks after what') }}</h3>
            <p class="mt-1 text-sm text-gray-600 dark:text-gray-400">{{ __('New shared tasks about it go to this person by themselves, also tasks made from a mail.') }}</p>
        </div>
        @unless ($compact || $adding)<button type="button" wire:click="add" class="min-h-10 shrink-0 text-sm font-medium text-indigo-700 underline dark:text-indigo-300">{{ __('Add') }}</button>@endunless
    </div>

    <ul class="mt-3 divide-y divide-gray-100 dark:divide-gray-700">
        @foreach ($areas as $area)
            <li wire:key="area-{{ $area->id }}" class="py-3">
                @if ($editingId === $area->id)
                    @include('household.area-form')
                @else
                    <div class="flex flex-wrap items-center gap-x-3 gap-y-2">
                        <span class="text-xl" aria-hidden="true">{{ $area->icon }}</span>
                        <span class="min-w-0 flex-1 basis-32">
                            <span class="block font-medium break-words text-gray-900 dark:text-gray-100">{{ $area->name }}</span>
                            @unless ($compact)<button type="button" wire:click="edit({{ $area->id }})" class="block max-w-full truncate text-start text-xs text-gray-500 underline dark:text-gray-400">{{ implode(', ', array_slice($area->words ?? [], 0, 6)) ?: __('Choose words') }}</button>@endunless
                        </span>
                        <select wire:change="give({{ $area->id }}, $event.target.value)" aria-label="{{ __('Who looks after :area?', ['area' => $area->name]) }}" class="{{ $field }}">
                            <option value="">{{ __('Nobody yet') }}</option>
                            @foreach ($members as $id => $name)<option value="{{ $id }}" @selected($area->user_id === $id)>{{ $name }}</option>@endforeach
                        </select>
                    </div>
                @endif
            </li>
        @endforeach
    </ul>

    @if ($adding)
        <div class="mt-3">@include('household.area-form')</div>
    @endif

    @if ($templates !== [] && ! $adding && $editingId === null)
        <p class="mt-3 text-sm text-gray-600 dark:text-gray-400">{{ $areas->isEmpty() ? __('Start with one of these:') : __('More:') }}</p>
        <div class="mt-2 flex flex-wrap gap-2">
            @foreach ($templates as $key => $template)
                <button type="button" wire:key="template-{{ $key }}" wire:click="addTemplate('{{ $key }}')" class="inline-flex min-h-10 items-center gap-1.5 rounded-full px-3.5 text-sm text-gray-700 ring-1 ring-gray-200 ring-inset hover:bg-gray-50 dark:text-gray-200 dark:ring-gray-700 dark:hover:bg-gray-700"><span aria-hidden="true">{{ $template['icon'] }}</span> {{ $template['name'] }}</button>
            @endforeach
        </div>
    @endif
</section>
