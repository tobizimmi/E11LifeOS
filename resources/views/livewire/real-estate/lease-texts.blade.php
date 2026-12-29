<?php

use App\Livewire\Concerns\InteractsWithHousehold;
use App\Models\RealEstate;
use App\Support\Editing\OverwriteGuard;
use App\Support\RealEstate\LeaseTexts;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Locked;
use Livewire\Volt\Component;

/**
 * The clauses of the lease and its annexes, to be changed for a property.
 */
new class extends Component
{
    use InteractsWithHousehold;

    #[Locked]
    public int $realEstateId;

    /** @var array{clauses: list<array{title: string, body: string}>, annexes: list<array{title: string, body: string}>} */
    public array $texts = ['clauses' => [], 'annexes' => []];

    /** "clauses.3" while a text is open. */
    public string $open = '';

    public bool $dirty = false;

    public function mount(int $realEstateId): void
    {
        $this->resolveHousehold();
        $this->realEstateId = $this->realEstate($realEstateId)->id;
        $this->texts = LeaseTexts::for($this->realEstate());
        OverwriteGuard::openedList($this->getId(), $this->realEstate(), 'lease_texts', LeaseTexts::rows($this->texts));
    }

    private function realEstate(?int $id = null): RealEstate
    {
        return RealEstate::query()->visibleTo(Auth::user(), (int) $this->householdId)->find($id ?? $this->realEstateId) ?? abort(404);
    }

    private function group(string $group): string
    {
        abort_unless(in_array($group, ['clauses', 'annexes'], true), 404);

        return $group;
    }

    public function toggle(string $group, int $index): void
    {
        $key = $this->group($group).'.'.$index;
        $this->open = $this->open === $key ? '' : $key;
    }

    public function updatedTexts(): void
    {
        $this->dirty = true;
    }

    public function add(string $group, ?string $template = null): void
    {
        $this->texts[$this->group($group)][] = ($template !== null ? LeaseTexts::annexTemplates()[$template] ?? null : null) ?? ['title' => '', 'body' => ''];
        $this->open = $group.'.'.(count($this->texts[$group]) - 1);
        $this->dirty = true;
    }

    public function remove(string $group, int $index): void
    {
        unset($this->texts[$this->group($group)][$index]);
        $this->texts[$group] = array_values($this->texts[$group]);
        $this->open = '';
        $this->dirty = true;
    }

    public function move(string $group, int $index, int $by): void
    {
        $rows = $this->texts[$this->group($group)];
        $to = $index + ($by < 0 ? -1 : 1);

        if (! isset($rows[$index], $rows[$to])) {
            return;
        }

        [$rows[$index], $rows[$to]] = [$rows[$to], $rows[$index]];
        $this->texts[$group] = $rows;
        $this->open = $group.'.'.$to;
        $this->dirty = true;
    }

    public function save(): void
    {
        $this->validate(LeaseTexts::rules('texts.'), attributes: ['texts.*.*.title' => __('Heading'), 'texts.*.*.body' => __('Text')]);
        LeaseTexts::save($this->realEstate(), $this->texts);
        $this->reset('open', 'dirty');
        $this->dispatch('toast', message: __('Saved. New leases use these texts.'));
    }

    public function restore(): void
    {
        LeaseTexts::reset($this->realEstate());
        $this->texts = LeaseTexts::for($this->realEstate());
        $this->reset('open', 'dirty');
        $this->resetValidation();
    }

    public function with(): array
    {
        return [
            'customised' => LeaseTexts::isCustomised($this->realEstate()),
            'templates' => collect(LeaseTexts::annexTemplates())->reject(fn (array $template) => collect($this->texts['annexes'])->contains('title', $template['title']))->all(),
            'placeholders' => LeaseTexts::placeholders(),
        ];
    }
}; ?>

@php
    $input = 'mt-1 block min-h-11 w-full rounded-md border-gray-300 text-sm dark:border-gray-700 dark:bg-gray-900 dark:text-gray-200';
    $card = 'rounded-2xl bg-white shadow-xs dark:bg-gray-800';
    $muted = 'text-sm text-gray-500 dark:text-gray-400';
    $textLink = 'inline-flex min-h-11 items-center text-sm font-medium text-indigo-600 hover:text-indigo-800 dark:text-indigo-400';
@endphp

<form wire:submit="save" class="space-y-5">
    <p class="{{ $muted }} max-w-prose">{{ __('These texts are used for new leases of this property. Tenants who already live here keep the text they signed. Have changes checked by a lawyer.') }}</p>

    @foreach (['clauses' => __('Lease'), 'annexes' => __('Annexes')] as $group => $heading)
        <section class="{{ $card }}" aria-label="{{ $heading }}">
            <div class="flex items-center justify-between gap-2 px-5 pt-4 pb-1">
                <h3 class="font-semibold text-gray-900 dark:text-gray-100">{{ $heading }}</h3>
                <button type="button" wire:click="add('{{ $group }}')" class="{{ $textLink }}">{{ $group === 'clauses' ? __('Add clause') : __('Own annex') }}</button>
            </div>
            <ol class="divide-y divide-gray-100 dark:divide-gray-700">
                @foreach ($texts[$group] as $index => $row)
                    @php($isOpen = $open === $group.'.'.$index)
                    <li wire:key="{{ $group }}-{{ $index }}" class="px-5">
                        <button type="button" wire:click="toggle('{{ $group }}', {{ $index }})" aria-expanded="{{ $isOpen ? 'true' : 'false' }}" class="flex min-h-12 w-full items-center gap-3 text-start">
                            <span class="w-8 shrink-0 tabular-nums {{ $muted }}">{{ $group === 'clauses' ? '§ ' : '' }}{{ $index + 1 }}</span>
                            <span class="min-w-0 flex-1 truncate text-gray-900 dark:text-gray-100">{{ $row['title'] ?: __('New text') }}</span>
                            <x-icon name="chevron-down" class="size-5 shrink-0 text-gray-500 dark:text-gray-400 transition-transform motion-reduce:transition-none {{ $isOpen ? 'rotate-180' : '' }}" />
                        </button>
                        @if ($isOpen || $errors->has("texts.$group.$index.*"))
                            <div class="space-y-3 pb-4">
                                <label class="block {{ $muted }}">{{ __('Heading') }}<input wire:model.blur="texts.{{ $group }}.{{ $index }}.title" class="{{ $input }}"></label>
                                <x-input-error :messages="$errors->get('texts.'.$group.'.'.$index.'.title')" />
                                <label class="block {{ $muted }}">{{ __('Text') }}<textarea rows="8" wire:model.blur="texts.{{ $group }}.{{ $index }}.body" class="{{ $input }} leading-relaxed"></textarea></label>
                                <x-input-error :messages="$errors->get('texts.'.$group.'.'.$index.'.body')" />
                                <div class="flex flex-wrap items-center gap-x-5">
                                    @if ($index > 0)<button type="button" wire:click="move('{{ $group }}', {{ $index }}, -1)" class="{{ $textLink }}">{{ __('Move up') }}</button>@endif
                                    @if ($index < count($texts[$group]) - 1)<button type="button" wire:click="move('{{ $group }}', {{ $index }}, 1)" class="{{ $textLink }}">{{ __('Move down') }}</button>@endif
                                    <button type="button" wire:click="remove('{{ $group }}', {{ $index }})" class="ms-auto min-h-11 text-sm text-red-600 hover:underline dark:text-red-400">{{ __('Remove') }}</button>
                                </div>
                            </div>
                        @endif
                    </li>
                @endforeach
            </ol>
            @if ($group === 'annexes' && $templates !== [])
                <div class="flex flex-wrap items-center gap-2 px-5 pt-3 pb-5">
                    <span class="{{ $muted }}">{{ __('Templates') }}:</span>
                    @foreach ($templates as $key => $template)
                        <button type="button" wire:click="add('annexes', '{{ $key }}')" class="min-h-11 rounded-full bg-gray-100 px-4 text-sm text-gray-800 hover:bg-gray-200 dark:bg-gray-700 dark:text-gray-200 dark:hover:bg-gray-600">{{ $template['title'] }}</button>
                    @endforeach
                </div>
            @endif
        </section>
    @endforeach

    <details class="{{ $card }} px-5 py-3">
        <summary class="min-h-11 cursor-pointer content-center text-sm font-medium text-gray-900 dark:text-gray-100">{{ __('Words that fill themselves in') }}</summary>
        <p class="{{ $muted }}">{{ __('Write them in curly brackets, for example {mieter}.') }}</p>
        <dl class="mt-3 grid gap-x-6 gap-y-2 pb-3 text-sm sm:grid-cols-2">
            @foreach ($placeholders as $key => $label)
                <div class="flex justify-between gap-3"><dt class="font-mono text-xs text-gray-900 dark:text-gray-100">{{ '{'.$key.'}' }}</dt><dd class="text-end text-gray-500 dark:text-gray-400">{{ $label }}</dd></div>
            @endforeach
        </dl>
    </details>

    <x-input-error :messages="$errors->get('texts.clauses')" />
    <div class="flex flex-wrap items-center gap-3">
        <x-primary-button :disabled="! $dirty">{{ __('Save') }}</x-primary-button>
        @if ($customised)<button type="button" wire:click="restore" wire:confirm="{{ __('Go back to the built-in texts? Your own texts are deleted.') }}" class="{{ $textLink }}">{{ __('Back to the built-in texts') }}</button>@endif
    </div>
</form>
