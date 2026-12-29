@props(['lists', 'chosen' => null, 'householdId', 'model' => 'shoppingListId'])

{{--
    Which shopping list the ingredients go onto: the own ones and accepted ones of others
    (MyLists::shown()). Lists that still wait for an answer are only mentioned.
--}}
@use('App\Support\Shopping\MyLists')
@php($waiting = MyLists::shared(auth()->user(), $householdId, 'invited')->count())
<fieldset {{ $attributes->class('rounded-xl bg-gray-50 p-3 dark:bg-gray-900/40') }}>
    <legend class="float-left mb-2 w-full text-sm font-medium text-gray-900 dark:text-gray-100">🛒 {{ __('Onto which list?') }}</legend>
    <div class="clear-both flex flex-wrap gap-2">
        @foreach ($lists as $list)
            <label wire:key="target-{{ $list->id }}" @class([
                'inline-flex min-h-11 max-w-full cursor-pointer items-center gap-1.5 rounded-full px-3.5 text-sm font-medium ring-1 focus-within:ring-2 focus-within:ring-indigo-500',
                'bg-indigo-600 text-white ring-indigo-600' => $list->id === $chosen,
                'bg-white text-gray-700 ring-gray-200 dark:bg-gray-800 dark:text-gray-200 dark:ring-gray-700' => $list->id !== $chosen,
            ])>
                <input type="radio" wire:model.live="{{ $model }}" name="{{ $model }}" value="{{ $list->id }}" class="sr-only">
                <span aria-hidden="true">{{ $list->icon }}</span> <span class="truncate">{{ MyLists::label($list, $householdId) }}</span>
            </label>
        @endforeach
    </div>
    @if ($waiting > 0)
        <p class="mt-2 text-xs text-gray-600 dark:text-gray-300"><a href="{{ route('shopping-list.index') }}" wire:navigate class="underline">{{ trans_choice(':count shared list waits for your answer. Accept it to use it here.|:count shared lists wait for your answer. Accept them to use them here.', $waiting) }}</a></p>
    @endif
</fieldset>
