<div class="flex items-baseline justify-between gap-3"><h3 class="{{ $heading }}">{{ __('Savings goals') }}</h3>@if ($may('net_worth'))<a href="{{ route('net-worth.index') }}" wire:navigate class="{{ $more }}">{{ __('Manage') }}</a>@endif</div>
<ul class="mt-3 space-y-3 text-sm">
    @forelse ($goals as $goal)
        <li><span class="flex justify-between gap-3"><span class="min-w-0 break-words text-gray-800 dark:text-gray-200">{{ $goal->icon }} {{ $goal->name }}</span><span class="shrink-0 {{ $strong }}">{{ $euro($goal->savedSoFar()) }} / {{ $euro($goal->target_amount) }}</span></span><span class="mt-1 block h-2 overflow-hidden rounded-full bg-gray-100 dark:bg-gray-700"><span class="block h-full rounded-full bg-indigo-500" style="width: {{ $goal->progress() }}%"></span></span></li>
    @empty
        <li class="{{ $muted }}">{{ __('No savings goals yet.') }}</li>
    @endforelse
</ul>
