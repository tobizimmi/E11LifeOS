<div class="flex items-baseline justify-between gap-3"><h3 class="{{ $heading }}">{{ __('Budgets this month') }}</h3><a href="{{ route('finance.index', ['tab' => 'budgets']) }}" wire:navigate class="{{ $more }}">{{ __('Manage') }}</a></div>
<ul class="mt-3 space-y-3 text-sm">
    @forelse ($budgets as $budget)
        <li><span class="flex justify-between gap-3"><span class="min-w-0 text-gray-800 dark:text-gray-200">{{ $budget['icon'] }} {{ $budget['label'] }}</span><span class="shrink-0 {{ $strong }}">{{ $euro($budget['spent']) }} / {{ $euro($budget['available']) }}</span></span><span class="mt-1 block h-2 overflow-hidden rounded-full bg-gray-100 dark:bg-gray-700"><span @class(['block h-full rounded-full', 'bg-rose-500' => $budget['percent'] >= 100, 'bg-amber-500' => $budget['percent'] >= 80 && $budget['percent'] < 100, 'bg-emerald-500' => $budget['percent'] < 80]) style="width: {{ min(100, $budget['percent']) }}%"></span></span></li>
    @empty
        <li class="{{ $muted }}">{{ __('No budgets set up.') }}</li>
    @endforelse
</ul>
