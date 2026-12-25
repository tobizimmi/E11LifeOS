<?php

namespace App\Models;

use App\Models\Concerns\HasDocumentLinks;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Something broken in a property, from the report to the paid invoice.
 *
 * @property Carbon $reported_on
 * @property ?Carbon $done_on
 */
#[Fillable(['real_estate_id', 'unit_id', 'invoice_id', 'created_by', 'title', 'description', 'status', 'reported_on', 'done_on', 'contractor'])]
class RealEstateRepair extends Model
{
    use HasDocumentLinks;

    public const REPORTED = 'reported';

    public const ORDERED = 'ordered';

    public const DONE = 'done';

    public const STATUSES = [self::REPORTED, self::ORDERED, self::DONE];

    protected $attributes = ['status' => self::REPORTED];

    protected function casts(): array
    {
        return ['reported_on' => 'date', 'done_on' => 'date'];
    }

    /**
     * @return array<string, string>
     */
    public static function statusLabels(): array
    {
        return [self::REPORTED => __('Reported'), self::ORDERED => __('Tradesperson ordered'), self::DONE => __('Fixed')];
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
     * @return BelongsTo<RealEstateInvoice, $this>
     */
    public function invoice(): BelongsTo
    {
        return $this->belongsTo(RealEstateInvoice::class, 'invoice_id');
    }
}
