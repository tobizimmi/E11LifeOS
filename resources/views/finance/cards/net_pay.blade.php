<div class="flex items-baseline justify-between gap-3"><h3 class="{{ $heading }}">{{ __('My net pay') }}</h3><a href="{{ route('finance.net-pay') }}" wire:navigate class="{{ $more }}">{{ __('Details') }}</a></div>
@if ($plan['net'] && $plan['months'] !== [])
    @php($month = $plan['months'][0])
    <p class="mt-1 text-sm {{ $muted }}">{{ $month['label'] }}: {{ __(':reached of :count goals reached', ['reached' => $month['reached'], 'count' => count($plan['goals'])]) }}</p>
    <ul class="mt-3 space-y-2 text-sm">
        @foreach ($plan['goals'] as $goal)
            @php($cell = $month['cells'][$goal['key']])
            <li class="flex items-center justify-between gap-3"><span class="min-w-0 text-gray-800 dark:text-gray-200">{{ $goal['icon'] }} {{ $goal['label'] }}</span><span class="shrink-0 {{ $strong }}"><span aria-hidden="true">{{ $cell['reached'] ? '✓' : '✕' }}</span><span class="sr-only">{{ $cell['reached'] ? __('reached') : __('missed') }}</span> {{ $euro($cell['amount']) }} / {{ $euro($cell['target']) }}</span></li>
        @endforeach
    </ul>
@else
    <p class="mt-2 text-sm {{ $muted }}">{{ __('Needs at least one full month with a salary in your bookings.') }}</p>
@endif
