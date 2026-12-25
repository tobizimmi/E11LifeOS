@props(['value' => null, 'label' => null, 'note' => null, 'tone' => null, 'sentence' => null, 'sentenceTone' => null, 'facts' => []])

{{--
    Head of a detail page, the same everywhere: ONE figure with its change, ONE sentence saying how
    things stand, then the main action and everything else under "More". Up to four facts below.
    Name and way back are in the page header (x-page-header with :back).
    $facts: [label => value]; tones: good, bad. Slots: actions (one button), more (x-more-item).
--}}
@php($tones = ['good' => 'text-emerald-700 dark:text-emerald-400', 'bad' => 'text-red-700 dark:text-red-400'])
<section {{ $attributes->class('rounded-2xl bg-white p-5 shadow-xs dark:bg-gray-800') }}>
    <div class="flex flex-wrap items-start justify-between gap-x-6 gap-y-4">
        <div class="min-w-0 sm:flex-1">
            @if ($label)<p class="text-sm text-gray-500 dark:text-gray-400">{{ $label }}</p>@endif
            <p class="flex flex-wrap items-baseline gap-x-3">
                <span class="text-3xl font-semibold tracking-tight tabular-nums text-gray-900 sm:text-4xl dark:text-gray-100">{{ $value }}</span>
                @if ($note)<span class="text-sm font-medium tabular-nums {{ $tones[$tone] ?? 'text-gray-500 dark:text-gray-400' }}">{{ $note }}</span>@endif
            </p>
            @if ($sentence)<p class="mt-2 max-w-prose {{ $tones[$sentenceTone] ?? 'text-gray-700 dark:text-gray-300' }}">{{ $sentence }}</p>@endif
        </div>
        @if (isset($actions) || isset($more))
            <div class="flex items-center gap-2">
                {{ $actions ?? '' }}
                @isset($more)<x-more-menu>{{ $more }}</x-more-menu>@endisset
            </div>
        @endif
    </div>
    @if ($facts !== [])
        <dl class="mt-4 grid grid-cols-2 gap-x-6 gap-y-3 border-t border-gray-100 pt-4 text-sm sm:grid-cols-4 dark:border-gray-700">
            @foreach ($facts as $name => $fact)
                <div class="min-w-0"><dt class="text-xs text-gray-500 dark:text-gray-400">{{ $name }}</dt><dd class="font-medium tabular-nums text-gray-900 dark:text-gray-100">{{ $fact }}</dd></div>
            @endforeach
        </dl>
    @endif
    {{ $slot }}
</section>
