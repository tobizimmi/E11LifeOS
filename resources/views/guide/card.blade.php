{{-- One card of the guide ($card, see App\Support\Guide); $links: buttons to related areas dispatch or link. --}}
@php($heading = 'text-sm font-semibold text-gray-900 dark:text-gray-100')
<div class="space-y-5 text-sm leading-relaxed text-gray-700 dark:text-gray-300">
    <div class="rounded-xl bg-indigo-50 px-4 py-3 text-indigo-950 dark:bg-indigo-900/30 dark:text-indigo-100">
        <p class="font-medium">{{ $card['why'] }}</p>
        <p class="mt-1">{{ __('Example') }}: {{ $card['example'] }}</p>
    </div>

    <section>
        <h4 class="{{ $heading }}">{{ __('How to start') }}</h4>
        <ol class="mt-2 space-y-2">
            @foreach ($card['steps'] as $step)
                <li class="flex gap-3">
                    <span class="flex h-6 w-6 shrink-0 items-center justify-center rounded-full bg-indigo-600 text-xs font-semibold text-white" aria-hidden="true">{{ $loop->iteration }}</span>
                    <span class="min-w-0 flex-1">{{ $step['text'] }}
                        @if ($step['url'] && $step['label'])<a href="{{ $step['url'] }}" wire:navigate class="inline-flex min-h-6 items-center font-medium text-indigo-600 underline dark:text-indigo-300">{{ $step['label'] }}</a>@endif</span>
                </li>
            @endforeach
        </ol>
    </section>

    @if ($card['tips'] !== [])
        <section>
            <h4 class="{{ $heading }}">{{ __('Good to know') }}</h4>
            <ul class="mt-2 list-disc space-y-1.5 ps-5 marker:text-indigo-500">
                @foreach ($card['tips'] as $tip)<li>{{ $tip }}</li>@endforeach
            </ul>
        </section>
    @endif

    @if ($card['faq'] !== [])
        <section>
            <h4 class="{{ $heading }}">{{ __('Frequent questions') }}</h4>
            <dl class="mt-2 space-y-3">
                @foreach ($card['faq'] as $question => $answer)
                    <div><dt class="font-medium text-gray-900 dark:text-gray-100">{{ $question }}</dt><dd>{{ $answer }}</dd></div>
                @endforeach
            </dl>
        </section>
    @endif

    @if ($card['with'] !== [])
        <section>
            <h4 class="{{ $heading }}">{{ __('Goes well with') }}</h4>
            <div class="mt-2 flex flex-wrap gap-2">
                @foreach ($card['with'] as $other => $label)
                    <button type="button" wire:click="show('{{ $other }}')" class="min-h-9 rounded-full px-3 ring-1 ring-gray-300 hover:bg-gray-50 dark:ring-gray-600 dark:hover:bg-gray-700">{{ $label }}</button>
                @endforeach
            </div>
        </section>
    @endif
</div>
