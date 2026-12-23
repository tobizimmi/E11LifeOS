<div class="flex items-baseline justify-between gap-3"><h3 class="{{ $heading }}">{{ __('Insurances') }}</h3><a href="{{ route('insurance.index') }}" wire:navigate class="{{ $more }}">{{ __('Manage') }}</a></div>
<p class="mt-2 text-2xl font-semibold {{ $strong }}">{{ $euro($insurance['monthly']) }} <span class="text-sm font-normal {{ $muted }}">/ {{ __('month') }}</span></p>
@if ($insurance['gaps'] !== [])<p class="mt-1 text-sm text-gray-700 dark:text-gray-300">⚠️ {{ __('Missing: :name', ['name' => implode(', ', array_column($insurance['gaps'], 'label'))]) }}</p>@endif
<ul class="mt-2 {{ $line }}">
    @foreach (array_slice($insurance['rows'], 0, 8) as $row)
        <li><a href="{{ route('insurance.index', ['open' => $row['item_id']]) }}" wire:navigate class="flex justify-between gap-3 py-1.5"><span class="min-w-0 break-words text-gray-800 dark:text-gray-200">{{ $row['icon'] }} {{ $row['title'] }}</span><span class="shrink-0 {{ $strong }}">{{ $euro($row['monthly'], 2) }}</span></a></li>
    @endforeach
</ul>
