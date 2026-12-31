{{-- The additional information of the family screen, as far as there is something to say. --}}
@foreach ($only as $panel)
    @continue(empty($extras[$panel]))
    @if ($panel === 'note')
        <section wire:key="extra-note" class="rounded-2xl bg-amber-200 p-4 text-lg text-amber-950 sm:p-5 sm:text-2xl">📌 <span class="whitespace-pre-line">{{ $extras['note'] }}</span></section>
    @elseif ($panel === 'trip')
        <section wire:key="extra-trip" class="rounded-2xl p-4 text-lg sm:p-5 sm:text-2xl {{ $card }}">✈️ {{ $extras['trip']['days'] === 0 ? __(':trip has begun', ['trip' => $extras['trip']['title']]) : trans_choice(':count day until :trip|:count days until :trip', $extras['trip']['days'], ['trip' => $extras['trip']['title']]) }}</section>
    @elseif ($panel === 'weather')
        <section wire:key="extra-weather" class="grid grid-cols-4 gap-2 rounded-2xl p-4 text-center sm:p-5 {{ $card }}" aria-label="{{ __('Weather') }}">
            @foreach ($extras['weather'] as $row)
                <div wire:key="weather-{{ $loop->index }}">
                    <p class="truncate text-sm text-gray-300 sm:text-base">{{ $row['day'] }}</p>
                    <p class="my-1 text-3xl" title="{{ $row['label'] }}">{{ $row['icon'] }}</p>
                    <p class="text-lg font-semibold tabular-nums">{{ $row['max'] }}°<span class="font-normal text-gray-300"> {{ $row['min'] }}°</span></p>
                    @if ($row['rain'] >= 20)
                        <p class="text-sm text-sky-300">💧 {{ $row['rain'] }} %</p>
                    @endif
                </div>
            @endforeach
        </section>
    @else
        <section wire:key="extra-{{ $panel }}">
            <h2 class="mb-3 text-xl font-semibold text-gray-200 sm:text-2xl">{{ $panels[$panel]['icon'] }} {{ $panels[$panel]['label'] }}</h2>
            <div class="rounded-2xl p-4 sm:p-5 {{ $card }}">
                @foreach ($extras[$panel] as $row)
                    <p wire:key="extra-{{ $panel }}-{{ $loop->index }}" class="flex gap-3 py-1.5 text-base sm:text-xl">
                        <span class="w-28 shrink-0 text-indigo-300">{{ $row['day'] }}</span>
                        @if ($panel === 'birthdays')
                            <span>{{ $row['name'] }}@if ($row['turns'])<span class="text-gray-300"> · {{ __('turns :age', ['age' => $row['turns']]) }}</span>@endif</span>
                        @else
                            <span>@if ($row['time'] ?? null)<span class="tabular-nums text-gray-300">{{ $row['time'] }}</span> @endif{{ $row['title'] }}</span>
                        @endif
                    </p>
                @endforeach
            </div>
        </section>
    @endif
@endforeach
