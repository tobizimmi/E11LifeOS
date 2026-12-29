<?php

use App\Livewire\Concerns\DeletesWithUndo;
use App\Livewire\Concerns\InteractsWithHousehold;
use App\Models\Collection;
use App\Models\Item;
use App\Models\RealEstate;
use App\Models\RealEstateBudgetItem;
use App\Models\RealEstateDraw;
use App\Models\RealEstateInvoice;
use App\Models\RealEstateSubsidy;
use App\Models\Transaction;
use App\Support\Editing\OverwriteGuard;
use App\Support\AiException;
use App\Support\Finance\FinanceReceiptAi;
use App\Support\RealEstate\EstateEffect;
use App\Support\RealEstate\EstateFigures;
use App\Support\RealEstate\RealEstatePlan;
use App\Support\RealEstate\RealEstateTax;
use App\Support\RealEstate\SubsidyPrograms;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
use Livewire\Attributes\Url;
use Livewire\Volt\Component;
use Livewire\WithFileUploads;

new #[Layout('layouts.app')] class extends Component
{
    use DeletesWithUndo;
    use InteractsWithHousehold;
    use WithFileUploads;

    public const TABS = ['overview', 'purchase', 'financing', 'budget', 'controlling', 'invoices', 'time', 'subsidies', 'rental', 'costs', 'value', 'tax', 'account', 'documents', 'photos', 'expose'];

    #[Locked]
    public int $realEstateId;

    #[Url(except: 'overview')]
    public string $tab = 'overview';

    /**
     * @var array<string, mixed>
     */
    public array $details = [];

    /**
     * What the last change of the details did to tax and yield.
     *
     * @var list<array<string, mixed>>
     */
    public array $changed = [];

    public ?int $editingItemId = null;

    /**
     * @var array<string, mixed>
     */
    public array $item = [];

    public ?int $editingInvoiceId = null;

    /**
     * @var array<string, mixed>
     */
    public array $invoice = [];

    public $receipt = null;

    public ?string $receiptMessage = null;

    /**
     * With paperless connected, receipts go there instead of into the app.
     */
    public bool $receiptToPaperless = true;

    public ?int $editingSubsidyId = null;

    /**
     * @var array<string, mixed>
     */
    public array $subsidy = [];

    public ?int $editingDrawId = null;

    /**
     * @var array<string, mixed>
     */
    public array $draw = [];

    public function mount(int $realEstate): void
    {
        $this->resolveHousehold();
        $this->realEstateId = $this->findRealEstate($realEstate)->id;
        $this->tab = in_array($this->tab, self::TABS, true) ? $this->tab : 'overview';
        $this->fillDetails();
        $this->resetItem();
        $this->resetInvoice();
        $this->resetSubsidy();
        $this->resetDraw();

        // From the list of receipts straight to the invoice.
        if ($this->tab === 'invoices' && ($invoice = (int) request()->query('invoice')) > 0 && $this->findRealEstate()->invoices()->whereKey($invoice)->exists()) {
            $this->editInvoice($invoice);
        }
    }

    private function findRealEstate(?int $id = null): RealEstate
    {
        return RealEstate::query()->visibleTo(Auth::user(), (int) $this->householdId)->find($id ?? $this->realEstateId) ?? abort(404);
    }

    private function fillDetails(): void
    {
        $model = $this->findRealEstate();
        $this->details = collect($model->only([
            'name', 'street', 'postal_code', 'city', 'state', 'usage', 'rental_share', 'status', 'purchase_price', 'land_share', 'transfer_tax_rate',
            'notary_rate', 'land_registry_rate', 'broker_rate', 'living_area', 'plot_area', 'construction_year', 'equity', 'monthly_rent', 'monthly_costs', 'tax_rate', 'local_rent', 'notes',
        ]))->map(fn ($value) => $value === null ? '' : (string) $value)->all();
        $this->details['purchase_date'] = (string) $model->purchase_date?->toDateString();
        $this->details['private'] = $model->isPrivate();
        OverwriteGuard::opened($this->getId(), $model);
    }

    // ── Details, purchase & financing ────────────────────────────────────

    public function saveDetails(): void
    {
        $number = fn (int $max) => ['nullable', 'numeric', 'min:0', 'max:'.$max];
        $data = $this->validate([
            'details.name' => ['required', 'string', 'max:255'],
            'details.street' => ['nullable', 'string', 'max:255'],
            'details.postal_code' => ['nullable', 'string', 'max:10'],
            'details.city' => ['nullable', 'string', 'max:255'],
            'details.state' => ['required', Rule::in(array_keys(RealEstate::TRANSFER_TAX))],
            'details.usage' => ['required', Rule::in(RealEstate::USAGES)],
            'details.rental_share' => ['nullable', 'integer', 'min:0', 'max:100'],
            'details.status' => ['required', Rule::in(RealEstate::STATUSES)],
            'details.purchase_price' => $number(100000000),
            'details.purchase_date' => ['nullable', 'date'],
            'details.land_share' => ['required', 'numeric', 'min:0', 'max:100'],
            'details.transfer_tax_rate' => $number(20),
            'details.notary_rate' => ['required', 'numeric', 'min:0', 'max:10'],
            'details.land_registry_rate' => ['required', 'numeric', 'min:0', 'max:10'],
            'details.broker_rate' => ['required', 'numeric', 'min:0', 'max:10'],
            'details.living_area' => $number(100000),
            'details.plot_area' => $number(10000000),
            'details.construction_year' => ['nullable', 'integer', 'min:1000', 'max:2100'],
            'details.equity' => $number(100000000),
            'details.monthly_rent' => $number(1000000),
            'details.monthly_costs' => $number(1000000),
            'details.local_rent' => $number(1000),
            'details.tax_rate' => ['required', 'numeric', 'min:0', 'max:60'],
            'details.notes' => ['nullable', 'string', 'max:10000'],
            'details.private' => ['boolean'],
        ], attributes: ['details.name' => __('Name')])['details'];

        $model = $this->findRealEstate();
        $attributes = collect($data)->except('private')->map(fn ($value) => $value === '' ? null : $value)->all();
        $attributes['rental_share'] = (int) ($attributes['rental_share'] ?? 0);

        if ($model->created_by === Auth::id()) {
            $attributes['visibility'] = $data['private'] ? Item::VISIBILITY_PRIVATE : Item::VISIBILITY_SHARED;
        }

        $before = EstateEffect::figures($model);
        $model->update($attributes);
        $this->changed = EstateEffect::compare($before, EstateEffect::figures($model));
        $this->fillDetails();
        $this->dispatch('toast', message: __('Saved.'));
    }

    // ── Budget & trades ──────────────────────────────────────────────────

    private function resetItem(): void
    {
        $this->editingItemId = null;
        $this->item = ['phase' => 'renovation', 'trade' => 'other', 'title' => '', 'planned_amount' => '', 'status' => 'planned', 'start_on' => '', 'end_on' => '', 'contractor' => '', 'energy_measure' => false, 'notes' => ''];
    }

    public function editItem(int $id): void
    {
        $item = $this->findRealEstate()->budgetItems()->findOrFail($id);
        $this->editingItemId = $item->id;
        $this->item = [
            ...collect($item->only(['phase', 'trade', 'title', 'status', 'contractor', 'notes']))->map(fn ($value) => (string) $value)->all(),
            'planned_amount' => (string) $item->planned_amount,
            'start_on' => (string) $item->start_on?->toDateString(),
            'end_on' => (string) $item->end_on?->toDateString(),
            'energy_measure' => $item->energy_measure,
        ];
    }

    public function cancelItem(): void
    {
        $this->resetItem();
    }

    /**
     * Picking an energy-related trade ticks "energy measure" (can be unticked).
     */
    public function updatedItemTrade(string $trade): void
    {
        if (! $this->editingItemId) {
            $this->item['energy_measure'] = in_array($trade, RealEstateBudgetItem::ENERGY_TRADES, true);
            $this->item['title'] = $this->item['title'] !== '' ? $this->item['title'] : (RealEstateBudgetItem::tradeLabels()[$trade] ?? '');
        }
    }

    public function saveItem(): void
    {
        $data = $this->validate([
            'item.phase' => ['required', Rule::in(RealEstateBudgetItem::PHASES)],
            'item.trade' => ['required', Rule::in(RealEstateBudgetItem::TRADES)],
            'item.title' => ['required', 'string', 'max:255'],
            'item.planned_amount' => ['nullable', 'numeric', 'min:0', 'max:100000000'],
            'item.status' => ['required', Rule::in(RealEstateBudgetItem::STATUSES)],
            'item.start_on' => ['nullable', 'date'],
            'item.end_on' => ['nullable', 'date', 'after_or_equal:item.start_on'],
            'item.contractor' => ['nullable', 'string', 'max:255'],
            'item.energy_measure' => ['boolean'],
            'item.notes' => ['nullable', 'string', 'max:5000'],
        ], attributes: ['item.title' => __('Title'), 'item.end_on' => __('End')])['item'];

        $attributes = collect($data)->map(fn ($value) => $value === '' ? null : $value)->all();
        $attributes['planned_amount'] = (float) ($attributes['planned_amount'] ?? 0);
        $model = $this->findRealEstate();

        if ($this->editingItemId) {
            $model->budgetItems()->findOrFail($this->editingItemId)->update($attributes);
        } else {
            $model->budgetItems()->create($attributes + ['position' => (int) $model->budgetItems()->max('position') + 1]);
        }
        $this->dispatch('trades-changed');

        $this->resetItem();
    }

    public function setItemStatus(int $id, string $status): void
    {
        abort_unless(in_array($status, RealEstateBudgetItem::STATUSES, true), 422);
        $this->findRealEstate()->budgetItems()->findOrFail($id)->update(['status' => $status]);
        $this->dispatch('trades-changed');
    }

    /**
     * Moves a trade in the schedule by some days, or with $endOnly only changes its end.
     */
    public function shiftItem(int $id, int $days, bool $endOnly = false): void
    {
        $item = $this->findRealEstate()->budgetItems()->findOrFail($id);
        $days = max(-3650, min(3650, $days));

        if (! $item->start_on || $days === 0) {
            return;
        }

        if ($endOnly) {
            $end = ($item->end_on ?? $item->start_on)->copy()->addDays($days);
            $item->update(['end_on' => $end->lt($item->start_on) ? $item->start_on : $end]);

            return;
        }

        $item->update([
            'start_on' => $item->start_on->copy()->addDays($days),
            'end_on' => $item->end_on?->copy()->addDays($days),
        ]);
    }

    public function deleteItem(int $id): void
    {
        $this->deleteWithUndo($this->findRealEstate()->budgetItems()->findOrFail($id));
        $this->resetItem();
        $this->dispatch('trades-changed');
    }

    /**
     * Adds typical purchase and renovation lines as a starting point.
     */
    public function addTemplateItems(): void
    {
        $model = $this->findRealEstate();
        $position = (int) $model->budgetItems()->max('position');

        foreach (['energy_advice', 'demolition', 'electrical', 'plumbing', 'heating', 'windows', 'insulation', 'bathroom', 'floors', 'painting', 'kitchen'] as $trade) {
            if (! $model->budgetItems()->where('trade', $trade)->exists()) {
                $model->budgetItems()->create([
                    'phase' => 'renovation', 'trade' => $trade, 'title' => RealEstateBudgetItem::tradeLabels()[$trade],
                    'energy_measure' => in_array($trade, RealEstateBudgetItem::ENERGY_TRADES, true), 'position' => ++$position,
                ]);
            }
        }

        $this->dispatch('trades-changed');
    }

    /**
     * Puts a trade (or a subsidy deadline) on the household's task list.
     */
    public function createTask(string $type, int $id): void
    {
        $model = $this->findRealEstate();
        [$title, $due] = match ($type) {
            'item' => (function () use ($model, $id) {
                $item = $model->budgetItems()->findOrFail($id);

                return [$model->name.': '.$item->title, $item->start_on?->toDateString()];
            })(),
            'subsidy' => (function () use ($model, $id) {
                $subsidy = $model->subsidies()->findOrFail($id);

                return [$model->name.': '.__('Apply for :program', ['program' => $subsidy->title]), $subsidy->deadline_on?->toDateString()];
            })(),
            default => abort(404),
        };

        $tasks = Collection::tasksFor((int) $this->householdId)->load('properties');
        $task = new Item([
            'household_id' => $this->householdId,
            'collection_id' => $tasks->id,
            'type' => Item::TYPE_TODO,
            'visibility' => $model->isPrivate() ? Item::VISIBILITY_PRIVATE : $tasks->entryVisibility(),
            'title' => mb_substr($title, 0, 255),
            'content' => ['body' => route('real-estate.show', $model)],
            'created_by' => Auth::id(),
            'position' => (int) Item::where('collection_id', $tasks->id)->max('position') + 1,
        ]);

        if ($due && ($dueProperty = $tasks->systemProperty('due'))) {
            $task->setPropertyValue($dueProperty, $due);
        }

        $task->save();
        $this->dispatch('toast', message: __('Task created.'));
    }

    // ── Invoices ─────────────────────────────────────────────────────────

    private function resetInvoice(): void
    {
        $this->editingInvoiceId = null;
        $this->receipt = null;
        $this->receiptMessage = null;
        $this->invoice = ['budget_item_id' => '', 'vendor' => '', 'number' => '', 'invoice_date' => today()->toDateString(), 'due_on' => '', 'amount' => '', 'labor_amount' => '', 'paid_on' => '', 'tax_treatment' => 'auto', 'notes' => '', 'net_amount' => '', 'spread_years' => '', 'work_done_on' => ''];
    }

    /**
     * A quote has been commissioned or added: budget and figures change.
     */
    #[On('budget-changed')]
    public function refreshBudget(): void {}

    /**
     * Starts the invoice of a trade with company and open amount.
     */
    #[On('invoice-for-trade')]
    public function invoiceForTrade(int $itemId): void
    {
        $item = $this->findRealEstate()->budgetItems()->with('invoices')->findOrFail($itemId);
        $open = round($item->planned_amount - (float) $item->invoices->sum('amount'), 2);
        $this->resetInvoice();
        $this->invoice = ['budget_item_id' => (string) $item->id, 'vendor' => (string) $item->contractor, 'amount' => $open > 0 ? (string) $open : ''] + $this->invoice;
        $this->tab = 'invoices';
    }

    public function editInvoice(int $id): void
    {
        $invoice = $this->findRealEstate()->invoices()->findOrFail($id);
        $this->resetInvoice();
        $this->editingInvoiceId = $invoice->id;
        $this->invoice = [
            'budget_item_id' => (string) $invoice->budget_item_id,
            'vendor' => $invoice->vendor,
            'number' => (string) $invoice->number,
            'invoice_date' => $invoice->invoice_date->toDateString(),
            'due_on' => (string) $invoice->due_on?->toDateString(),
            'amount' => (string) $invoice->amount,
            'labor_amount' => $invoice->labor_amount > 0 ? (string) $invoice->labor_amount : '',
            'paid_on' => (string) $invoice->paid_on?->toDateString(),
            'tax_treatment' => $invoice->tax_treatment,
            'notes' => (string) $invoice->notes,
            'net_amount' => (string) $invoice->net_amount,
            'spread_years' => (string) $invoice->spread_years,
            'work_done_on' => (string) $invoice->work_done_on?->toDateString(),
        ];
    }

    public function cancelInvoice(): void
    {
        $this->resetInvoice();
    }

    public function readInvoiceReceipt(FinanceReceiptAi $ai): void
    {
        $this->receiptMessage = null;
        $this->validate(['receipt' => ['nullable', 'file', 'max:20480']]);

        if (! $this->receipt || ! in_array($this->receipt->getMimeType(), FinanceReceiptAi::MEDIA_TYPES, true)) {
            $this->receiptMessage = __('Add a photo or PDF of the receipt first.');

            return;
        }

        try {
            $result = $ai->read((string) file_get_contents($this->receipt->getRealPath()), $this->receipt->getMimeType());
        } catch (AiException $exception) {
            $this->receiptMessage = $exception->getMessage();

            return;
        }

        if ($result['booked_on']) {
            $this->invoice['invoice_date'] = $result['booked_on'];
        }

        if ($result['counterparty'] !== '') {
            $this->invoice['vendor'] = $result['counterparty'];
        }

        if ($result['amount'] !== null) {
            $this->invoice['amount'] = (string) $result['amount'];
        }

        if ($result['purpose'] !== '' && $this->invoice['notes'] === '') {
            $this->invoice['notes'] = $result['purpose'];
        }

        $this->receiptMessage = $result['amount'] !== null ? __('Filled in from the receipt – please check.') : __('Nothing could be read from the receipt.');
    }

    public function saveInvoice(): void
    {
        $model = $this->findRealEstate();
        $data = $this->validate([
            'invoice.budget_item_id' => ['nullable', Rule::in($model->budgetItems()->pluck('id')->map(fn ($id) => (string) $id)->all())],
            'invoice.vendor' => ['required', 'string', 'max:255'],
            'invoice.number' => ['nullable', 'string', 'max:100'],
            'invoice.invoice_date' => ['required', 'date'],
            'invoice.due_on' => ['nullable', 'date'],
            'invoice.work_done_on' => ['nullable', 'date'],
            'invoice.amount' => ['required', 'numeric', 'min:-100000000', 'max:100000000'],
            'invoice.labor_amount' => ['nullable', 'numeric', 'min:0', 'lte:invoice.amount'],
            'invoice.paid_on' => ['nullable', 'date'],
            'invoice.net_amount' => ['nullable', 'numeric', 'min:0', 'lte:invoice.amount'],
            'invoice.spread_years' => ['nullable', 'integer', 'between:2,5'],
            'invoice.tax_treatment' => ['required', Rule::in(RealEstateInvoice::TAX_TREATMENTS)],
            'invoice.notes' => ['nullable', 'string', 'max:5000'],
            'receipt' => ['nullable', 'file', 'max:20480', 'mimes:jpg,jpeg,png,webp,gif,pdf,heic'],
        ], attributes: ['invoice.vendor' => __('Vendor'), 'invoice.amount' => __('Amount (gross, €)'), 'invoice.labor_amount' => __('Labour costs'), 'invoice.net_amount' => __('Net amount (€)')]);

        $attributes = collect($data['invoice'])->map(fn ($value) => $value === '' ? null : $value)->all();
        $attributes['labor_amount'] = (float) ($attributes['labor_amount'] ?? 0);

        $isNew = ! $this->editingInvoiceId;
        $invoice = $this->editingInvoiceId
            ? tap($model->invoices()->findOrFail($this->editingInvoiceId))->update($attributes)
            : $model->invoices()->create($attributes + ['created_by' => Auth::id()]);

        $paperless = $this->receipt && $this->receiptToPaperless ? \App\Models\PaperlessInstance::defaultFor(Auth::user()) : null;

        if ($paperless) {
            app(\App\Support\Paperless\PaperlessDocuments::class)->attach($paperless, Auth::user(), (int) $this->householdId, 'real_estate_invoice', $invoice->id, $this->receipt, trim($invoice->vendor.' '.$invoice->number));
            $this->receipt = null;
        }

        if ($this->receipt) {
            if ($invoice->receipt_path) {
                \Illuminate\Support\Facades\Storage::disk(RealEstateInvoice::RECEIPT_DISK)->delete($invoice->receipt_path);
            }

            $invoice->update([
                'receipt_path' => $this->receipt->storeAs('real-estate/'.$model->id, Str::uuid().'.'.strtolower($this->receipt->guessExtension() ?: 'bin'), RealEstateInvoice::RECEIPT_DISK),
                'receipt_name' => mb_substr($this->receipt->getClientOriginalName(), 0, 255),
                'receipt_mime' => $this->receipt->getMimeType(),
            ]);
        }

        $this->resetInvoice();

        // A new invoice stays open so further documents (e.g. earlier instalment invoices) can be attached.
        if ($isNew) {
            $this->editInvoice($invoice->id);
            $this->dispatch('toast', message: __('Invoice saved – you can now attach further documents below.'));
        }
    }

    public function markInvoicePaid(int $id): void
    {
        $invoice = $this->findRealEstate()->invoices()->findOrFail($id);
        $invoice->update(['paid_on' => $invoice->paid_on ? null : today()]);
    }

    public function deleteInvoice(int $id): void
    {
        $this->deleteWithUndo($this->findRealEstate()->invoices()->findOrFail($id));
        $this->resetInvoice();
    }

    /**
     * Links an invoice to one of the user's bank bookings; the booking date becomes the payment date.
     */
    public function linkTransaction(int $invoiceId, int $transactionId): void
    {
        $invoice = $this->findRealEstate()->invoices()->findOrFail($invoiceId);
        $transaction = Transaction::where('user_id', Auth::id())->where('household_id', $this->householdId)->find($transactionId) ?? abort(404);

        $invoice->update(['transaction_id' => $transaction->id, 'paid_on' => $transaction->booked_on]);
    }

    /**
     * Bank bookings of the user that match an open invoice (same amount, ±30 days).
     *
     * @return array<int, Transaction>
     */
    private function transactionMatches(\Illuminate\Support\Collection $invoices): array
    {
        if (! Auth::user()->canUseAddon(\App\Support\Addons::FINANCE)) {
            return [];
        }

        $matches = [];

        foreach ($invoices->filter(fn (RealEstateInvoice $invoice) => ! $invoice->transaction_id && $invoice->amount > 0) as $invoice) {
            $match = Transaction::where('user_id', Auth::id())->where('household_id', $this->householdId)
                ->where('amount', -$invoice->amount)
                ->whereBetween('booked_on', [$invoice->invoice_date->copy()->subDays(5)->toDateString(), $invoice->invoice_date->copy()->addDays(30)->toDateString()])
                ->whereNotIn('id', RealEstateInvoice::whereNotNull('transaction_id')->select('transaction_id'))
                ->orderBy('booked_on')->first();

            if ($match) {
                $matches[$invoice->id] = $match;
            }
        }

        return $matches;
    }

    // ── Subsidies ────────────────────────────────────────────────────────

    private function resetSubsidy(): void
    {
        $this->editingSubsidyId = null;
        $this->subsidy = ['program' => 'other', 'title' => '', 'kind' => 'grant', 'amount' => '', 'status' => 'idea', 'budget_item_id' => '', 'deadline_on' => '', 'applied_on' => '', 'approved_on' => '', 'paid_on' => '', 'notes' => ''];
    }

    public function useProgram(string $key): void
    {
        $program = SubsidyPrograms::all()[$key] ?? abort(404);
        $this->resetSubsidy();
        $this->subsidy = ['program' => $key, 'title' => $program['title'], 'kind' => $program['kind']] + $this->subsidy;
    }

    public function editSubsidy(int $id): void
    {
        $subsidy = $this->findRealEstate()->subsidies()->findOrFail($id);
        $this->editingSubsidyId = $subsidy->id;
        $this->subsidy = [
            ...collect($subsidy->only(['program', 'title', 'kind', 'status', 'notes']))->map(fn ($value) => (string) $value)->all(),
            'amount' => (string) $subsidy->amount,
            'budget_item_id' => (string) $subsidy->budget_item_id,
            ...collect(['deadline_on', 'applied_on', 'approved_on', 'paid_on'])->mapWithKeys(fn ($field) => [$field => (string) $subsidy->{$field}?->toDateString()])->all(),
        ];
    }

    public function cancelSubsidy(): void
    {
        $this->resetSubsidy();
    }

    public function saveSubsidy(): void
    {
        $model = $this->findRealEstate();
        $data = $this->validate([
            'subsidy.program' => ['required', 'string', 'max:40'],
            'subsidy.title' => ['required', 'string', 'max:255'],
            'subsidy.kind' => ['required', Rule::in(RealEstateSubsidy::KINDS)],
            'subsidy.amount' => ['nullable', 'numeric', 'min:0', 'max:100000000'],
            'subsidy.status' => ['required', Rule::in(RealEstateSubsidy::STATUSES)],
            'subsidy.budget_item_id' => ['nullable', Rule::in($model->budgetItems()->pluck('id')->map(fn ($id) => (string) $id)->all())],
            'subsidy.deadline_on' => ['nullable', 'date'],
            'subsidy.applied_on' => ['nullable', 'date'],
            'subsidy.approved_on' => ['nullable', 'date'],
            'subsidy.paid_on' => ['nullable', 'date'],
            'subsidy.notes' => ['nullable', 'string', 'max:5000'],
        ], attributes: ['subsidy.title' => __('Programme')])['subsidy'];

        $attributes = collect($data)->map(fn ($value) => $value === '' ? null : $value)->all();
        $attributes['amount'] = (float) ($attributes['amount'] ?? 0);

        if ($this->editingSubsidyId) {
            $model->subsidies()->findOrFail($this->editingSubsidyId)->update($attributes);
        } else {
            $model->subsidies()->create($attributes);
        }

        $this->resetSubsidy();
    }

    public function setSubsidyStatus(int $id, string $status): void
    {
        abort_unless(in_array($status, RealEstateSubsidy::STATUSES, true), 422);
        $date = ['applied' => 'applied_on', 'approved' => 'approved_on', 'paid' => 'paid_on'][$status] ?? null;
        $subsidy = $this->findRealEstate()->subsidies()->findOrFail($id);
        $subsidy->update(['status' => $status] + ($date && ! $subsidy->{$date} ? [$date => today()] : []));
    }

    public function deleteSubsidy(int $id): void
    {
        $this->deleteWithUndo($this->findRealEstate()->subsidies()->findOrFail($id));
        $this->resetSubsidy();
    }

    // ── Financing controlling (draws) ─────────────────────────────────────

    private function resetDraw(): void
    {
        $this->editingDrawId = null;
        $this->draw = ['source' => 'loan', 'loan_id' => '', 'label' => '', 'planned_amount' => '', 'planned_on' => '', 'actual_amount' => '', 'actual_on' => '', 'notes' => ''];
    }

    public function editDraw(int $id): void
    {
        $draw = $this->findRealEstate()->draws()->findOrFail($id);
        $this->editingDrawId = $draw->id;
        $this->draw = [
            'source' => $draw->source,
            'loan_id' => (string) $draw->loan_id,
            'label' => (string) $draw->label,
            'planned_amount' => $draw->planned_amount > 0 ? (string) $draw->planned_amount : '',
            'planned_on' => (string) $draw->planned_on?->toDateString(),
            'actual_amount' => $draw->actual_amount > 0 ? (string) $draw->actual_amount : '',
            'actual_on' => (string) $draw->actual_on?->toDateString(),
            'notes' => (string) $draw->notes,
        ];
    }

    public function cancelDraw(): void
    {
        $this->resetDraw();
    }

    public function saveDraw(): void
    {
        $model = $this->findRealEstate();
        $data = $this->validate([
            'draw.source' => ['required', Rule::in(RealEstateDraw::SOURCES)],
            'draw.loan_id' => ['nullable', Rule::in($model->loans()->pluck('id')->map(fn ($id) => (string) $id)->all())],
            'draw.label' => ['required', 'string', 'max:255'],
            'draw.planned_amount' => ['nullable', 'numeric', 'min:0', 'max:100000000'],
            'draw.planned_on' => ['nullable', 'date'],
            'draw.actual_amount' => ['nullable', 'numeric', 'min:0', 'max:100000000'],
            'draw.actual_on' => ['nullable', 'date'],
            'draw.notes' => ['nullable', 'string', 'max:2000'],
        ], attributes: ['draw.label' => __('Purpose')])['draw'];

        $attributes = collect($data)->map(fn ($value) => $value === '' ? null : $value)->all();
        $attributes['planned_amount'] = (float) ($attributes['planned_amount'] ?? 0);
        $attributes['actual_amount'] = (float) ($attributes['actual_amount'] ?? 0);

        // Equity is not tied to a loan.
        if ($attributes['source'] === 'equity') {
            $attributes['loan_id'] = null;
        }

        if ($this->editingDrawId) {
            $model->draws()->findOrFail($this->editingDrawId)->update($attributes);
        } else {
            $model->draws()->create($attributes + ['position' => (int) $model->draws()->max('position') + 1]);
        }

        $this->resetDraw();
    }

    /**
     * Marks the whole planned amount as disbursed today (or clears it again).
     */
    public function markDrawDone(int $id): void
    {
        $draw = $this->findRealEstate()->draws()->findOrFail($id);
        $done = $draw->actual_amount >= $draw->planned_amount && $draw->actual_amount > 0;
        $draw->update($done
            ? ['actual_amount' => 0, 'actual_on' => null]
            : ['actual_amount' => $draw->planned_amount, 'actual_on' => $draw->actual_on ?? today()]);
    }

    public function deleteDraw(int $id): void
    {
        $this->deleteWithUndo($this->findRealEstate()->draws()->findOrFail($id));
        $this->resetDraw();
    }

    public function deleteRealEstate(): void
    {
        $model = $this->findRealEstate();
        abort_unless($model->created_by === null || $model->created_by === Auth::id() || $model->household->members()->where('user_id', Auth::id())->first()?->isOwner(), 403);

        $model->delete();
        $this->redirectRoute('real-estate.index', navigate: true);
    }

    public function with(): array
    {
        $model = $this->findRealEstate()->load(['budgetItems.invoices', 'invoices.budgetItem', 'invoices.transaction', 'loans', 'subsidies.budgetItem', 'draws.loan']);
        $summary = RealEstatePlan::summary($model);

        return [
            'model' => $model,
            'summary' => $summary,
            'controlling' => $this->tab === 'controlling' ? RealEstatePlan::controlling($model, $summary) : null,
            'tax' => $this->tab === 'overview' ? RealEstateTax::forYear($model, (int) now()->year) : null,
            'figures' => $this->tab === 'overview' ? EstateFigures::of($model) : null,
            'suggestions' => $this->tab === 'subsidies' ? SubsidyPrograms::suggestionsFor($model) : [],
            'programs' => SubsidyPrograms::all(),
            'transactionMatches' => $this->tab === 'invoices' ? $this->transactionMatches($model->invoices) : [],
            'invoiceDocumentCounts' => $this->tab === 'invoices'
                ? \App\Models\ExternalLink::where('linkable_type', 'real_estate_invoice')->whereIn('linkable_id', $model->invoices->pluck('id'))->selectRaw('linkable_id, count(*) as total')->groupBy('linkable_id')->pluck('total', 'linkable_id')
                : collect(),
            // What is close stands in the task list above.
            'deadlines' => collect()
                ->concat($model->invoices->reject->isPaid()->filter(fn ($invoice) => $invoice->due_on?->gt(today()->addDays(14)))->map(fn ($invoice) => ['date' => $invoice->due_on, 'label' => __('Invoice :vendor due', ['vendor' => $invoice->vendor]), 'overdue' => $invoice->isOverdue()]))
                ->concat($model->subsidies->whereIn('status', ['idea', 'applied'])->filter(fn ($subsidy) => $subsidy->deadline_on?->gt(today()->addDays(30)))->map(fn ($subsidy) => ['date' => $subsidy->deadline_on, 'label' => __('Deadline :program', ['program' => $subsidy->title]), 'overdue' => $subsidy->deadline_on->lt(today())]))
                ->concat($model->budgetItems->where('status', '!=', 'done')->filter(fn ($item) => $item->start_on && $item->start_on->gte(today()->subDays(7)))->map(fn ($item) => ['date' => $item->start_on, 'label' => __('Start: :trade', ['trade' => $item->title]), 'overdue' => false]))
                ->sortBy('date')->take(8)->values(),
        ];
    }
}; ?>

@php
    $euro = fn ($value, $decimals = 0) => number_format((float) $value, $decimals, ',', '.').' €';
    $input = 'mt-1 block w-full rounded-md border-gray-300 text-sm dark:border-gray-700 dark:bg-gray-900 dark:text-gray-200';
@endphp

<div>
    <x-slot name="header">
        <x-page-header :title="$model->name" :back="[route('real-estate.index'), __('Real estate')]"
            :subtitle="collect([\App\Models\RealEstate::statusLabels()[$model->status] ?? $model->status, \App\Models\RealEstate::usageLabels()[$model->usage] ?? null, $model->isPrivate() ? __('Only for me') : null])->filter()->implode(' · ')" />
    </x-slot>

    <div class="py-6">
        <div class="max-w-6xl mx-auto px-4 sm:px-6 lg:px-8 space-y-5">
            <x-section-nav two-level area="real_estate" :label="__('Sections')" :active="$tab" :groups="[
                __('Overview') => ['overview' => ['📊', __('Overview'), null]],
                __('Purchase') => ['purchase' => ['🏷', __('Purchase details'), null], 'financing' => ['💳', __('Financing'), null], 'value' => ['📈', __('Value development'), null], 'account' => ['📒', __('Property account'), null]],
                __('Building works') => ['budget' => ['🧱', __('Budget & trades'), null], 'invoices' => ['🧾', __('Invoices'), null], 'controlling' => ['🏦', __('Controlling'), null], 'time' => ['⏱', __('Helper hours'), null], 'subsidies' => ['🎁', __('Subsidies'), null]],
                __('Letting') => ['rental' => ['🔑', __('Tenants'), null], 'costs' => ['💶', __('Costs'), null]],
                __('Papers') => ['documents' => ['🗂', __('Receipts and documents'), null], 'tax' => ['🏛', __('Tax'), null], 'photos' => ['📷', __('Pictures'), null], 'expose' => ['📰', __('Exposé'), null]],
            ]" />

            @include('real-estate.partials.'.$tab)
            @if ($tab === 'overview')
                <section class="rounded-2xl bg-white p-5 shadow-xs dark:bg-gray-800"><livewire:links-panel type="real_estate" :id="$model->id" :wire:key="'links-real_estate-'.$model->id" /></section>
            @endif
        </div>
    </div>
</div>
