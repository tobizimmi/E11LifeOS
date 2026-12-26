@props(['disabled' => false, 'unit' => null])

@if ($unit)<span class="e11-unit" data-unit="{{ $unit }}">@endif<input @disabled($disabled) {{ $attributes->merge(['class' => 'border-gray-300 dark:border-gray-700 dark:bg-gray-900 dark:text-gray-300 focus:border-indigo-500 dark:focus:border-indigo-600 focus:ring-indigo-500 dark:focus:ring-indigo-600 rounded-md shadow-xs']) }}>@if ($unit)</span>@endif
