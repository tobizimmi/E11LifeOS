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
 * @property ?Carbon $work_done_on
 * @property ?Carbon $due_on
 * @property ?Carbon $paid_on
 */
#[Fillable(['real_estate_id', 'budget_item_id', 'created_by', 'vendor', 'number', 'invoice_date', 'work_done_on', 'due_on', 'amount', 'labor_amount', 'paid_on', 'tax_treatment', 'transaction_id', 'receipt_path', 'receipt_name', 'receipt_mime', 'notes', 'helper_id', 'helper_month', 'upkeep', 'maintenance_id', 'net_amount', 'spread_years'])]
class RealEstateInvoice extends Model
{
    /** @use HasFactory<RealEstateInvoiceFactory> */
    use HasFactory;

    public const RECEIPT_DISK = 'secure';

    /**
     * auto: derived from the budget line and the usage of the property.
     */
    public const TAX_TREATMENTS = ['auto', 'acquisition', 'improvement', 'maintenance', 'running', 'craftsman', 'energy', 'none'];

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
            'work_done_on' => 'date',
            'paid_on' => 'date',
            'amount' => 'float',
            'labor_amount' => 'float',
            'net_amount' => 'float',
            'spread_years' => 'integer',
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
            'improvement' => __('Clear upgrade of the building (depreciation)'),
            'maintenance' => __('Maintenance (deductible for letting)'),
            'running' => __('Yearly work (outside the 15 % limit)'),
            'craftsman' => __('Craftsman services (§ 35a)'),
            'energy' => __('Energy renovation (§ 35c)'),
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
     * When the work was done: decides about the 15 % limit.
     */
    public function workDate(): Carbon
    {
        return $this->work_done_on ?? $this->invoice_date;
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
