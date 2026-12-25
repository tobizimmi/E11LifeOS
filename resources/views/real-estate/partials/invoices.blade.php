{{-- Invoices of the property (variables from real-estate/show). --}}
<div class="space-y-5">
    <x-drop-zone model="receipt" :label="__('Drop the invoice here')">
    <form wire:submit="saveInvoice" class="grid gap-3 rounded-2xl bg-white p-5 shadow-xs sm:grid-cols-2 lg:grid-cols-4 dark:bg-gray-800">
        <h3 class="font-semibold text-gray-900 sm:col-span-2 lg:col-span-4 dark:text-gray-100">{{ $editingInvoiceId ? __('Edit invoice') : __('New invoice') }}</h3>

        <div class="flex flex-wrap items-center gap-2 rounded-xl bg-indigo-50/60 p-3 sm:col-span-2 lg:col-span-4 dark:bg-indigo-900/20">
            <label class="cursor-pointer rounded-lg bg-white px-3 py-1.5 text-sm ring-1 ring-gray-300 hover:bg-gray-50 dark:bg-gray-900 dark:ring-gray-600">
                📎 {{ $receipt ? $receipt->getClientOriginalName() : __('Attach invoice (photo or PDF)') }}
                <input type="file" wire:model="receipt" accept="image/*,application/pdf" class="sr-only">
            </label>
            @if (\App\Support\Finance\FinanceReceiptAi::isConfigured())
                <button type="button" wire:click="readInvoiceReceipt" wire:loading.attr="disabled" wire:target="readInvoiceReceipt,receipt" @disabled(! $receipt) class="rounded-lg bg-indigo-600 px-3 py-1.5 text-sm text-white hover:bg-indigo-500 disabled:opacity-50">
                    <span wire:loading.remove wire:target="readInvoiceReceipt">✨ {{ __('Read with AI') }}</span>
                    <span wire:loading wire:target="readInvoiceReceipt">{{ __('Reading …') }}</span>
                </button>
            @endif
            @if (auth()->user()->hasPaperless())
                <label class="flex items-center gap-1.5 text-xs text-gray-600 dark:text-gray-300"><input type="checkbox" wire:model="receiptToPaperless" class="rounded-sm border-gray-300 text-indigo-600"> {{ __('Store in paperless') }}</label>
            @endif
            <span wire:loading wire:target="receipt" class="text-xs text-gray-500">{{ __('Uploading …') }}</span>
            @if ($receiptMessage)
                <span class="text-sm text-gray-700 dark:text-gray-300">{{ $receiptMessage }}</span>
            @endif
            <x-input-error :messages="$errors->get('receipt')" />
        </div>

        <label class="text-sm text-gray-700 lg:col-span-2 dark:text-gray-300">{{ __('Vendor') }}<input type="text" wire:model="invoice.vendor" class="{{ $input }}"><x-input-error :messages="$errors->get('invoice.vendor')" /></label>
        <label class="text-sm text-gray-700 dark:text-gray-300">{{ __('Invoice number') }}<input type="text" wire:model="invoice.number" class="{{ $input }}"></label>
        <label class="text-sm text-gray-700 dark:text-gray-300">{{ __('Budget line') }}
            <select wire:model="invoice.budget_item_id" class="{{ $input }}">
                <option value="">{{ __('– none –') }}</option>
                @foreach ($model->budgetItems as $budgetItem)
                    <option value="{{ $budgetItem->id }}">{{ $budgetItem->title }}</option>
                @endforeach
            </select>
        </label>
        <label class="text-sm text-gray-700 dark:text-gray-300">{{ __('Invoice date') }}<input type="date" wire:model="invoice.invoice_date" class="{{ $input }}"><x-input-error :messages="$errors->get('invoice.invoice_date')" /></label>
        <label class="text-sm text-gray-700 dark:text-gray-300">{{ __('Due on') }}<input type="date" wire:model="invoice.due_on" class="{{ $input }}"></label>
        <label class="text-sm text-gray-700 dark:text-gray-300">{{ __('Amount (gross, €)') }}<input type="number" step="0.01" wire:model="invoice.amount" class="{{ $input }}"><x-input-error :messages="$errors->get('invoice.amount')" /></label>
        <label class="text-sm text-gray-700 dark:text-gray-300">{{ __('Labour costs (€)') }}<input type="number" step="0.01" min="0" wire:model="invoice.labor_amount" class="{{ $input }}" title="{{ __('Labour, machine and travel costs incl. VAT – shown separately on the invoice; relevant for § 35a.') }}"><x-input-error :messages="$errors->get('invoice.labor_amount')" /></label>
        <label class="text-sm text-gray-700 dark:text-gray-300">{{ __('Paid on') }}<input type="date" wire:model="invoice.paid_on" class="{{ $input }}"></label>
        <label class="text-sm text-gray-700 dark:text-gray-300">{{ __('What is it?') }}
            <select wire:model.live="invoiceKind" class="{{ $input }}">
                <option value="">{{ __('Choose for a suggestion') }}</option>
                @foreach (\App\Support\RealEstate\InvoiceKinds::all() as $key => $kind)
                    <option value="{{ $key }}">{{ $kind['label'] }}</option>
                @endforeach
            </select>
        </label>
        <label class="text-sm text-gray-700 lg:col-span-2 dark:text-gray-300">{{ __('Tax treatment') }}
            <select wire:model.live="invoice.tax_treatment" class="{{ $input }}">
                @foreach (\App\Models\RealEstateInvoice::taxTreatmentLabels() as $key => $label)
                    <option value="{{ $key }}">{{ $label }}</option>
                @endforeach
            </select>
        </label>
        @if ($invoiceKind !== '')
            <p class="text-xs text-gray-500 sm:col-span-2 lg:col-span-4 dark:text-gray-400">{{ \App\Support\RealEstate\InvoiceKinds::all()[$invoiceKind]['hint'] ?? '' }}</p>
        @endif
        @if ($model->isLet())
            @if ($invoice['tax_treatment'] === 'asset')
                <label class="text-sm text-gray-700 dark:text-gray-300">{{ __('Useful life (years)') }}<input type="number" min="1" max="50" wire:model="invoice.useful_life" placeholder="10" class="{{ $input }}"><x-input-error :messages="$errors->get('invoice.useful_life')" /></label>
            @endif
            @if (in_array($invoice['tax_treatment'], ['auto', 'maintenance', 'craftsman', 'energy'], true))
                <label class="text-sm text-gray-700 dark:text-gray-300">{{ __('Deduct over') }}
                    <select wire:model="invoice.spread_years" class="{{ $input }}">
                        <option value="">{{ __('at once') }}</option>
                        @foreach ([2, 3, 4, 5] as $years)<option value="{{ $years }}">{{ trans_choice(':count year|:count years', $years) }}</option>@endforeach
                    </select>
                </label>
            @endif
            <label class="text-sm text-gray-700 dark:text-gray-300">{{ __('Work done on') }}<input type="date" wire:model="invoice.work_done_on" class="{{ $input }}"><x-input-error :messages="$errors->get('invoice.work_done_on')" /></label>
            @if ($model->units->isNotEmpty())
                <label class="text-sm text-gray-700 dark:text-gray-300">{{ __('Flat') }}
                    <select wire:model="invoice.unit_id" class="{{ $input }}">
                        <option value="">{{ __('Whole property') }}</option>
                        @foreach ($model->units as $unit)<option value="{{ $unit->id }}">{{ $unit->name }}</option>@endforeach
                    </select>
                </label>
            @endif
        @endif
        <label class="text-sm text-gray-700 lg:col-span-2 dark:text-gray-300">{{ __('Notes') }}<input type="text" wire:model="invoice.notes" class="{{ $input }}"></label>
        <p class="text-xs text-gray-500 sm:col-span-2 lg:col-span-4 dark:text-gray-400">{{ __('Pay craftsman invoices by bank transfer – cash payments are not recognised for § 35a and § 35c.') }}</p>
        @unless ($editingInvoiceId)
            <p class="text-xs text-gray-500 sm:col-span-2 lg:col-span-4 dark:text-gray-400">📄 {{ __('After saving you can attach any number of further documents, e.g. instalment invoices, quotes or the final invoice.') }}</p>
        @endunless
        <div class="flex flex-wrap gap-2 sm:col-span-2 lg:col-span-4">
            <x-primary-button>{{ $editingInvoiceId ? __('Save') : '+ '.__('Add invoice') }}</x-primary-button>
            @if ($editingInvoiceId)
                <x-secondary-button type="button" wire:click="cancelInvoice">{{ __('Cancel') }}</x-secondary-button>
                <button type="button" wire:click="deleteInvoice({{ $editingInvoiceId }})" wire:confirm="{{ __('Delete this invoice?') }}" class="ms-auto text-sm text-red-600 underline dark:text-red-400">{{ __('Delete') }}</button>
            @endif
        </div>
    </form>
    </x-drop-zone>

    @if ($editingInvoiceId)
        <section class="rounded-2xl bg-white p-5 shadow-xs dark:bg-gray-800">
            <livewire:documents-panel type="real_estate_invoice" :id="$editingInvoiceId" :wire:key="'documents-invoice-'.$editingInvoiceId" />
        </section>
    @endif

    <section class="overflow-hidden rounded-2xl bg-white shadow-xs dark:bg-gray-800" aria-label="{{ __('Invoices') }}">
        <p class="border-b border-gray-100 px-5 py-3 text-sm text-gray-600 dark:border-gray-700 dark:text-gray-300">
            {{ trans_choice(':count invoice|:count invoices', $model->invoices->count()) }} · {{ __(':paid paid, :open open', ['paid' => $euro($model->invoices->filter->isPaid()->sum('amount'), 2), 'open' => $euro($model->invoices->reject->isPaid()->sum('amount'), 2)]) }}
        </p>
        @if ($model->invoices->isEmpty())
            <p class="p-5 text-sm text-gray-500 dark:text-gray-400">{{ __('No invoices yet.') }}</p>
        @else
            <ul class="divide-y divide-gray-100 dark:divide-gray-700">
                @foreach ($model->invoices as $row)
                    <li wire:key="invoice-{{ $row->id }}" class="flex flex-wrap items-center gap-3 px-5 py-3">
                        <div class="min-w-0 flex-1">
                            <p class="font-medium text-gray-900 dark:text-gray-100">{{ $row->vendor }}@if ($row->number) <span class="text-sm font-normal text-gray-500">· {{ $row->number }}</span>@endif</p>
                            <p class="text-xs text-gray-500 dark:text-gray-400">
                                {{ $row->invoice_date->format('d.m.Y') }}
                                @if ($row->budgetItem) · {{ $row->budgetItem->title }}@endif
                                @if ($row->upkeep) · {{ $row->upkeep === 'repair' ? __('Repair') : __('Maintenance') }}@if ($row->notes && $row->notes !== $row->vendor): {{ $row->notes }}@endif @endif
                                · {{ \App\Models\RealEstateInvoice::taxTreatmentLabels()[\App\Support\RealEstate\RealEstateTax::treatment($row)] }}
                                @if ($row->labor_amount > 0) · {{ __('labour :amount', ['amount' => $euro($row->labor_amount, 2)]) }}@endif
                            </p>
                            @if (isset($transactionMatches[$row->id]))
                                <button type="button" wire:click="linkTransaction({{ $row->id }}, {{ $transactionMatches[$row->id]->id }})" class="mt-1 rounded-sm bg-emerald-50 px-2 py-0.5 text-xs text-emerald-800 hover:bg-emerald-100 dark:bg-emerald-900/40 dark:text-emerald-200">
                                    🔗 {{ __('Paid on :date from your account (:payee)? Link booking', ['date' => $transactionMatches[$row->id]->booked_on->format('d.m.Y'), 'payee' => $transactionMatches[$row->id]->counterparty]) }}
                                </button>
                            @elseif ($row->transaction)
                                <p class="mt-1 text-xs text-emerald-700 dark:text-emerald-300">🔗 {{ __('Linked to bank booking of :date', ['date' => $row->transaction->booked_on->format('d.m.Y')]) }}</p>
                            @endif
                        </div>
                        <div class="text-end">
                            <p class="font-semibold text-gray-900 dark:text-gray-100">{{ $euro($row->amount, 2) }}</p>
                            @if ($row->isPaid())
                                <button type="button" wire:click="markInvoicePaid({{ $row->id }})" class="text-xs text-green-700 dark:text-green-400">✓ {{ __('paid :date', ['date' => $row->paid_on->format('d.m.Y')]) }}</button>
                            @else
                                <button type="button" wire:click="markInvoicePaid({{ $row->id }})" @class(['text-xs underline', 'text-red-700 dark:text-red-400' => $row->isOverdue(), 'text-indigo-600 dark:text-indigo-400' => ! $row->isOverdue()])>{{ $row->isOverdue() ? '⚠ '.__('overdue since :date', ['date' => $row->due_on->format('d.m.Y')]) : __('Mark as paid') }}</button>
                            @endif
                        </div>
                        <div class="flex items-center gap-2">
                            @if (($invoiceDocumentCounts[$row->id] ?? 0) > 0)
                                <button type="button" wire:click="editInvoice({{ $row->id }})" class="rounded-full bg-gray-100 px-2 py-0.5 text-xs text-gray-600 hover:bg-indigo-50 hover:text-indigo-700 dark:bg-gray-700 dark:text-gray-300" title="{{ __('Show documents') }}">📄 {{ $invoiceDocumentCounts[$row->id] }}</button>
                            @endif
                            @if ($row->receipt_path)
                                <a href="{{ route('real-estate.receipt', $row) }}" target="_blank" class="text-gray-400 hover:text-indigo-600" title="{{ __('Open receipt') }}" aria-label="{{ __('Open receipt') }}">📎</a>
                            @endif
                            <button type="button" wire:click="editInvoice({{ $row->id }})" class="text-gray-400 hover:text-indigo-600" title="{{ __('Edit') }}" aria-label="{{ __('Edit') }}"><x-icon name="pencil" class="h-5 w-5" /></button>
                        </div>
                    </li>
                @endforeach
            </ul>
        @endif
    </section>
</div>
