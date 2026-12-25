<?php

namespace App\Models;

use App\Models\Concerns\HasDocumentLinks;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * A check or service that comes back (heating, chimney, smoke detectors, gutters …).
 *
 * @property Carbon $due_on
 * @property ?list<string> $done_dates
 */
#[Fillable(['real_estate_id', 'unit_id', 'created_by', 'title', 'interval_months', 'due_on', 'contractor', 'notes', 'done_dates'])]
class RealEstateMaintenance extends Model
{
    use HasDocumentLinks;

    protected $attributes = ['interval_months' => 12];

    protected function casts(): array
    {
        return ['interval_months' => 'integer', 'due_on' => 'date', 'done_dates' => 'array'];
    }

    public function isDue(): bool
    {
        return $this->due_on->lte(today());
    }

    /**
     * @return BelongsTo<RealEstate, $this>
     */
    public function realEstate(): BelongsTo
    {
        return $this->belongsTo(RealEstate::class);
    }

    /**
     * @return BelongsTo<RealEstateUnit, $this>
     */
    public function unit(): BelongsTo
    {
        return $this->belongsTo(RealEstateUnit::class, 'unit_id');
    }

    /**
     * @return HasMany<RealEstateInvoice, $this>
     */
    public function invoices(): HasMany
    {
        return $this->hasMany(RealEstateInvoice::class, 'maintenance_id')->orderByDesc('invoice_date');
    }
}
