<?php

namespace App\Models;

use App\Models\Concerns\HasDocumentLinks;
use App\Models\Concerns\HasShareTokens;
use App\Support\RealEstate\RentHistory;
use App\Support\RealEstate\Units;
use Carbon\CarbonInterface;
use Database\Factories\RealEstateTenantFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Carbon;

/**
 * A tenant of a let property together with the terms of the lease. The rent that applies on a day
 * comes from the rent changes (rentOn()); cold_rent and utilities_advance hold the current one.
 *
 * @property Carbon $move_in_on
 * @property ?Carbon $move_out_on
 * @property ?Carbon $deposit_paid_on
 * @property ?Carbon $lease_end_on
 * @property ?Carbon $last_rent_change_on
 * @property ?Carbon $notice_received_on
 * @property ?array{clauses: list<array{title: string, body: string}>, annexes: list<array{title: string, body: string}>} $lease_texts
 */
#[Fillable([
    'real_estate_id', 'created_by', 'unit', 'name', 'email', 'phone', 'previous_address', 'persons', 'area', 'move_in_on', 'move_out_on',
    'cold_rent', 'utilities_advance', 'garage_rent', 'deposit', 'deposit_paid_on', 'deposit_account', 'payment_reference', 'lease_end_on', 'notice_months', 'rent_adjustment',
    'index_base', 'index_base_month', 'last_rent_change_on', 'portal_token', 'due_day', 'special_terms', 'notes',
    'unit_id', 'notice_received_on', 'notice_by', 'new_address', 'lease_texts',
])]
#[Hidden(['portal_token', 'portal_token_encrypted'])]
class RealEstateTenant extends Model
{
    /** @use HasFactory<RealEstateTenantFactory> */
    use HasDocumentLinks, HasFactory, HasShareTokens;

    public const RENT_ADJUSTMENTS = ['none', 'index', 'graduated'];

    public const NOTICE_BY = ['tenant', 'landlord', 'agreement'];

    protected static function booted(): void
    {
        static::saving(function (RealEstateTenant $tenant): void {
            // The flat can be named (forms, older app versions) or chosen; both always belong together.
            if ($tenant->isDirty('unit_id')) {
                $tenant->unit = $tenant->unit_id ? RealEstateUnit::where('real_estate_id', $tenant->real_estate_id)->find($tenant->unit_id)?->name : null;
            } elseif ($tenant->isDirty('unit')) {
                $tenant->unit = trim((string) $tenant->unit) ?: null;
                $tenant->unit_id = $tenant->unit === null ? null : Units::named($tenant->real_estate_id, $tenant->unit, $tenant->area)->id;
            }
        });

        // A rent corrected by hand also corrects the change it comes from.
        static::updated(fn (RealEstateTenant $tenant) => $tenant->wasChanged(['cold_rent', 'utilities_advance']) ? RentHistory::corrected($tenant) : null);
    }

    protected function casts(): array
    {
        return [
            'persons' => 'integer',
            'area' => 'float',
            'move_in_on' => 'date',
            'move_out_on' => 'date',
            'cold_rent' => 'float',
            'utilities_advance' => 'float',
            'garage_rent' => 'float',
            'deposit' => 'float',
            'deposit_paid_on' => 'date',
            'lease_end_on' => 'date',
            'notice_months' => 'integer',
            'due_day' => 'integer',
            'index_base' => 'float',
            'last_rent_change_on' => 'date',
            'notice_received_on' => 'date',
            'lease_texts' => 'array',
        ];
    }

    /**
     * @return array<string, string>
     */
    public static function rentAdjustmentLabels(): array
    {
        return ['none' => __('Fixed rent'), 'index' => __('Index rent'), 'graduated' => __('Graduated rent')];
    }

    /**
     * The rent that applies on a day.
     *
     * @return array{cold: float, advance: float}
     */
    public function rentOn(CarbonInterface $date): array
    {
        $changes = $this->rentChanges->where('status', RealEstateRentChange::ACCEPTED);
        $first = $changes->first();
        $rent = $first ? ['cold' => $first->old_cold_rent, 'advance' => $first->old_advance] : ['cold' => $this->cold_rent, 'advance' => $this->utilities_advance];

        // Each change only counts for what it changes: a new advance payment leaves the cold rent alone.
        foreach ($changes as $change) {
            if ($change->effective_on->gt($date)) {
                break;
            }

            $rent = ['cold' => $change->changesColdRent() ? $change->new_cold_rent : $rent['cold'], 'advance' => $change->changesAdvance() ? $change->new_advance : $rent['advance']];
        }

        return $rent;
    }

    /**
     * Cold rent and advance payment of a month (today's without one).
     */
    public function monthlyTotal(?CarbonInterface $date = null): float
    {
        $rent = $this->rentOn($date ?? today());

        return round($rent['cold'] + $rent['advance'], 2);
    }

    /**
     * The part of a month the tenant lives there: 1 for a whole one, by the day when moving in or out.
     */
    public function shareOf(CarbonInterface $month): float
    {
        $start = Carbon::parse($month)->startOfMonth();

        return $this->daysIn($start, $start->copy()->endOfMonth()->startOfDay()) / $start->daysInMonth;
    }

    /**
     * What is owed for a month, by the day when moving in or out.
     */
    public function owedIn(CarbonInterface $month): float
    {
        return round($this->monthlyTotal($month) * $this->shareOf($month), 2);
    }

    /**
     * Cold rent of a month, by the day when moving in or out.
     */
    public function coldRentIn(CarbonInterface $month): float
    {
        return round($this->rentOn($month)['cold'] * $this->shareOf($month), 2);
    }

    /**
     * The rent after everything that is already agreed, even if it only applies later.
     *
     * @return array{cold: float, advance: float}
     */
    public function agreedRent(): array
    {
        return $this->rentOn(Carbon::create(9999, 1, 1));
    }

    /**
     * Text that identifies the tenant's transfers: the payment reference or the name.
     */
    public function reference(): string
    {
        return trim((string) ($this->payment_reference ?: $this->name));
    }

    public function isActiveOn(CarbonInterface $date): bool
    {
        return $this->move_in_on->lte($date) && ($this->move_out_on === null || $this->move_out_on->gte($date));
    }

    /**
     * Whether the tenant lives there during (a part of) the month.
     */
    public function livesInMonth(CarbonInterface $month): bool
    {
        return $this->move_in_on->lte($month->copy()->endOfMonth()) && ($this->move_out_on === null || $this->move_out_on->gte($month->copy()->startOfMonth()));
    }

    /**
     * Days the tenant lived there within the period.
     */
    public function daysIn(CarbonInterface $start, CarbonInterface $end): int
    {
        $from = $this->move_in_on->max($start);
        $to = ($this->move_out_on ?? Carbon::parse($end))->min($end);

        return $from->gt($to) ? 0 : (int) $from->diffInDays($to) + 1;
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
    public function rentedUnit(): BelongsTo
    {
        return $this->belongsTo(RealEstateUnit::class, 'unit_id');
    }

    /**
     * @return HasMany<RealEstateRentChange, $this>
     */
    public function rentChanges(): HasMany
    {
        return $this->hasMany(RealEstateRentChange::class, 'tenant_id')->orderBy('effective_on')->orderBy('id');
    }

    /**
     * @return HasOne<RealEstateDepositSettlement, $this>
     */
    public function depositSettlement(): HasOne
    {
        return $this->hasOne(RealEstateDepositSettlement::class, 'tenant_id');
    }

    /**
     * @return array<string, string>
     */
    public static function noticeByLabels(): array
    {
        return ['tenant' => __('The tenant gave notice'), 'landlord' => __('I gave notice'), 'agreement' => __('Agreed together')];
    }

    /**
     * @return HasMany<RealEstateHandover, $this>
     */
    public function handovers(): HasMany
    {
        return $this->hasMany(RealEstateHandover::class, 'tenant_id')->orderByDesc('handed_over_on');
    }

    /**
     * The earliest day an index rent may change again: twelve months after the last change
     * (or the move-in), § 557b BGB.
     */
    public function nextIndexChangeOn(): Carbon
    {
        return ($this->last_rent_change_on ?? $this->move_in_on)->copy()->addYear();
    }

    /**
     * @return HasMany<RealEstateRentPayment, $this>
     */
    public function payments(): HasMany
    {
        return $this->hasMany(RealEstateRentPayment::class, 'tenant_id')->orderBy('month');
    }

    /**
     * @return list<string>
     */
    protected function shareTokenAttributes(): array
    {
        return ['portal_token'];
    }
}
