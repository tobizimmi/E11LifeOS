<div class="flex items-baseline justify-between gap-3"><h3 class="{{ $heading }}">{{ __('Latest reports') }}</h3><a href="{{ route('finance-reports.index') }}" wire:navigate class="{{ $more }}">{{ __('Reports') }}</a></div>
<ul class="mt-2 {{ $line }}">
    @forelse ($runs as $run)
        <li><a href="{{ route('finance-reports.download', $run) }}" target="_blank" rel="noopener" class="flex justify-between gap-3 py-2 hover:underline"><span class="min-w-0 break-words text-gray-800 dark:text-gray-200">{{ $run->title }}</span><span class="shrink-0 tabular-nums {{ $muted }}">{{ $run->created_at->format('d.m.Y') }}</span></a></li>
    @empty
        <li class="py-2 {{ $muted }}">{{ __('No reports created yet.') }}</li>
    @endforelse
</ul>
