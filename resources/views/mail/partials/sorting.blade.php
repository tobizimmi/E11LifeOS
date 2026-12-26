{{-- Sheet: archive periods, own rules, newsletters and what was moved. Rendered inside the mail component ($this). --}}
@use('App\Enums\MailCategory')
@use('App\Enums\MailMark')
@use('App\Models\MailRule')
@use('App\Support\Mail\MailTidy')
@php
    $select = 'rounded-lg border-gray-300 text-sm dark:border-gray-600 dark:bg-gray-900 dark:text-gray-200';
    $heading = 'font-semibold text-gray-900 dark:text-gray-100';
    $quiet = 'text-xs text-gray-500 dark:text-gray-400';
@endphp
<x-sheet close="closeSorting" :label="__('Sorting & archive')" size="lg" wire:key="mail-sorting">
    <x-slot:header><strong class="text-base text-gray-900 dark:text-gray-100">{{ __('Sorting & archive') }}</strong></x-slot:header>
    <div class="space-y-5 text-sm text-gray-700 dark:text-gray-300">
        <x-section-nav area="mail" :label="__('Sorting & archive')" :active="$sortingTab" tabProperty="sortingTab" :groups="['' => ['tidy' => ['🗄', __('Archive')], 'rules' => ['⚙️', __('Rules')], 'lists' => ['📰', __('Newsletters')], 'moves' => ['↩️', __('Moved')]]]" />
        @if ($flash)<p class="rounded-lg bg-emerald-50 px-3 py-2 text-emerald-900 dark:bg-emerald-900/40 dark:text-emerald-100" role="status">{{ $flash }}</p>@endif

        @if ($sortingTab === 'tidy')
            <p>{{ __('Mails that did their job go to the archive of your mailbox after a while – never to the trash. Starred and personal mails always stay, and so do receipts you have not opened.') }}</p>
            @foreach ($this->accounts as $account)
                <section class="space-y-3 rounded-xl bg-gray-50 p-4 dark:bg-gray-900/50" wire:key="tidy-{{ $account->id }}">
                    <div class="flex flex-wrap items-center gap-3">
                        <h3 class="{{ $heading }} flex min-w-0 flex-1 items-center gap-2"><span class="h-3 w-3 shrink-0 rounded-full" style="background-color: {{ $account->displayColor() }}" aria-hidden="true"></span><span class="truncate">{{ $account->label }}</span></h3>
                        <select wire:change="setTidyMode({{ $account->id }}, $event.target.value)" aria-label="{{ __('Archive') }}" class="{{ $select }}">
                            @foreach ([MailTidy::SUGGEST => __('Only suggest'), MailTidy::AUTO => __('Automatically'), MailTidy::OFF => __('Off')] as $mode => $text)<option value="{{ $mode }}" @selected($account->tidy_mode === $mode)>{{ $text }}</option>@endforeach
                        </select>
                    </div>
                    <ul class="space-y-2">
                        @foreach (MailCategory::cases() as $category)
                            @php($days = $account->tidyDays($category))
                            <li class="flex flex-wrap items-center gap-x-3 gap-y-1" wire:key="tidy-{{ $account->id }}-{{ $category->value }}">
                                <span class="min-w-0 flex-1 basis-32">{{ $category->label() }}</span>
                                @if ($category === MailCategory::Personal)
                                    <span class="{{ $quiet }}">{{ __('always stays') }}</span>
                                @else
                                    <select wire:change="setTidyDays({{ $account->id }}, '{{ $category->value }}', $event.target.value)" aria-label="{{ __('Archive after, :group', ['group' => $category->label()]) }}" class="{{ $select }}" @disabled($account->tidy_mode === MailTidy::OFF)>
                                        @foreach (collect([1, 3, 7, 14, 30, 60, 90, 180])->push($days)->filter()->unique()->sort() as $option)<option value="{{ $option }}" @selected($days === $option)>{{ trans_choice('after :count day|after :count days', $option) }}</option>@endforeach
                                        <option value="" @selected($days === null)>{{ __('stays') }}</option>
                                    </select>
                                @endif
                                <label class="flex min-h-9 items-center gap-1.5 {{ $quiet }}"><input type="checkbox" wire:click="toggleNotifyGroup({{ $account->id }}, '{{ $category->value }}')" @checked(in_array($category->value, $account->notifyGroups(), true)) @disabled(! $account->notify_new_mail) class="rounded-sm border-gray-300 text-indigo-600 dark:border-gray-600 dark:bg-gray-900"> {{ __('Notify') }}</label>
                            </li>
                        @endforeach
                        <li class="flex flex-wrap items-center gap-x-3 gap-y-1" wire:key="tidy-{{ $account->id }}-unimportant">
                            <span class="min-w-0 flex-1 basis-32">{{ MailMark::Unimportant->label() }}</span>
                            <select wire:change="setTidyDays({{ $account->id }}, 'unimportant', $event.target.value)" aria-label="{{ __('Archive after, :group', ['group' => MailMark::Unimportant->label()]) }}" class="{{ $select }}" @disabled($account->tidy_mode === MailTidy::OFF)>
                                @foreach (collect([1, 3, 7, 14, 30])->push($account->unimportantDays())->filter()->unique()->sort() as $option)<option value="{{ $option }}" @selected($account->unimportantDays() === $option)>{{ trans_choice('after :count day|after :count days', $option) }}</option>@endforeach
                                <option value="" @selected($account->unimportantDays() === null)>{{ __('stays') }}</option>
                            </select>
                        </li>
                    </ul>
                    @if (($this->dueCounts[$account->id] ?? 0) > 0)
                        <details class="rounded-lg bg-white p-3 dark:bg-gray-800">
                            <summary class="min-h-6 cursor-pointer font-medium text-gray-900 dark:text-gray-100">{{ trans_choice(':count mail is ready for the archive|:count mails are ready for the archive', $this->dueCounts[$account->id]) }}</summary>
                            <ul class="mt-2 space-y-1">
                                @foreach ($this->duePreview($account) as $mail)<li class="flex gap-2"><span class="min-w-0 flex-1 truncate">{{ $mail->fromLabel() }}: {{ $mail->subject }}</span><span class="{{ $quiet }} shrink-0">{{ $mail->date?->isoFormat('D.M.') }}</span></li>@endforeach
                                @if ($this->dueCounts[$account->id] > 8)<li class="{{ $quiet }}">{{ __('and :count more', ['count' => $this->dueCounts[$account->id] - 8]) }}</li>@endif
                            </ul>
                        </details>
                        <button type="button" wire:click="tidyNow({{ $account->id }})" wire:loading.attr="disabled" wire:target="tidyNow" class="min-h-10 rounded-lg bg-indigo-600 px-4 font-medium text-white hover:bg-indigo-500 disabled:opacity-50"><span wire:loading.remove wire:target="tidyNow">{{ $this->dueCounts[$account->id] > 200 ? __('Archive the first 200') : __('Archive now') }}</span><span wire:loading wire:target="tidyNow">{{ __('Archiving …') }}</span></button>
                    @endif
                    <button type="button" wire:click="loadOlder({{ $account->id }})" wire:loading.attr="disabled" wire:target="loadOlder" class="block min-h-9 text-left text-indigo-600 underline disabled:opacity-50 dark:text-indigo-300"><span wire:loading.remove wire:target="loadOlder">{{ __('Load 50 older mails to tidy them up as well') }}</span><span wire:loading wire:target="loadOlder">{{ __('Loading …') }}</span></button>
                </section>
            @endforeach
            <label class="flex min-h-10 items-center gap-2"><input type="checkbox" wire:click="toggleGroups" @checked(auth()->user()->mail_groups !== false) class="rounded-sm border-gray-300 text-indigo-600 dark:border-gray-600 dark:bg-gray-900"> {{ __('Show the inbox in groups') }}</label>
            <section class="space-y-2">
                <h3 class="{{ $heading }}">{{ __('Swipe actions') }}</h3>
                @foreach (['right' => __('Swipe right').' →', 'left' => '← '.__('Swipe left')] as $side => $text)
                    <label class="flex flex-wrap items-center gap-x-3 gap-y-1"><span class="min-w-0 flex-1 basis-32">{{ $text }}</span>
                        <select wire:change="saveSwipe('{{ $side }}', $event.target.value)" class="{{ $select }}">@foreach (\App\Support\Mail\MailSwipeActions::all() as $key => $action)<option value="{{ $key }}" @selected($this->swipe[$side.'Key'] === $key)>{{ trim($action['icon'].' '.$action['label']) }}</option>@endforeach</select></label>
                @endforeach
            </section>

        @elseif ($sortingTab === 'rules')
            <p>{{ __('Your rules win over the automatic sorting. The group also applies to mails that are already in the inbox, the actions only to new ones.') }}</p>
            <form wire:submit="addRule" class="space-y-3 rounded-xl bg-gray-50 p-4 dark:bg-gray-900/50">
                <div class="grid gap-3 sm:grid-cols-2">
                    <label class="block">{{ __('If') }}<select wire:model="rule.field" class="{{ $select }} mt-1 w-full">@foreach (MailRule::FIELDS as $field)<option value="{{ $field }}">{{ MailRule::fieldLabel($field) }}</option>@endforeach</select></label>
                    <label class="block">{{ __('Search text') }}<input type="text" wire:model="rule.value" placeholder="{{ __('e.g. shop@example.com') }}" class="{{ $select }} mt-1 w-full"></label>
                    <label class="block">{{ __('Sort into') }}<select wire:model="rule.category" class="{{ $select }} mt-1 w-full"><option value="">{{ __('do not change') }}</option>@foreach (MailCategory::cases() as $category)<option value="{{ $category->value }}">{{ $category->label() }}</option>@endforeach</select></label>
                    @if ($this->accounts->count() > 1)<label class="block">{{ __('Mailbox') }}<select wire:model="rule.account" class="{{ $select }} mt-1 w-full"><option value="">{{ __('all') }}</option>@foreach ($this->accounts as $account)<option value="{{ $account->id }}">{{ $account->label }}</option>@endforeach</select></label>@endif
                </div>
                <div class="flex flex-wrap gap-x-5">
                    @foreach (MailRule::ACTIONS as $action)
                        @continue($action === 'paperless' && ! $this->paperlessConnected)
                        <label class="flex min-h-10 items-center gap-2"><input type="checkbox" wire:model="rule.actions" value="{{ $action }}" class="rounded-sm border-gray-300 text-indigo-600 dark:border-gray-600 dark:bg-gray-900"> {{ MailRule::actionLabel($action) }}</label>
                    @endforeach
                </div>
                <label x-show="$wire.rule.actions.includes('forward')" x-cloak class="block">{{ __('Forward to') }}<input type="email" wire:model="rule.forward" placeholder="{{ __('e.g. shop@example.com') }}" class="{{ $select }} mt-1 w-full">
                    <span class="{{ $quiet }} mt-1 block">{{ __('Every matching new mail then goes to this address by itself, with attachments. Mails that look like codes, passwords or security warnings stay here, and at most :count mails a day are sent.', ['count' => \App\Support\Mail\MailForwarder::PER_DAY]) }}</span></label>
                @foreach (['rule.forward', 'rule.value', 'rule.category', 'rule.field', 'rule.account'] as $field)<x-input-error :messages="$errors->get($field)" />@endforeach
                <x-primary-button>{{ __('Add rule') }}</x-primary-button>
            </form>
            <ul class="divide-y divide-gray-100 dark:divide-gray-700">
                @forelse ($this->rules as $entry)
                    <li class="flex items-center gap-3 py-2.5" wire:key="rule-{{ $entry->id }}">
                        <span class="min-w-0 flex-1"><span class="block break-words">{{ MailRule::fieldLabel($entry->field) }} <strong class="font-semibold text-gray-900 dark:text-gray-100">{{ $entry->value }}</strong></span>
                            <span class="{{ $quiet }}">→ {{ collect([$entry->category?->label(), ...array_map(fn ($action) => MailRule::actionLabel($action), $entry->actions ?? []), $entry->forward_to, $entry->mail_account_id ? $this->accounts->firstWhere('id', $entry->mail_account_id)?->label : null])->filter()->implode(' · ') }}</span></span>
                        <button type="button" wire:click="removeRule({{ $entry->id }})" class="flex h-10 w-10 shrink-0 items-center justify-center text-gray-500 dark:text-gray-400 hover:text-red-600" aria-label="{{ __('Remove') }}"><x-icon name="trash" class="h-5 w-5" /></button>
                    </li>
                @empty
                    <li class="py-2 {{ $quiet }}">{{ __('No rules yet. The easiest way: sort a mail into another group and choose “Yes, always”.') }}</li>
                @endforelse
            </ul>

        @elseif ($sortingTab === 'lists')
            <p>{{ __('Everything you can unsubscribe from, by number of mails in the last six months.') }}</p>
            <ul class="divide-y divide-gray-100 dark:divide-gray-700">
                @forelse ($this->newsletters as $sender)
                    <li class="flex flex-wrap items-center gap-x-4 gap-y-1 py-3" wire:key="list-{{ $sender['hash'] }}">
                        <span class="min-w-0 flex-1 basis-48"><span class="block truncate font-medium text-gray-900 dark:text-gray-100">{{ $sender['sender'] }}</span><span class="{{ $quiet }}">{{ trans_choice(':count mail|:count mails', $sender['count']) }} · {{ __(':count unread', ['count' => $sender['unread']]) }} · {{ __('last on :date', ['date' => $sender['last']]) }}</span></span>
                        @if ($sender['url'])<a href="{{ $sender['url'] }}" target="_blank" rel="noopener noreferrer nofollow" class="inline-flex min-h-10 items-center rounded-lg px-3 font-medium text-indigo-700 ring-1 ring-gray-300 dark:text-indigo-300 dark:ring-gray-600">{{ __('Unsubscribe') }}</a>@endif
                        @if ($sender['inbox'] > 0)<button type="button" wire:click="archiveSender('{{ $sender['hash'] }}')" wire:loading.attr="disabled" wire:target="archiveSender" class="min-h-10 rounded-lg px-3 ring-1 ring-gray-300 disabled:opacity-50 dark:ring-gray-600">{{ __('Archive :count', ['count' => $sender['inbox']]) }}</button>@endif
                    </li>
                @empty
                    <li class="py-2 {{ $quiet }}">{{ __('No newsletters found.') }}</li>
                @endforelse
            </ul>
            <p class="{{ $quiet }}">{{ __('“Unsubscribe” opens the page of the sender. Do not use it for mails you do not know: delete those instead.') }}</p>

        @else
            @php($week = $this->moves->filter(fn ($move) => $move->automatic && ! $move->undone_at && $move->created_at?->isAfter(now()->subWeek()))->count())
            <div class="flex flex-wrap items-center gap-x-4 gap-y-1">
                <p class="min-w-0 flex-1 basis-60">{{ trans_choice(':count mail was archived by the app in the last week.|:count mails were archived by the app in the last week.', $week) }}</p>
                @if ($week > 0)<button type="button" wire:click="undoWeek" wire:loading.attr="disabled" wire:confirm="{{ __('Bring all of them back to the inbox?') }}" class="min-h-10 font-medium text-indigo-600 underline disabled:opacity-50 dark:text-indigo-300">{{ __('Bring all back') }}</button>@endif
            </div>
            <ul class="divide-y divide-gray-100 dark:divide-gray-700">
                @forelse ($this->moves as $move)
                    <li class="flex items-center gap-3 py-2.5" wire:key="move-{{ $move->id }}">
                        <span class="min-w-0 flex-1"><span class="block truncate text-gray-900 dark:text-gray-100">{{ $move->sender }}: {{ $move->subject ?: __('Mail without subject') }}</span>
                            <span class="{{ $quiet }}">{{ collect([$move->created_at?->isoFormat('D. MMM, LT'), '→ '.__($move->to_folder), $move->automatic ? __('automatic') : null, $this->accounts->count() > 1 ? $move->account->label : null])->filter()->implode(' · ') }}</span></span>
                        @if ($move->undone_at)<span class="{{ $quiet }} shrink-0">{{ __('taken back') }}</span>
                        @elseif ($move->message_id)<button type="button" wire:click="undoMove({{ $move->id }})" wire:loading.attr="disabled" class="min-h-10 shrink-0 text-indigo-600 underline disabled:opacity-50 dark:text-indigo-300">{{ __('Undo') }}</button>@endif
                    </li>
                @empty
                    <li class="py-2 {{ $quiet }}">{{ __('Nothing was moved yet.') }}</li>
                @endforelse
            </ul>
        @endif
    </div>
</x-sheet>
