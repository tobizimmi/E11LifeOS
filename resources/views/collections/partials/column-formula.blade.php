{{-- Column sheet: the formula, what can be used in it, what is wrong and how it comes out for the first entry. --}}
@php
    $expression = $property->formulaExpression();
    $usable = $properties->filter(fn ($column) => $column->id !== $property->id && \App\Support\Collections\FormulaEvaluator::isUsable($column))->pluck('name')->prepend($collection->titleName());
    $problem = \App\Support\Collections\FormulaEvaluator::problem($expression, $properties, $collection->titleName());
    $firstEntry = $entries->first();
    $outcome = $expression !== '' && $problem === null && $firstEntry ? \App\Support\Collections\FormulaEvaluator::display($property, $firstEntry, $properties) : null;
    $formulaChip = 'rounded-full bg-gray-100 px-3 py-1.5 text-xs text-gray-700 hover:bg-gray-200 dark:bg-gray-700 dark:text-gray-200 dark:hover:bg-gray-600';
@endphp
<div class="space-y-3" wire:key="formula-{{ $property->id }}" x-data="{
    used: false,
    put(part) {
        const field = this.$refs.formula;
        // Where the cursor is; at the end when nobody was in the field yet.
        const [from, to] = this.used ? [field.selectionStart, field.selectionEnd] : [field.value.length, field.value.length];
        field.setRangeText(part, from, to, 'end');
        field.focus();
    },
}">
    <label class="block text-sm text-gray-600 dark:text-gray-400">{{ __('Formula') }}
        <textarea x-ref="formula" x-on:focus="used = true" rows="3" maxlength="1000" autocapitalize="off" autocomplete="off" autocorrect="off" spellcheck="false" wire:change="setPropertyFormula({{ $property->id }}, $event.target.value)" placeholder="{{ __('e.g. {Price} * {Quantity}') }}" class="mt-1 block w-full rounded-lg border-gray-300 font-mono text-sm dark:border-gray-600 dark:bg-gray-900 dark:text-gray-100">{{ $expression }}</textarea>
    </label>
    @if ($problem !== null)
        <p role="alert" class="text-sm text-red-600 dark:text-red-400">{{ $problem }}</p>
    @elseif ($outcome !== null)
        <p class="text-sm text-gray-600 dark:text-gray-300">{{ $firstEntry->title }}: <strong class="text-gray-900 dark:text-gray-100">{{ $outcome }}</strong></p>
    @endif
    <div>
        <p class="mb-1 text-xs text-gray-500 dark:text-gray-400">{{ __('Tap a column to put it in') }}</p>
        <div class="flex flex-wrap gap-1.5">
            @foreach ($usable as $name)<button type="button" x-on:mousedown.prevent x-on:click="put(@js('{'.$name.'}'))" class="{{ $formulaChip }}">{{ $name }}</button>@endforeach
        </div>
    </div>
    <details class="text-sm">
        <summary class="flex min-h-9 cursor-pointer items-center text-gray-700 dark:text-gray-200">{{ __('What a formula can do') }}</summary>
        <ul class="space-y-1">
            @foreach ([
                [__('Calculate'), __('{Price} * {Quantity}')],
                [__('If … then'), __('IF({Quantity} > 10; "many"; "few")')],
                [__('Days until a date'), __('{Due} - TODAY()')],
                [__('A date later'), __('ADDMONTHS({Bought}; 24)')],
                [__('Put texts together'), __('{Title} & ", " & {Place}')],
                [__('Check several things'), __('IF(AND({Paid}; NOT(EMPTY({Date}))); "done"; "open")')],
                [__('Round, smallest, largest'), __('ROUND({Price} / 3; 2)')],
                [__('Round up or down'), __('ROUNDUP({Price}; 0)')],
            ] as [$what, $example])
                <li><button type="button" x-on:mousedown.prevent x-on:click="put(@js($example))" class="flex min-h-10 w-full flex-wrap items-center justify-between gap-x-3 rounded-lg px-2 text-start hover:bg-gray-50 dark:hover:bg-gray-700"><span class="text-gray-600 dark:text-gray-300">{{ $what }}</span><code class="text-xs text-gray-800 dark:text-gray-200">{{ $example }}</code></button></li>
            @endforeach
        </ul>
        <p class="mt-2 text-xs text-gray-500 dark:text-gray-400">{{ __('Also: OR, ABS, MIN, MAX, YEAR, MONTH, DAY, CONTAINS, LENGTH, UPPER, LOWER, DATE("31.12.2026"). Texts stand in quotation marks, values are separated by “;”.') }}</p>
    </details>
</div>
