<?php

namespace App\Models;

use Database\Factories\RealEstateInvoiceFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;

/**
 * An invoice for a property (purchase costs, craftsmen, material …), optionally with the
 * receipt, its budget line and the matching bank booking.
 *
 * @property ?Carbon $invoice_date
 * @property ?Carbon $due_on
 * @property ?Carbon $paid_on
 * @property ?Carbon $work_done_on
 */
#[Fillable(['real_estate_id', 'budget_item_id', 'created_by', 'vendor', 'number', 'invoice_date', 'due_on', 'amount', 'labor_amount', 'paid_on', 'tax_treatment', 'transaction_id', 'receipt_path', 'receipt_name', 'receipt_mime', 'notes', 'helper_id', 'helper_month', 'upkeep', 'maintenance_id', 'work_done_on', 'spread_years', 'useful_life', 'unit_id'])]
class RealEstateInvoice extends Model
{
    /** @use HasFactory<RealEstateInvoiceFactory> */
    use HasFactory;

    public const RECEIPT_DISK = 'secure';

    /**
     * auto: derived from the budget line and the usage of the property.
     */
    public const TAX_TREATMENTS = ['auto', 'acquisition', 'maintenance', 'craftsman', 'energy', 'immediate', 'low_value', 'asset', 'extension', 'financing', 'other', 'none'];

    /** Repairs and maintenance: not part of the budget of purchase and renovation. */
    public const REPAIR = 'repair';

    public const MAINTENANCE = 'maintenance';

    protected static function booted(): void
    {
        static::deleted(function (RealEstateInvoice $invoice) {
            ExternalLink::where('linkable_type', 'real_estate_invoice')->where('linkable_id', $invoice->id)->get()->each->delete();

            if ($invoice->receipt_path) {
                Storage::disk(self::RECEIPT_DISK)->delete($invoice->receipt_path);
            }
        });
    }

    protected function casts(): array
    {
        return [
            'invoice_date' => 'date',
            'due_on' => 'date',
            'paid_on' => 'date',
            'amount' => 'float',
            'labor_amount' => 'float',
            'work_done_on' => 'date',
            'spread_years' => 'integer',
            'useful_life' => 'integer',
        ];
    }

    /**
     * @return array<string, string>
     */
    public static function taxTreatmentLabels(): array
    {
        return [
            'auto' => __('Automatic'),
            'acquisition' => __('Purchase / production costs (depreciation)'),
            'maintenance' => __('Maintenance (deductible for letting)'),
            'craftsman' => __('Craftsman services (§ 35a)'),
            'energy' => __('Energy renovation (§ 35c)'),
            'immediate' => __('Yearly servicing (at once, without the 15 % limit)'),
            'low_value' => __('Low-value item up to 800 € net (at once)'),
            'asset' => __('Asset with its own depreciation (kitchen, furniture)'),
            'extension' => __('Extension (depreciated with the building)'),
            'financing' => __('Costs of the loan (land charge, valuation)'),
            'other' => __('Other costs of letting (adviser, adverts, trips)'),
            'none' => __('Not tax-relevant'),
        ];
    }

    /**
     * @return BelongsTo<RealEstate, $this>
     */
    public function realEstate(): BelongsTo
    {
        return $this->belongsTo(RealEstate::class);
    }

    /**
     * @return BelongsTo<RealEstateBudgetItem, $this>
     */
    public function budgetItem(): BelongsTo
    {
        return $this->belongsTo(RealEstateBudgetItem::class, 'budget_item_id');
    }

    /**
     * @return BelongsTo<Transaction, $this>
     */
    public function transaction(): BelongsTo
    {
        return $this->belongsTo(Transaction::class);
    }

    /**
     * @return BelongsTo<RealEstateMaintenance, $this>
     */
    public function maintenance(): BelongsTo
    {
        return $this->belongsTo(RealEstateMaintenance::class, 'maintenance_id');
    }

    /**
     * @return BelongsTo<RealEstateUnit, $this>
     */
    public function unit(): BelongsTo
    {
        return $this->belongsTo(RealEstateUnit::class, 'unit_id');
    }

    /**
     * The day of the work or the delivery; without one the date of the invoice.
     */
    public function workDate(): Carbon
    {
        return $this->work_done_on ?? Carbon::parse($this->invoice_date);
    }

    public function isPaid(): bool
    {
        return $this->paid_on !== null;
    }

    public function isOverdue(): bool
    {
        return ! $this->isPaid() && $this->due_on !== null && $this->due_on->lt(today());
    }
}
