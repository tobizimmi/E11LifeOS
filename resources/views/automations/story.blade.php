{{-- One run in everyday words: trigger, conditions, result (see App\Support\Automation\RunStory). --}}
@php($toneText = ['good' => 'text-emerald-700 dark:text-emerald-300', 'bad' => 'text-red-700 dark:text-red-300', 'quiet' => 'text-gray-700 dark:text-gray-300'][$story['tone']])
<div class="text-sm">
    <p class="font-medium {{ $toneText }}">@if ($at)<span class="tabular-nums">{{ $at->isToday() ? __('Today') : $at->translatedFormat('D, j. M') }}, {{ $at->format('H:i') }}</span> · @endif{{ $story['verdict'] }}</p>
    <dl class="mt-1.5 grid grid-cols-[auto_1fr] gap-x-3 gap-y-1 text-gray-700 dark:text-gray-300">
        <dt class="text-gray-500 dark:text-gray-400">{{ __('Trigger') }}</dt>
        <dd>{{ $story['trigger'] }}</dd>
        @if ($story['checks'] !== [])
            <dt class="text-gray-500 dark:text-gray-400">{{ __('Condition') }}</dt>
            <dd>@foreach ($story['checks'] as $check)<span class="block">{{ $check['ok'] ? '✓' : '✕' }} {{ $check['text'] }}</span>@endforeach</dd>
        @endif
        @if ($story['results'] !== [])
            <dt class="text-gray-500 dark:text-gray-400">{{ __('Result') }}</dt>
            <dd>@foreach ($story['results'] as $result)<span @class(['block', 'text-red-700 dark:text-red-300' => ! $result['ok']])>{{ $result['ok'] ? '✓' : '✕' }} {{ $result['text'] }}</span>@endforeach</dd>
        @endif
    </dl>
</div>
