@props(['name', 'label'])

{{-- A figure of a calculator bound to $plan[name]; the result follows shortly after typing. --}}
<label class="flex flex-col justify-end text-xs font-medium text-gray-600 dark:text-gray-300">{{ $label }}
    <input type="text" inputmode="decimal" wire:model.live.debounce.600ms="plan.{{ $name }}" @class(['mt-1 block w-full rounded-lg text-sm font-normal dark:bg-gray-900 dark:text-gray-200', 'border-gray-300 dark:border-gray-700' => ! $errors->has('plan.'.$name), 'border-red-500' => $errors->has('plan.'.$name)])>
    @error('plan.'.$name)<span class="mt-0.5 font-normal text-red-600 dark:text-red-400">{{ $message }}</span>@enderror
</label>
