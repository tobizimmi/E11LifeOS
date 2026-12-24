{{-- Tick boxes for a FinanceScope ("ticked = counts"). Needs $choices (ScopeChoices::for), $selected (ScopeChoices::ticked), $model (Livewire property) and optionally $live. --}}
@php
    $box = 'rounded-sm border-gray-300 text-indigo-600 dark:border-gray-600 dark:bg-gray-900';
    $option = 'flex min-h-9 cursor-pointer items-center gap-2 text-sm text-gray-700 dark:text-gray-300';
    $binding = ($live ?? false) ? 'wire:model.live' : 'wire:model';
    $shown = fn (string $group) => in_array($group, $selected['groups'], true);
    $categoryGroups = ['income' => __('Total income'), 'needs' => __('Needs'), 'wants' => __('Wishes & lifestyle'), 'savings' => __('Saving')];
    $excluded = count($choices['categories']) - count(array_intersect(array_map('strval', array_keys($choices['categories'])), $selected['categories']));
@endphp
<div class="space-y-4">
    <fieldset>
        <legend class="text-sm font-medium text-gray-900 dark:text-gray-100">{{ __('Wealth and debts') }}</legend>
        <div class="mt-1 grid gap-x-4 sm:grid-cols-2 lg:grid-cols-3">
            @foreach ($choices['groups'] as $key => $group)
                <label class="{{ $option }}"><input type="checkbox" value="{{ $key }}" {{ $binding }}="{{ $model }}.groups" class="{{ $box }}">{{ $group['icon'] }} {{ $group['label'] }}</label>
            @endforeach
        </div>
    </fieldset>

    @foreach ([['accounts', 'account_ids', __('Bank accounts'), ['accounts']], ['portfolios', 'portfolio_ids', __('Portfolios'), ['portfolio']], ['items', 'item_ids', __('Own entries (cash, car, gold …)'), ['other_assets', 'other_liabilities']]] as [$kind, $key, $heading, $needs])
        @continue(count($choices[$kind]) < 2)
        <fieldset>
            <legend class="text-sm font-medium text-gray-900 dark:text-gray-100">{{ $heading }}</legend>
            <div class="mt-1 grid gap-x-4 sm:grid-cols-2 lg:grid-cols-3">
                @foreach ($choices[$kind] as $id => $entry)
                    <label class="{{ $option }}"><input type="checkbox" value="{{ $id }}" {{ $binding }}="{{ $model }}.{{ $key }}" class="{{ $box }}"><span class="min-w-0 break-words">{{ $entry }}</span></label>
                @endforeach
            </div>
        </fieldset>
    @endforeach

    @if ($choices['categories'] !== [])
        <details @if ($excluded > 0) open @endif>
            <summary class="cursor-pointer text-sm font-medium text-gray-900 dark:text-gray-100">{{ __('Income and expense categories') }} <span class="font-normal text-gray-500 dark:text-gray-400">{{ $excluded > 0 ? trans_choice(':count left out|:count left out', $excluded) : __('all count') }}</span></summary>
            @foreach ($categoryGroups as $group => $heading)
                @php($inGroup = array_filter($choices['categories'], fn (array $category) => $category['group'] === $group))
                @continue($inGroup === [])
                <p class="mt-3 text-xs text-gray-500 dark:text-gray-400">{{ $heading }}</p>
                <div class="grid gap-x-4 sm:grid-cols-2 lg:grid-cols-3">
                    @foreach ($inGroup as $key => $category)
                        <label class="{{ $option }}"><input type="checkbox" value="{{ $key }}" {{ $binding }}="{{ $model }}.categories" class="{{ $box }}">{{ $category['icon'] }} {{ $category['label'] }}</label>
                    @endforeach
                </div>
            @endforeach
        </details>
    @endif
</div>
