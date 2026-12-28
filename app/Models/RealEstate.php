<?php

namespace App\Models;

use App\Models\Concerns\HasShareTokens;
use App\Models\Concerns\IsLinkTarget;
use App\Support\RealEstate\TaxCase;
use Database\Factories\RealEstateFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * A property that is bought, renovated, lived in or let: purchase, financing, budget,
 * invoices, subsidies and tax (addon "real_estate"). Shared with the household unless private.
 *
 * @property ?Carbon $purchase_date
 * @property ?array<string, mixed> $earnings_inputs
 * @property ?array<string, mixed> $tax_case
 * @property ?float $local_rent
 * @property ?array<string, array<string, mixed>> $expose
 */
#[Fillable([
    'household_id', 'created_by', 'visibility', 'name', 'street', 'postal_code', 'city', 'state', 'usage', 'rental_share', 'status',
    'purchase_price', 'purchase_date', 'land_share', 'transfer_tax_rate', 'notary_rate', 'land_registry_rate', 'broker_rate',
    'living_area', 'plot_area', 'construction_year', 'equity', 'monthly_rent', 'monthly_costs', 'tax_rate', 'notes',
    'applicant_token', 'applicant_intro', 'applicant_rent', 'landlord_name', 'landlord_address', 'landlord_iban',
    'clock_token', 'clock_registration', 'clock_ranking', 'tight_market', 'savings_rate', 'liquid_funds',
    'depreciation_method', 'depreciation_rate', 'special_depreciation_base', 'earnings_inputs', 'expose', 'tax_case', 'local_rent',
])]
#[Hidden(['applicant_token', 'applicant_token_encrypted', 'clock_token', 'clock_token_encrypted'])]
class RealEstate extends Model
{
    /** @use HasFactory<RealEstateFactory> */
    use HasFactory, HasShareTokens, IsLinkTarget;

    public const OWNER = 'owner';

    public const RENTAL = 'rental';

    public const MIXED = 'mixed';

    public const USAGES = [self::OWNER, self::RENTAL, self::MIXED];

    public const STATUSES = ['search', 'planning', 'purchased', 'renovation', 'done'];

    /**
     * Real estate transfer tax per state in % (as of 2026 – can be overridden per property).
     */
    public const TRANSFER_TAX = [
        'BW' => 5.0, 'BY' => 3.5, 'BE' => 6.0, 'BB' => 6.5, 'HB' => 5.5, 'HH' => 5.5, 'HE' => 6.0, 'MV' => 6.0,
        'NI' => 5.0, 'NW' => 6.5, 'RP' => 5.0, 'SL' => 6.5, 'SN' => 5.5, 'ST' => 5.0, 'SH' => 6.5, 'TH' => 5.0,
    ];

    protected $attributes = [
        'visibility' => Item::VISIBILITY_SHARED,
        'depreciation_method' => 'linear',
    ];

    protected static function booted(): void
    {
        // The landlord's details are entered once: a new property takes them from the last one of its owner.
        static::creating(function (RealEstate $realEstate): void {
            if ($realEstate->landlord_name === null && $realEstate->created_by !== null) {
                $last = self::where('household_id', $realEstate->household_id)->where('created_by', $realEstate->created_by)->whereNotNull('landlord_name')->latest('id')->first();
                $realEstate->fill($last?->only(['landlord_name', 'landlord_address', 'landlord_iban']) ?? []);
            }
        });
        // Invoices one by one, so their receipts and document links are removed too.
        static::deleting(function (RealEstate $realEstate): void {
            $realEstate->invoices()->get()->each->delete();
            $realEstate->repairs()->get()->each->delete();
            $realEstate->maintenances()->get()->each->delete();
            $realEstate->costs()->get()->each->delete();
            $realEstate->photos()->get()->each->delete();
            $realEstate->handovers()->get()->each->delete();
            ExternalLink::where('linkable_type', 'real_estate')->where('linkable_id', $realEstate->id)->get()->each->delete();
        });
    }

    protected function casts(): array
    {
        return [
            'purchase_date' => 'date',
            'rental_share' => 'integer',
            'purchase_price' => 'float',
            'land_share' => 'float',
            'transfer_tax_rate' => 'float',
            'notary_rate' => 'float',
            'land_registry_rate' => 'float',
            'broker_rate' => 'float',
            'living_area' => 'float',
            'plot_area' => 'float',
            'construction_year' => 'integer',
            'equity' => 'float',
            'monthly_rent' => 'float',
            'monthly_costs' => 'float',
            'tax_rate' => 'float',
            'applicant_rent' => 'float',
            'clock_registration' => 'boolean',
            'clock_ranking' => 'boolean',
            'tight_market' => 'boolean',
            'savings_rate' => 'float',
            'liquid_funds' => 'float',
            'depreciation_rate' => 'float',
            'special_depreciation_base' => 'float',
            'earnings_inputs' => 'array',
            'expose' => 'array',
            'tax_case' => 'array',
            'local_rent' => 'float',
        ];
    }

    /**
     * @return array<string, string>
     */
    public static function stateNames(): array
    {
        return [
            'BW' => 'Baden-Württemberg', 'BY' => 'Bayern', 'BE' => 'Berlin', 'BB' => 'Brandenburg', 'HB' => 'Bremen', 'HH' => 'Hamburg',
            'HE' => 'Hessen', 'MV' => 'Mecklenburg-Vorpommern', 'NI' => 'Niedersachsen', 'NW' => 'Nordrhein-Westfalen', 'RP' => 'Rheinland-Pfalz',
            'SL' => 'Saarland', 'SN' => 'Sachsen', 'ST' => 'Sachsen-Anhalt', 'SH' => 'Schleswig-Holstein', 'TH' => 'Thüringen',
        ];
    }

    /**
     * @return array<string, string>
     */
    public static function usageLabels(): array
    {
        return [self::OWNER => __('Lived in myself'), self::RENTAL => __('Let'), self::MIXED => __('Partly let')];
    }

    /**
     * @return array<string, string>
     */
    public static function statusLabels(): array
    {
        return [
            'search' => __('Searching'),
            'planning' => __('Planning purchase'),
            'purchased' => __('Bought'),
            'renovation' => __('Renovating'),
            'done' => __('Work finished'),
        ];
    }

    /**
     * Shared properties of the household plus the user's own private ones.
     *
     * @param  Builder<RealEstate>  $query
     */
    public function scopeVisibleTo(Builder $query, User $user, int $householdId): void
    {
        $query->where('household_id', $householdId)
            ->where(fn (Builder $query) => $query->where('visibility', Item::VISIBILITY_SHARED)->orWhere('created_by', $user->id));
    }

    /**
     * @return BelongsTo<Household, $this>
     */
    public function household(): BelongsTo
    {
        return $this->belongsTo(Household::class);
    }

    public function isLet(): bool
    {
        return $this->usage !== self::OWNER;
    }

    /**
     * @return HasMany<RealEstateTenant, $this>
     */
    public function tenants(): HasMany
    {
        return $this->hasMany(RealEstateTenant::class)->orderByDesc('move_in_on');
    }

    /**
     * @return HasMany<RealEstateUnit, $this>
     */
    public function units(): HasMany
    {
        return $this->hasMany(RealEstateUnit::class)->orderBy('position')->orderBy('name');
    }

    /**
     * @return HasMany<RealEstateOwner, $this>
     */
    public function owners(): HasMany
    {
        return $this->hasMany(RealEstateOwner::class)->orderBy('position')->orderBy('id');
    }

    /**
     * @return HasMany<RealEstateLeaseText, $this>
     */
    public function leaseTexts(): HasMany
    {
        return $this->hasMany(RealEstateLeaseText::class)->orderBy('position')->orderBy('id');
    }

    /**
     * Who lets the property: the co-owners, otherwise the landlord's name.
     */
    public function landlordNames(): string
    {
        return $this->owners->isNotEmpty() ? $this->owners->pluck('name')->join(', ', ' und ') : trim((string) $this->landlord_name);
    }

    /**
     * @return HasMany<RealEstateUtilityStatement, $this>
     */
    public function utilityStatements(): HasMany
    {
        return $this->hasMany(RealEstateUtilityStatement::class)->orderByDesc('year');
    }

    /**
     * @return HasMany<RealEstateValuation, $this>
     */
    public function valuations(): HasMany
    {
        return $this->hasMany(RealEstateValuation::class)->orderBy('valued_on');
    }

    /**
     * @return HasMany<RealEstateApplicant, $this>
     */
    public function applicants(): HasMany
    {
        return $this->hasMany(RealEstateApplicant::class)->latest();
    }

    /**
     * @return HasMany<RealEstateBudgetItem, $this>
     */
    public function budgetItems(): HasMany
    {
        return $this->hasMany(RealEstateBudgetItem::class)->orderBy('phase')->orderBy('position')->orderBy('id');
    }

    /**
     * @return HasMany<RealEstateInvoice, $this>
     */
    public function invoices(): HasMany
    {
        return $this->hasMany(RealEstateInvoice::class)->orderByDesc('invoice_date')->orderByDesc('id');
    }

    /**
     * @return HasMany<RealEstateCost, $this>
     */
    public function costs(): HasMany
    {
        return $this->hasMany(RealEstateCost::class)->orderBy('recoverable')->orderBy('label')->orderBy('id');
    }

    /**
     * @return HasMany<RealEstateRepair, $this>
     */
    public function repairs(): HasMany
    {
        return $this->hasMany(RealEstateRepair::class)->orderByDesc('reported_on')->orderByDesc('id');
    }

    /**
     * @return HasMany<RealEstateMaintenance, $this>
     */
    public function maintenances(): HasMany
    {
        return $this->hasMany(RealEstateMaintenance::class)->orderBy('due_on')->orderBy('id');
    }

    /**
     * @return HasMany<RealEstateSnooze, $this>
     */
    public function snoozes(): HasMany
    {
        return $this->hasMany(RealEstateSnooze::class);
    }

    /**
     * @return HasMany<RealEstateMeter, $this>
     */
    public function meters(): HasMany
    {
        return $this->hasMany(RealEstateMeter::class)->orderBy('name')->orderBy('id');
    }

    /**
     * @return HasMany<RealEstateHelper, $this>
     */
    public function helpers(): HasMany
    {
        return $this->hasMany(RealEstateHelper::class)->orderBy('name');
    }

    /**
     * @return HasMany<RealEstateTimeEntry, $this>
     */
    public function timeEntries(): HasMany
    {
        return $this->hasMany(RealEstateTimeEntry::class)->orderByDesc('started_at');
    }

    /**
     * @return HasMany<RealEstatePart, $this>
     */
    public function parts(): HasMany
    {
        return $this->hasMany(RealEstatePart::class);
    }

    /**
     * @return HasMany<RealEstatePhoto, $this>
     */
    public function photos(): HasMany
    {
        return $this->hasMany(RealEstatePhoto::class);
    }

    /**
     * @return HasMany<RealEstateHandover, $this>
     */
    public function handovers(): HasMany
    {
        return $this->hasMany(RealEstateHandover::class)->orderByDesc('handed_over_on');
    }

    /**
     * @return HasMany<RealEstateLoan, $this>
     */
    public function loans(): HasMany
    {
        return $this->hasMany(RealEstateLoan::class)->orderBy('id');
    }

    /**
     * @return HasMany<RealEstateScenario, $this>
     */
    public function scenarios(): HasMany
    {
        return $this->hasMany(RealEstateScenario::class)->orderBy('name');
    }

    /**
     * @return HasMany<RealEstateSubsidy, $this>
     */
    public function subsidies(): HasMany
    {
        return $this->hasMany(RealEstateSubsidy::class)->orderBy('id');
    }

    /**
     * @return HasMany<RealEstateDraw, $this>
     */
    public function draws(): HasMany
    {
        return $this->hasMany(RealEstateDraw::class)->orderBy('source')->orderBy('position')->orderBy('id');
    }

    /**
     * Bought and not sold again. "Planning" is what a new property starts with, so a purchase date in the
     * past counts more than it.
     */
    public function isOwned(): bool
    {
        $planned = $this->status === 'search' || ($this->status === 'planning' && ! $this->purchase_date?->lte(today()));

        return ! $planned && ! TaxCase::of($this)->isSold();
    }

    public function isPrivate(): bool
    {
        return $this->visibility === Item::VISIBILITY_PRIVATE;
    }

    /**
     * Let share in % (0 = lived in, 100 = fully let).
     */
    public function rentalShare(): int
    {
        return match ($this->usage) {
            self::RENTAL => 100,
            self::MIXED => max(0, min(100, $this->rental_share)),
            default => 0,
        };
    }

    public function transferTaxRate(): float
    {
        return $this->transfer_tax_rate ?? (self::TRANSFER_TAX[$this->state] ?? 5.0);
    }

    public function address(): string
    {
        return trim(implode(', ', array_filter([$this->street, trim($this->postal_code.' '.$this->city)])));
    }

    /**
     * @return list<string>
     */
    protected function shareTokenAttributes(): array
    {
        return ['applicant_token', 'clock_token'];
    }

    /**
     * @return HasMany<RealEstateAsset, $this>
     */
    public function assets(): HasMany
    {
        return $this->hasMany(RealEstateAsset::class)->orderByDesc('acquired_on');
    }

    /**
     * @return HasMany<RealEstateTaxYear, $this>
     */
    public function taxYears(): HasMany
    {
        return $this->hasMany(RealEstateTaxYear::class);
    }
}
