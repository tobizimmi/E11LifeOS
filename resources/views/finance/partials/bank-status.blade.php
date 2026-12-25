{{-- How the bank connections are doing ($bankStatus from App\Support\Banking\BankStatus). --}}
@use('App\Support\Banking\BankStatus')
<section class="rounded-2xl bg-white p-5 shadow-xs dark:bg-gray-800" aria-labelledby="bank-status">
    <div class="flex flex-wrap items-baseline justify-between gap-2">
        <h3 id="bank-status" class="font-semibold text-gray-900 dark:text-gray-100">{{ __('Bank connections') }}</h3>
        <a href="{{ route('portfolio.banking') }}" wire:navigate class="min-h-9 py-2 text-sm text-indigo-700 underline dark:text-indigo-300">{{ __('Manage') }}</a>
    </div>
    <ul class="mt-2 divide-y divide-gray-100 dark:divide-gray-700">
        @foreach ($bankStatus as $bank)
            <li class="flex flex-wrap items-center gap-x-3 gap-y-1 py-2.5 text-sm">
                <span @class(['h-2.5 w-2.5 shrink-0 rounded-full', 'bg-emerald-500' => $bank['state'] === BankStatus::OK, 'bg-amber-500' => $bank['state'] === BankStatus::SOON, 'bg-red-500' => in_array($bank['state'], [BankStatus::ACTION, BankStatus::ERROR], true)]) aria-hidden="true"></span>
                <span class="min-w-0 flex-1 basis-44">
                    <span class="block font-medium break-words text-gray-900 dark:text-gray-100">{{ $bank['name'] }}</span>
                    <span class="line-clamp-2 text-xs break-words text-gray-500 dark:text-gray-400">{{ $bank['text'] }}{{ $bank['synced_at'] ? ' · '.__('fetched :when', ['when' => $bank['synced_at']->diffForHumans()]) : '' }}</span>
                </span>
                @if ($bank['action'])
                    {{-- Leads to the bank or into the protected area: a normal page load. --}}
                    <a href="{{ $bank['url'] }}" @class(['inline-flex min-h-10 items-center rounded-lg px-3 font-medium', 'bg-indigo-600 text-white hover:bg-indigo-700' => $bank['state'] !== BankStatus::ERROR, 'text-indigo-700 ring-1 ring-indigo-200 dark:text-indigo-300 dark:ring-indigo-800' => $bank['state'] === BankStatus::ERROR])>{{ $bank['action'] }}</a>
                @endif
            </li>
        @endforeach
    </ul>
</section>
