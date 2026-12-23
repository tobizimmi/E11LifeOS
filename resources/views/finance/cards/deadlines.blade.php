<h3 class="{{ $heading }}">{{ __('Next deadlines') }}</h3>
<ul class="mt-2 {{ $line }}">
    @forelse ($dates as $date)
        <li><a href="{{ $date['url'] }}" wire:navigate class="flex justify-between gap-3 py-2 hover:underline"><span class="min-w-0 break-words text-gray-800 dark:text-gray-200">{{ $date['icon'] }} {{ $date['title'] }}</span><span class="shrink-0 tabular-nums {{ $muted }}">{{ $date['date']->format('d.m.Y') }}</span></a></li>
    @empty
        <li class="py-2 {{ $muted }}">{{ __('Nothing due in the next six months.') }}</li>
    @endforelse
</ul>
