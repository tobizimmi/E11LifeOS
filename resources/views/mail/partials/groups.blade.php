{{-- The groups of the inbox, mails put aside, and what is ready for the archive. Rendered inside the mail component ($this). --}}
@use('App\Enums\MailCategory')
@use('App\Support\Mail\MailThreads')
@php
    $emoji = ['personal' => '👤', 'newsletter' => '📰', 'receipt' => '🧾', 'notice' => '🔔'];
    $due = array_sum(array_intersect_key($this->dueCounts, array_flip($this->selectedAccount ? [$this->selectedAccount->id] : $this->accounts->modelKeys())));
    $suggesting = ($this->selectedAccount ? collect([$this->selectedAccount]) : $this->accounts)->contains('tidy_mode', 'suggest');
@endphp
<div @class(['mb-3 space-y-2', 'hidden lg:block' => $this->openMessage]) wire:key="mail-groups">
    @if ($this->isGrouped)
        <x-section-nav :label="__('Groups of the inbox')" :active="$group"
            :groups="['' => collect(MailCategory::cases())->mapWithKeys(fn ($category) => [$category->value => [$emoji[$category->value], $category->label(), null, $this->groups[$category->value]['unread'] ?: null, 'showGroup(\''.$category->value.'\')']])->all()]" />
    @endif

    <div class="flex flex-wrap items-center gap-x-4 gap-y-1 text-sm">
        @if ($folder === MailThreads::SNOOZED)
            <button type="button" wire:click="{{ $selectedAccountId ? 'selectAccount('.$selectedAccountId.')' : 'selectAll' }}" class="min-h-9 font-medium text-indigo-600 dark:text-indigo-300">← {{ __('INBOX') }}</button>
            <span class="text-gray-600 dark:text-gray-300">⏰ {{ __('Put aside for later') }}</span>
        @elseif ($this->snoozedCount > 0)
            <button type="button" wire:click="showSnoozed" class="min-h-9 text-gray-600 underline-offset-2 hover:underline dark:text-gray-300">⏰ {{ trans_choice(':count mail put aside|:count mails put aside', $this->snoozedCount) }}</button>
        @endif
        <button type="button" wire:click="openSorting" class="ms-auto inline-flex min-h-9 items-center gap-1.5 text-gray-600 hover:text-gray-900 dark:text-gray-300 dark:hover:text-gray-100"><x-icon name="adjustments-horizontal" class="h-4 w-4" /> {{ __('Sorting & archive') }}</button>
    </div>

    @if ($due > 0 && $suggesting && $this->isGrouped)
        <div class="rounded-xl bg-amber-50 p-3 text-sm text-amber-950 dark:bg-amber-900/30 dark:text-amber-100" wire:key="due">
            <p>🗄 {{ trans_choice(':count mail has done its job and can go to the archive.|:count mails have done their job and can go to the archive.', $due) }}</p>
            <div class="mt-1.5 flex flex-wrap items-center gap-x-4 gap-y-1">
                <button type="button" wire:click="openSorting('tidy')" class="min-h-9 underline">{{ __('Have a look') }}</button>
                <button type="button" wire:click="tidyNow" wire:loading.attr="disabled" wire:target="tidyNow,tidyAutomatically" class="min-h-9 font-semibold underline disabled:opacity-50">{{ __('Archive now') }}</button>
                <button type="button" wire:click="tidyAutomatically" wire:loading.attr="disabled" wire:target="tidyNow,tidyAutomatically" wire:confirm="{{ __('From now on the app archives such mails by itself after the chosen time. Nothing is ever deleted, and you can take everything back. Switch it on?') }}" class="min-h-9 underline disabled:opacity-50">{{ __('Always do this automatically') }}</button>
                <span wire:loading wire:target="tidyNow,tidyAutomatically" class="text-xs">{{ __('Archiving …') }}</span>
            </div>
        </div>
    @endif
</div>
