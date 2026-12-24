<div class="flex items-baseline justify-between gap-3"><h3 class="{{ $heading }}">{{ __('Fixed costs') }}</h3>@if ($may('contracts'))<a href="{{ route('contracts.index') }}" wire:navigate class="{{ $more }}">{{ __('Contracts') }}</a>@endif</div>
<p class="mt-2 text-2xl font-semibold {{ $strong }}">{{ $euro($total) }} <span class="text-sm font-normal {{ $muted }}">/ {{ __('month') }}</span></p>
<dl class="mt-2 {{ $line }}">
    @foreach (['🛡️ '.__('Insurances') => $insurances, '📄 '.__('Other contracts') => $contracts, '💳 '.__('Loans & leasing') => $instalments] as $term => $value)
        <div class="flex justify-between gap-3 py-2"><dt class="text-gray-700 dark:text-gray-300">{{ $term }}</dt><dd class="{{ $strong }}">{{ $euro($value) }}</dd></div>
    @endforeach
</dl>
