<div class="flex items-baseline justify-between gap-3"><h3 class="{{ $heading }}">{{ __('Loans & leasing') }}</h3><a href="{{ route('financing.index') }}" wire:navigate class="{{ $more }}">{{ __('Manage') }}</a></div>
@if ($financing['debt'] <= 0 && $financing['leasing']->isEmpty())
    <p class="mt-2 text-sm {{ $muted }}">{{ __('No loans or leasing contracts yet.') }}</p>
@else
    <dl class="mt-3 grid grid-cols-3 gap-3 text-sm">
        @foreach ([__('Debts') => $euro($financing['debt']), __('Per month') => $euro($financing['monthly'] + $financing['leasing_monthly']), __('Debt-free') => $financing['debt_free_on']?->translatedFormat('M Y') ?? '–'] as $term => $value)
            <div class="min-w-0"><dt class="{{ $muted }}">{{ $term }}</dt><dd class="text-base font-semibold sm:text-lg {{ $strong }}">{{ $value }}</dd></div>
        @endforeach
    </dl>
    <ul class="mt-3 space-y-2 text-sm">
        @foreach ([...$financing['loans'], ...$financing['leasing']] as $contract)
            <li><a href="{{ route('financing.index', ['open' => $contract->id]) }}" wire:navigate class="block"><span class="flex justify-between gap-3"><span class="min-w-0 break-words text-gray-800 dark:text-gray-200">{{ $contract->icon() }} {{ $contract->name }}</span><span class="shrink-0 {{ $strong }}">{{ $contract->isLeasing() ? $euro($contract->monthly_rate).' / '.__('month') : $euro($contract->remainingDebt()) }}</span></span><span class="mt-1 block h-1.5 overflow-hidden rounded-full bg-gray-100 dark:bg-gray-700"><span class="block h-full rounded-full bg-emerald-500" style="width: {{ $contract->progress() }}%"></span></span></a></li>
        @endforeach
        @foreach ($financing['property'] as $loan)
            <li class="flex justify-between gap-3"><span class="min-w-0 break-words text-gray-800 dark:text-gray-200">🏠 {{ $loan['label'] }}</span><span class="shrink-0 {{ $strong }}">{{ $euro($loan['debt']) }}</span></li>
        @endforeach
    </ul>
@endif
