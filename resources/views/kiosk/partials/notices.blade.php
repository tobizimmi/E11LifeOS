{{-- What stands out today: a celebration, the note for everybody, the next trip; on a phone the weather, too. --}}
<div class="{{ $class }}">
    @if ($party)
        <p wire:key="{{ $place }}-party" class="rounded-full bg-gradient-to-r from-amber-300 to-rose-300 px-5 py-2 text-lg font-semibold text-gray-950">{{ $party['kind'] === 'birthday' ? '🎂' : '🎆' }} {{ $party['text'] }}</p>
    @endif
    @if (! empty($extras['note']))
        <p wire:key="{{ $place }}-note" class="min-w-0 rounded-3xl border border-amber-200/30 bg-amber-200/15 px-5 py-2 text-lg text-amber-50 backdrop-blur-xl">📌 <span class="whitespace-pre-line">{{ $extras['note'] }}</span></p>
    @endif
    @if (! empty($extras['trip']))
        <p wire:key="{{ $place }}-trip" class="rounded-full border border-white/10 bg-white/10 px-5 py-2 text-lg backdrop-blur-xl">✈️ {{ $extras['trip']['days'] === 0 ? __(':trip has begun', ['trip' => $extras['trip']['title']]) : trans_choice(':count day until :trip|:count days until :trip', $extras['trip']['days'], ['trip' => $extras['trip']['title']]) }}</p>
    @endif
    @if ($place === 'page' && ! empty($extras['weather']))
        <p wire:key="page-weather" class="rounded-full border border-white/10 bg-white/10 px-5 py-2 text-lg tabular-nums backdrop-blur-xl">{{ $extras['weather'][0]['icon'] }} {{ $extras['weather'][0]['max'] }}° <span class="text-white/60">{{ $extras['weather'][0]['min'] }}°</span></p>
    @endif
</div>
