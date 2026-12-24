{{-- Sheet: sent mails that still need an answer. Rendered inside the mail component ($this). --}}
<x-sheet close="closeWaits" :label="__('Waiting for an answer')" size="lg" wire:key="mail-waits">
    <x-slot:header><strong class="text-base text-gray-900 dark:text-gray-100">{{ __('Waiting for an answer') }}</strong></x-slot:header>
    <div class="space-y-4 text-sm text-gray-700 dark:text-gray-300">
        <p>{{ __('As soon as somebody answers, the entry disappears by itself. Out-of-office mails do not count.') }}</p>
        <ul class="divide-y divide-gray-100 dark:divide-gray-700">
            @forelse ($this->waits as $wait)
                <li class="flex flex-wrap items-center gap-x-3 gap-y-2 py-3" wire:key="wait-{{ $wait->id }}">
                    <span class="min-w-0 flex-1 basis-52">
                        <span class="block truncate font-medium text-gray-900 dark:text-gray-100">{{ $wait->subject ?: __('Mail without subject') }}</span>
                        <span class="block truncate">{{ $wait->toLabel() }}</span>
                        <span @class(['text-xs', 'text-amber-700 dark:text-amber-300' => $wait->isOverdue(), 'text-gray-500 dark:text-gray-400' => ! $wait->isOverdue()])>{{ __('sent on :date', ['date' => $wait->sent_at->isoFormat('D. MMM')]) }} · {{ $wait->isOverdue() ? __('no answer yet') : __('Reminder on :date', ['date' => $wait->remind_at->isoFormat('dd, D. MMM')]) }}</span>
                    </span>
                    @if ($wait->account->smtp_host)<button type="button" wire:click="followUp({{ $wait->id }})" class="min-h-10 rounded-lg bg-indigo-600 px-3 font-medium text-white hover:bg-indigo-500">{{ __('Follow up') }}</button>@endif
                    <button type="button" wire:click="endWait({{ $wait->id }})" class="min-h-10 rounded-lg px-3 ring-1 ring-gray-300 dark:ring-gray-600">{{ __('Done') }}</button>
                </li>
            @empty
                <li class="py-2 text-gray-500 dark:text-gray-400">{{ __('You are not waiting for any answer.') }}</li>
            @endforelse
        </ul>
        <p class="text-xs text-gray-500 dark:text-gray-400">{{ __('Start it while writing (“Remind me if nobody answers”) or in a mail of the sent folder.') }}</p>
    </div>
</x-sheet>
