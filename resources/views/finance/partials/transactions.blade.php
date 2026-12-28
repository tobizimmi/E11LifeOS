{{-- Finance bookings tab (variables from finance/index: $transactions, $transactionCount, $documentCounts, $rules, $categories, $euro, $aiAvailable, $receiptAiAvailable). --}}
@php
    $groupLabels = ['income' => __('Income'), 'needs' => __('Needs'), 'wants' => __('Wishes & lifestyle'), 'savings' => __('Saving'), 'transfer' => __('Transfers')];
    $groupedCategories = collect($categories)->groupBy('group', preserveKeys: true);
@endphp

<div class="space-y-5">
    @if ($onlyTransaction > 0)
        <p class="flex flex-wrap items-center justify-between gap-2 rounded-xl bg-white px-4 py-3 text-sm text-gray-700 shadow-xs dark:bg-gray-800 dark:text-gray-200">{{ __('You see one booking.') }} <button type="button" wire:click="$set('onlyTransaction', 0)" class="font-medium text-indigo-600 dark:text-indigo-300">{{ __('Show all bookings') }}</button></p>
    @endif
    <div class="flex flex-wrap items-center gap-3">
        <input type="search" wire:model.live.debounce.300ms="search" placeholder="{{ __('Search payee or purpose …') }}" aria-label="{{ __('Search') }}"
               class="w-full min-w-0 rounded-lg border-gray-300 text-sm sm:w-auto sm:grow sm:basis-64 dark:border-gray-600 dark:bg-gray-900 dark:text-gray-200">
        <select wire:model.live="categoryFilter" aria-label="{{ __('Category') }}" class="min-w-0 max-w-full rounded-lg sm:max-w-60 border-gray-300 text-sm dark:border-gray-600 dark:bg-gray-900 dark:text-gray-200">
            <option value="">{{ __('All categories') }}</option>
            @foreach ($groupedCategories as $group => $items)
                <optgroup label="{{ $groupLabels[$group] ?? $group }}">
                    @foreach ($items as $key => $category)
                        <option value="{{ $key }}">{{ $category['icon'] }} {{ $category['label'] }}</option>
                    @endforeach
                </optgroup>
            @endforeach
        </select>
        <select wire:model.live="documentFilter" aria-label="{{ __('Documents') }}" class="min-w-0 max-w-full rounded-lg sm:max-w-60 border-gray-300 text-sm dark:border-gray-600 dark:bg-gray-900 dark:text-gray-200">
            <option value="">🗂 {{ __('With and without documents') }}</option>
            <option value="with">📎 {{ __('With document') }}</option>
            <option value="without">∅ {{ __('Without document') }}</option>
        </select>
        @unless ($manualOpen)
            <button type="button" wire:click="openManual" class="rounded-lg px-3 py-2 text-sm ring-1 ring-gray-300 hover:bg-gray-50 dark:text-gray-200 dark:ring-gray-600 dark:hover:bg-gray-700">🧾 {{ __('Add receipt') }}</button>
        @endunless
        @if ($aiAvailable)
            <button type="button" wire:click="categorizeWithAi" wire:loading.attr="disabled" wire:target="categorizeWithAi"
                    class="rounded-lg px-3 py-2 text-sm text-indigo-600 ring-1 ring-indigo-200 hover:bg-indigo-50 disabled:opacity-50 dark:text-indigo-300 dark:ring-indigo-800 dark:hover:bg-gray-700">
                <span wire:loading.remove wire:target="categorizeWithAi">✨ {{ __('AI: categorize open bookings') }}</span>
                <span wire:loading wire:target="categorizeWithAi">{{ __('Categorizing …') }}</span>
            </button>
        @endif
    </div>

    @if ($manualSaved && ! $manualOpen)
        <p class="rounded-xl bg-green-50 px-4 py-2.5 text-sm text-green-800 dark:bg-green-900/30 dark:text-green-200" role="status">✓ {{ __('Expense saved.') }}</p>
    @endif

    @if ($manualOpen)
        <x-drop-zone model="receiptPhoto" :label="__('Drop the receipt here')">
        <section class="rounded-2xl bg-white p-5 shadow-xs dark:bg-gray-800" aria-labelledby="manual-heading">
            <div class="flex items-center justify-between gap-2">
                <h3 id="manual-heading" class="font-semibold text-gray-900 dark:text-gray-100">🧾 {{ __('Add receipt or cash expense') }}</h3>
                <button type="button" wire:click="closeManual" class="text-sm text-gray-500 hover:text-gray-800 dark:hover:text-gray-200" aria-label="{{ __('Close') }}"><x-icon name="x-mark" class="h-4 w-4" stroke-width="2" /></button>
            </div>

            @if ($receiptAiAvailable)
                <div class="mt-3 flex flex-wrap items-center gap-2 rounded-xl bg-indigo-50/60 p-3 dark:bg-indigo-900/20">
                    <label class="cursor-pointer rounded-lg bg-white px-3 py-1.5 text-sm ring-1 ring-gray-300 hover:bg-gray-50 dark:bg-gray-900 dark:ring-gray-600">
                        📷 {{ $receiptPhoto ? __('Other photo') : __('Photo of the receipt') }}
                        <input type="file" wire:model="receiptPhoto" accept="image/*,application/pdf" capture="environment" class="sr-only">
                    </label>
                    <button type="button" wire:click="readReceiptPhoto" wire:loading.attr="disabled" wire:target="readReceiptPhoto,receiptPhoto" @disabled(! $receiptPhoto) class="rounded-lg bg-indigo-600 px-3 py-1.5 text-sm text-white hover:bg-indigo-500 disabled:opacity-50">
                        <span wire:loading.remove wire:target="readReceiptPhoto">✨ {{ __('Read with AI') }}</span>
                        <span wire:loading wire:target="readReceiptPhoto">{{ __('Reading …') }}</span>
                    </button>
                    <span wire:loading wire:target="receiptPhoto" class="text-xs text-gray-500">{{ __('Uploading …') }}</span>
                    @if ($receiptMessage)
                        <span class="text-sm text-gray-700 dark:text-gray-300">{{ $receiptMessage }}</span>
                    @endif
                </div>
            @endif

            <form wire:submit="saveManual" class="mt-4 grid gap-3 sm:grid-cols-2">
                <label class="text-sm text-gray-700 dark:text-gray-300">{{ __('Date') }}
                    <input type="date" wire:model="manual.booked_on" class="mt-1 block w-full rounded-lg border-gray-300 text-sm dark:border-gray-600 dark:bg-gray-900 dark:text-gray-200">
                    <x-input-error :messages="$errors->get('manual.booked_on')" />
                </label>
                <label class="text-sm text-gray-700 dark:text-gray-300">{!! \App\Support\Unit::label(__('Amount').' (€)') !!}
                    <span class="e11-unit" data-unit="€"><input type="text" inputmode="decimal" wire:model="manual.amount" placeholder="12,34" class="mt-1 block w-full rounded-lg border-gray-300 text-sm dark:border-gray-600 dark:bg-gray-900 dark:text-gray-200"></span>
                    <x-input-error :messages="$errors->get('manual.amount')" />
                </label>
                <label class="text-sm text-gray-700 dark:text-gray-300">{{ __('Shop / payee') }}
                    <input type="text" wire:model="manual.counterparty" class="mt-1 block w-full rounded-lg border-gray-300 text-sm dark:border-gray-600 dark:bg-gray-900 dark:text-gray-200">
                    <x-input-error :messages="$errors->get('manual.counterparty')" />
                </label>
                <label class="text-sm text-gray-700 dark:text-gray-300">{{ __('What for?') }}
                    <input type="text" wire:model="manual.purpose" class="mt-1 block w-full rounded-lg border-gray-300 text-sm dark:border-gray-600 dark:bg-gray-900 dark:text-gray-200">
                </label>
                <label class="text-sm text-gray-700 dark:text-gray-300">{{ __('Category') }}
                    <select wire:model="manual.category" class="mt-1 block w-full rounded-lg border-gray-300 text-sm dark:border-gray-600 dark:bg-gray-900 dark:text-gray-200">
                        @foreach ($groupedCategories as $group => $items)
                            @continue(in_array($group, ['income', 'transfer'], true))
                            <optgroup label="{{ $groupLabels[$group] ?? $group }}">
                                @foreach ($items as $key => $category)
                                    <option value="{{ $key }}">{{ $category['icon'] }} {{ $category['label'] }}</option>
                                @endforeach
                            </optgroup>
                        @endforeach
                    </select>
                </label>
                <label class="text-sm text-gray-700 dark:text-gray-300">{{ __('Paid from') }}
                    <select wire:model="manual.account" class="mt-1 block w-full rounded-lg border-gray-300 text-sm dark:border-gray-600 dark:bg-gray-900 dark:text-gray-200">
                        <option value="cash">💵 {{ __('Cash wallet') }}</option>
                        @foreach ($accounts as $account)
                            @continue($account->name === __('Cash wallet'))
                            <option value="{{ $account->id }}">🏦 {{ $account->name }}</option>
                        @endforeach
                    </select>
                </label>

                @if ($matchingTransaction)
                    <div class="rounded-xl bg-amber-50 p-3 text-sm text-amber-900 sm:col-span-2 dark:bg-amber-900/30 dark:text-amber-100" role="alert">
                        <p>{{ __('This purchase is probably already booked:') }} <strong>{{ $matchingTransaction->booked_on->format('d.m.Y') }} · {{ $matchingTransaction->counterparty }} · {{ $euro($matchingTransaction->amount) }}</strong></p>
                        <div class="mt-2 flex flex-wrap gap-2">
                            <x-primary-button type="button" wire:click="saveManual('assign')">{{ __('Only set the category there') }}</x-primary-button>
                            <x-secondary-button type="button" wire:click="saveManual('new')">{{ __('Book separately anyway') }}</x-secondary-button>
                        </div>
                    </div>
                @else
                    <div class="flex gap-2 sm:col-span-2">
                        <x-primary-button>{{ __('Save expense') }}</x-primary-button>
                        <x-secondary-button type="button" wire:click="closeManual">{{ __('Cancel') }}</x-secondary-button>
                    </div>
                @endif
            </form>
        </section>
        </x-drop-zone>
    @endif

    @if ($aiError)
        <p class="rounded-xl bg-red-50 px-4 py-2.5 text-sm text-red-800 dark:bg-red-900/30 dark:text-red-200">{{ $aiError }}</p>
    @endif

    <section class="overflow-hidden rounded-2xl bg-white shadow-xs dark:bg-gray-800">
        <p class="border-b border-gray-100 px-4 py-2.5 text-xs text-gray-500 dark:border-gray-700 dark:text-gray-400">
            {{ trans_choice(':count booking|:count bookings', $transactionCount) }} · {{ __('Change a category to correct it – with “always” the payee is remembered for future imports.') }}
        </p>
        @if ($transactions->isEmpty())
            <p class="p-6 text-sm text-gray-600 dark:text-gray-300">{{ __('No bookings found.') }}</p>
        @else
            {{-- Drag bookings onto a category (desktop); the select in each row does the same. --}}
            <div x-data="{ open: false }" class="hidden border-b border-gray-100 px-4 py-2 sm:block dark:border-gray-700">
                <button type="button" x-on:click="open = ! open" :aria-expanded="open" class="text-xs font-medium text-indigo-600 hover:underline dark:text-indigo-400">🎯 {{ __('Sort bookings by drag & drop') }}</button>
                <div x-show="open" x-cloak class="mt-2 flex max-h-48 flex-wrap gap-1.5 overflow-y-auto">
                    @foreach ($groupedCategories as $group => $items)
                        @foreach ($items as $key => $category)
                            <span wire:key="drop-category-{{ $key }}"
                                  x-data="{ over: false }"
                                  x-on:dragover="if ([...$event.dataTransfer.types].includes('application/x-transaction')) { $event.preventDefault(); over = true }"
                                  x-on:dragleave="over = false"
                                  x-on:drop="over = false; const id = $event.dataTransfer.getData('application/x-transaction'); if (id) { $event.preventDefault(); $wire.setCategory(parseInt(id), @js($key), false) }"
                                  :class="over ? 'border-indigo-500 bg-indigo-50 text-indigo-700 dark:bg-indigo-900/40 dark:text-indigo-200' : 'border-gray-300 text-gray-600 dark:border-gray-600 dark:text-gray-300'"
                                  class="rounded-full border border-dashed px-2 py-0.5 text-xs">{{ $category['icon'] }} {{ $category['label'] }}</span>
                        @endforeach
                    @endforeach
                </div>
            </div>
            <ul class="divide-y divide-gray-100 dark:divide-gray-700">
                @foreach ($transactions as $transaction)
                    <li wire:key="tx-{{ $transaction->id }}" draggable="true" x-on:dragstart="if ($event.target.closest('select, input, button, a, textarea')) { return } $event.dataTransfer.setData('application/x-transaction', '{{ $transaction->id }}')" class="px-4 py-3" x-data="{ remember: false }">
                        <div class="flex items-start gap-3">
                            <div class="min-w-0 flex-1">
                                <p class="break-words text-sm font-medium text-gray-900 dark:text-gray-100">{{ $transaction->counterparty ?: ($transaction->purpose ?: '—') }}</p>
                                <p class="line-clamp-2 break-words text-xs text-gray-500 dark:text-gray-400" title="{{ $transaction->purpose }}"><span class="tabular-nums">{{ $transaction->booked_on->format('d.m.y') }}</span>@if ($transaction->counterparty && $transaction->purpose) · {{ $transaction->purpose }}@endif @if ($accounts->count() > 1) · {{ $transaction->account?->name }}@endif</p>
                            </div>
                            <p @class(['shrink-0 whitespace-nowrap text-end text-sm font-semibold tabular-nums', 'text-gray-900 dark:text-gray-100' => $transaction->amount < 0, 'text-emerald-700 dark:text-emerald-400' => $transaction->amount >= 0])>{{ $transaction->amount >= 0 ? '+' : '' }}{{ $euro($transaction->amount) }}</p>
                        </div>
                        <div class="mt-2 flex flex-wrap items-center gap-2">
                            <select aria-label="{{ __('Category') }}"
                                    x-on:change="$wire.setCategory({{ $transaction->id }}, $event.target.value, remember)"
                                    class="min-w-0 grow basis-full rounded-lg border-gray-200 sm:basis-40 py-1.5 text-xs sm:max-w-60 dark:border-gray-600 dark:bg-gray-900 dark:text-gray-200">
                                @foreach ($groupedCategories as $group => $items)
                                    <optgroup label="{{ $groupLabels[$group] ?? $group }}">
                                        @foreach ($items as $key => $category)
                                            <option value="{{ $key }}" @selected($transaction->category === $key)>{{ $category['icon'] }} {{ $category['label'] }}</option>
                                        @endforeach
                                    </optgroup>
                                @endforeach
                            </select>
                            @if ($transaction->amount < 0)
                                <select aria-label="{{ __('Tax category') }}" wire:change="setTaxCategory({{ $transaction->id }}, $event.target.value)"
                                        @class(['min-w-0 flex-1 basis-32 rounded-lg py-1.5 text-xs sm:max-w-52 dark:bg-gray-900 dark:text-gray-200', 'border-amber-300 bg-amber-50 dark:border-amber-700' => $transaction->tax_category, 'border-gray-200 text-gray-500 dark:border-gray-600' => ! $transaction->tax_category])>
                                    <option value="">🏛 {{ __('Tax …') }}</option>
                                    @foreach (\App\Support\Finance\TaxCategories::all() as $taxKey => $taxCategory)
                                        <option value="{{ $taxKey }}" @selected($transaction->tax_category === $taxKey)>{{ $taxCategory['icon'] }} {{ $taxCategory['label'] }}</option>
                                    @endforeach
                                </select>
                            @endif
                            <label class="flex min-h-9 items-center gap-1.5 text-xs text-gray-600 dark:text-gray-300" title="{{ __('Remember for this payee') }}">
                                <input type="checkbox" x-model="remember" class="rounded-sm border-gray-300 text-indigo-600 dark:border-gray-600 dark:bg-gray-900">
                                {{ __('always') }}
                            </label>
                            <span class="ms-auto flex gap-1">
                                <button type="button" wire:click="$set('documentsFor', {{ $documentsFor === $transaction->id ? 'null' : $transaction->id }})" @class(['flex h-9 min-w-9 items-center justify-center rounded-md px-1.5 text-sm hover:bg-gray-100 dark:hover:bg-gray-700', 'bg-gray-100 dark:bg-gray-700' => $documentsFor === $transaction->id]) title="{{ __('Documents & e-mails') }}" aria-label="{{ __('Documents & e-mails') }}" aria-expanded="{{ $documentsFor === $transaction->id ? 'true' : 'false' }}">📎@if ($documentCounts[$transaction->id] ?? 0)<span class="ms-0.5 text-xs font-semibold text-indigo-600 dark:text-indigo-400">{{ $documentCounts[$transaction->id] }}</span>@endif</button>
                                <button type="button" wire:click="editTransaction({{ $transaction->id }})" @class(['flex h-9 w-9 items-center justify-center rounded-md text-gray-500 hover:bg-gray-100 dark:text-gray-400 dark:hover:bg-gray-700', 'bg-gray-100 dark:bg-gray-700' => $editingTxId === $transaction->id]) title="{{ __('Edit booking') }}" aria-label="{{ __('Edit booking') }}"><x-icon name="pencil" class="h-5 w-5" /></button>
                            </span>
                        </div>
                        @if ($hint = $taxHints[$transaction->id] ?? null)
                            <p class="mt-2 flex flex-wrap items-center gap-x-3 gap-y-1 rounded-lg bg-amber-50 px-3 py-2 text-xs text-amber-950 dark:bg-amber-900/25 dark:text-amber-100"><span class="min-w-0 flex-1 basis-40">🏛 {{ __('Looks tax-relevant: :category', ['category' => \App\Support\Finance\TaxCategories::label($hint)]) }}</span><button type="button" wire:click="setTaxCategory({{ $transaction->id }}, '{{ $hint }}')" class="min-h-8 font-semibold underline">{{ __('Mark') }}</button><button type="button" wire:click="ignoreTax({{ $transaction->id }})" class="min-h-8 underline">{{ __('Not relevant') }}</button></p>
                        @endif
                        @if ($documentsFor === $transaction->id)
                            <div class="mt-2 w-full rounded-lg bg-gray-50 p-3 dark:bg-gray-900/40">
                                <livewire:documents-panel type="transaction" :id="$transaction->id" :wire:key="'documents-transaction-'.$transaction->id" />
                                <div class="mt-3 border-t border-gray-200 pt-3 dark:border-gray-700"><livewire:links-panel type="transaction" :id="$transaction->id" :wire:key="'links-transaction-'.$transaction->id" /></div>
                            </div>
                        @endif
                        @if ($editingTxId === $transaction->id)
                            <form wire:submit="updateTransaction" class="mt-2 w-full rounded-lg bg-indigo-50/60 p-3 dark:bg-indigo-900/20">
                                <div class="grid grid-cols-1 gap-2 sm:grid-cols-4">
                                    <label class="text-xs text-gray-500 dark:text-gray-400">{{ __('Date') }}
                                        <input type="date" wire:model="txEdit.booked_on" class="mt-1 block w-full rounded-lg border-gray-300 text-sm dark:border-gray-600 dark:bg-gray-900 dark:text-gray-200">
                                    </label>
                                    <label class="text-xs text-gray-500 dark:text-gray-400 sm:col-span-2">{{ __('Counterparty') }}
                                        <input type="text" wire:model="txEdit.counterparty" class="mt-1 block w-full rounded-lg border-gray-300 text-sm dark:border-gray-600 dark:bg-gray-900 dark:text-gray-200">
                                    </label>
                                    <label class="text-xs text-gray-500 dark:text-gray-400">{!! \App\Support\Unit::label(__('Amount').' (€)') !!}
                                        <span class="e11-unit" data-unit="€"><input type="text" inputmode="decimal" wire:model="txEdit.amount" class="mt-1 block w-full rounded-lg border-gray-300 text-end text-sm tabular-nums dark:border-gray-600 dark:bg-gray-900 dark:text-gray-200" placeholder="-12,30"></span>
                                    </label>
                                    <label class="text-xs text-gray-500 dark:text-gray-400 sm:col-span-4">{{ __('Purpose') }}
                                        <input type="text" wire:model="txEdit.purpose" class="mt-1 block w-full rounded-lg border-gray-300 text-sm dark:border-gray-600 dark:bg-gray-900 dark:text-gray-200">
                                    </label>
                                </div>
                                <x-input-error :messages="$errors->get('txEdit.amount')" class="mt-1" />
                                <x-input-error :messages="$errors->get('txEdit.booked_on')" class="mt-1" />
                                <div class="mt-2 flex flex-wrap items-center gap-2">
                                    <x-primary-button type="submit">{{ __('Save') }}</x-primary-button>
                                    <button type="button" wire:click="cancelEditTransaction" class="rounded-lg px-3 py-1.5 text-sm text-gray-600 hover:bg-gray-100 dark:text-gray-300 dark:hover:bg-gray-700">{{ __('Cancel') }}</button>
                                    <button type="button" wire:click="deleteTransaction({{ $transaction->id }})" @if ($undoQuestion = \App\Support\UndoDelete::question($transaction, __('Delete this booking?'))) wire:confirm="{{ $undoQuestion }}" @endif class="ms-auto rounded-lg px-3 py-1.5 text-sm text-red-700 ring-1 ring-red-200 hover:bg-red-50 dark:text-red-300 dark:ring-red-800 dark:hover:bg-gray-700">🗑 {{ __('Delete') }}</button>
                                </div>
                            </form>
                        @endif
                    </li>
                @endforeach
            </ul>
            @if ($transactionCount > $transactions->count())
                <div class="border-t border-gray-100 p-3 text-center dark:border-gray-700">
                    <button type="button" wire:click="$set('limit', {{ $limit + 100 }})" class="text-sm text-indigo-600 hover:underline dark:text-indigo-300">{{ __('Show more') }}</button>
                </div>
            @endif
        @endif
    </section>

    @if ($rules->isNotEmpty())
        <section class="rounded-2xl bg-white p-5 shadow-xs dark:bg-gray-800">
            <div class="flex flex-wrap items-baseline justify-between gap-2">
                <h3 class="font-semibold text-gray-900 dark:text-gray-100">{{ __('Remembered categories') }}</h3>
                <button type="button" wire:click="applyRules" wire:loading.attr="disabled" wire:target="applyRules" class="text-xs text-indigo-600 hover:underline dark:text-indigo-300">{{ __('Apply rules to all bookings') }}</button>
            </div>
            <p class="text-xs text-gray-500 dark:text-gray-400">{{ __('Bookings containing this text always get this category.') }}</p>
            <ul class="mt-3 flex flex-wrap gap-2">
                @foreach ($rules as $rule)
                    <li wire:key="rule-{{ $rule->id }}" class="flex items-center gap-1.5 rounded-full bg-gray-100 py-1 pe-1 ps-3 text-xs text-gray-800 dark:bg-gray-700 dark:text-gray-200">
                        „{{ $rule->pattern }}“ → {{ \App\Support\Finance\FinanceCategories::icon($rule->category) }} {{ \App\Support\Finance\FinanceCategories::label($rule->category) }}
                        <button type="button" wire:click="deleteRule({{ $rule->id }})" class="rounded-full px-1.5 text-gray-500 hover:bg-gray-200 hover:text-gray-900 dark:hover:bg-gray-600" aria-label="{{ __('Delete') }}"><x-icon name="x-mark" class="h-4 w-4" stroke-width="2" /></button>
                    </li>
                @endforeach
            </ul>
        </section>
    @endif
</div>
