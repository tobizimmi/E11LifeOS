<div class="flex items-baseline justify-between gap-3"><h3 class="{{ $heading }}">{{ __('All accounts and assets') }}</h3>@if ($may('net_worth'))<a href="{{ route('net-worth.index') }}" wire:navigate class="{{ $more }}">{{ __('Edit') }}</a>@endif</div>
@forelse (array_filter($groups, fn (array $group) => $group['rows'] !== []) as $group)
    <p class="mt-4 flex justify-between gap-3 text-sm font-medium text-gray-900 dark:text-gray-100"><span>{{ $group['icon'] }} {{ $group['label'] }}</span><span class="tabular-nums">{{ $euro($group['liability'] ? -$group['total'] : $group['total']) }}</span></p>
    <ul class="mt-1 {{ $line }}">
        @foreach ($group['rows'] as $row)
            <li class="flex justify-between gap-3 py-1.5"><span class="min-w-0 break-words text-gray-700 dark:text-gray-300">{{ $row['label'] }}</span><span class="shrink-0 {{ $strong }}">{{ $euro($row['value']) }}</span></li>
        @endforeach
    </ul>
@empty
    <p class="mt-2 text-sm {{ $muted }}">{{ __('Nothing entered yet.') }}</p>
@endforelse
