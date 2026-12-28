{{-- Today's success journal in one line, for the start page and "My day". --}}
@php($success = \App\Support\Modules\ModuleAccess::allowsUrl(auth()->user(), route('journal.index')) ? \App\Support\Life\SuccessJournal::status(auth()->user()) : null)
@if ($success)
    <a href="{{ route('journal.index') }}#erfolge" wire:navigate {{ $attributes->class(['flex min-h-12 items-center gap-3 text-sm']) }}>
        <span class="text-lg" aria-hidden="true">🏆</span>
        <span class="min-w-0 flex-1"><span class="block font-medium text-gray-900 dark:text-gray-100">{{ __('Success journal') }}</span><span @class(['block text-xs', 'text-emerald-700 dark:text-emerald-300' => $success['done'], 'text-gray-600 dark:text-gray-400' => ! $success['done']])>{{ $success['line'] }}@if ($success['streak'] > 1) · {{ trans_choice(':count day in a row|:count days in a row', $success['streak']) }}@endif</span></span>
        <x-icon name="chevron-right" class="h-4 w-4 text-gray-400" />
    </a>
@endif
