{{-- The groups of the inbox, mails put aside, and what is ready for the archive. Rendered inside the mail component ($this). --}}
@use('App\Enums\MailCategory')
@use('App\Enums\MailMark')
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

    @if ($folder === 'INBOX' && trim($search) === '')
        {{-- What the member decided about: to do, for later, unimportant --}}
        <div class="flex gap-2 text-sm" role="group" aria-label="{{ __('Your lists') }}">
            @foreach (MailMark::cases() as $mark)
                <button type="button" wire:click="showGroup('{{ $group === $mark->value ? 'personal' : $mark->value }}')" aria-pressed="{{ $group === $mark->value ? 'true' : 'false' }}" @class(['inline-flex min-h-10 min-w-0 flex-1 items-center justify-center gap-1 rounded-xl px-2 sm:flex-none sm:px-4', 'bg-indigo-600 text-white' => $group === $mark->value, 'bg-white text-gray-700 ring-1 ring-gray-200 hover:bg-gray-50 dark:bg-gray-900 dark:text-gray-200 dark:ring-gray-700 dark:hover:bg-gray-800' => $group !== $mark->value])>
                    <span aria-hidden="true" class="max-sm:hidden">{{ $mark->icon() }}</span><span class="truncate">{{ $mark->label() }}</span>@if ($this->marks[$mark->value] > 0)<span class="text-xs opacity-75">{{ $this->marks[$mark->value] }}</span>@endif
                </button>
            @endforeach
        </div>
    @endif

    <div class="flex flex-wrap items-center gap-x-4 gap-y-1 text-sm">
        @if ($folder === MailThreads::SNOOZED)
            <button type="button" wire:click="{{ $selectedAccountId ? 'selectAccount('.$selectedAccountId.')' : 'selectAll' }}" class="min-h-9 font-medium text-indigo-600 dark:text-indigo-300">← {{ __('INBOX') }}</button>
            <span class="text-gray-600 dark:text-gray-300">⏰ {{ __('Put aside for later') }}</span>
        @elseif ($this->snoozedCount > 0)
            <button type="button" wire:click="showSnoozed" class="min-h-9 text-gray-600 underline-offset-2 hover:underline dark:text-gray-300">⏰ {{ trans_choice(':count mail put aside|:count mails put aside', $this->snoozedCount) }}</button>
        @endif
        @if ($this->waits->isNotEmpty())
            @php($overdue = $this->waits->filter->isOverdue()->count())
            <button type="button" wire:click="openWaits" @class(['min-h-9 text-start underline-offset-2 hover:underline max-sm:order-last max-sm:basis-full', 'font-medium text-amber-700 dark:text-amber-300' => $overdue > 0, 'text-gray-600 dark:text-gray-300' => $overdue === 0])>⏳ {{ $overdue > 0 ? trans_choice(':count mail without an answer|:count mails without an answer', $overdue) : trans_choice('Waiting for :count answer|Waiting for :count answers', $this->waits->count()) }}</button>
        @endif
        @if ($group === 'unimportant' && $this->marks['unimportant'] > 0)
            <button type="button" wire:click="archiveUnimportant" wire:loading.attr="disabled" class="min-h-9 font-medium text-indigo-600 disabled:opacity-50 dark:text-indigo-300">🗄 {{ __('Archive all') }}</button>
        @elseif ($folder === 'INBOX' && ! $this->messages['rows']->isEmpty() && trim($search) === '')
            <button type="button" wire:click="startWalking" class="min-h-9 font-medium text-indigo-600 dark:text-indigo-300">▶ {{ __('Go through one by one') }}</button>
        @endif
        @if (! $this->messages['rows']->isEmpty())<button type="button" x-on:click="picking ? pickStop() : picking = true" :aria-pressed="picking" class="min-h-9 font-medium text-indigo-600 dark:text-indigo-300">{{ __('Select mails') }}</button>@endif
        <button type="button" wire:click="openSorting" class="ms-auto inline-flex min-h-9 items-center gap-1.5 text-gray-600 hover:text-gray-900 dark:text-gray-300 dark:hover:text-gray-100"><x-icon name="adjustments-horizontal" class="h-4 w-4" /> <span class="max-sm:sr-only">{{ __('Sorting & archive') }}</span></button>
        <x-help-button class="-mx-2 -my-1" />
    </div>

    @if ($due > 0 && $suggesting && $this->isGrouped && ! MailMark::tryFrom($group))
        <div class="flex items-center gap-x-4 rounded-xl bg-amber-50 px-3 text-sm text-amber-950 dark:bg-amber-900/30 dark:text-amber-100" wire:key="due">
            <button type="button" wire:click="openSorting('tidy')" class="min-h-10 min-w-0 flex-1 text-left hover:underline">🗄 {{ trans_choice(':count mail for the archive|:count mails for the archive', $due) }}</button>
            <button type="button" wire:click="tidyAutomatically" wire:loading.attr="disabled" wire:target="tidyNow,tidyAutomatically" wire:confirm="{{ __('From now on the app archives such mails by itself after the chosen time. Nothing is ever deleted, and you can take everything back. Switch it on?') }}" class="min-h-10 shrink-0 underline disabled:opacity-50 max-sm:hidden">{{ __('Always do this automatically') }}</button>
            <button type="button" wire:click="tidyNow" wire:loading.attr="disabled" wire:target="tidyNow,tidyAutomatically" class="min-h-10 shrink-0 font-semibold underline disabled:opacity-50"><span wire:loading.remove wire:target="tidyNow,tidyAutomatically">{{ __('Archive them') }}</span><span wire:loading wire:target="tidyNow,tidyAutomatically">{{ __('Archiving …') }}</span></button>
        </div>
    @endif
</div>
