@php($light = ['good' => ['✓', 'bg-emerald-100 text-emerald-800 dark:bg-emerald-900/50 dark:text-emerald-200', __('good')], 'fair' => ['!', 'bg-amber-100 text-amber-900 dark:bg-amber-900/50 dark:text-amber-100', __('could be better')], 'bad' => ['✕', 'bg-rose-100 text-rose-800 dark:bg-rose-900/50 dark:text-rose-200', __('act')]])
<h3 class="{{ $heading }}">{{ __('How healthy are your finances?') }}</h3>
<ul @class(['mt-3 grid gap-x-6 gap-y-3', 'md:grid-cols-2' => $wide])>
    @foreach ($checks as $check)
        <li class="flex gap-3">
            <span class="flex h-6 w-6 shrink-0 items-center justify-center rounded-full text-sm font-bold {{ $light[$check['status']][1] }}" role="img" aria-label="{{ $light[$check['status']][2] }}">{{ $light[$check['status']][0] }}</span>
            <span class="min-w-0 text-sm"><span class="font-medium text-gray-900 dark:text-gray-100">{{ $check['label'] }}: {{ $check['value'] }}</span><span class="block {{ $muted }}">{{ $check['text'] }}</span></span>
        </li>
    @endforeach
</ul>
