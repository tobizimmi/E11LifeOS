<?php

namespace App\Support\RealEstate;

use App\Models\RealEstateDepositSettlement;
use App\Models\RealEstateHandover;
use App\Models\RealEstateRentChange;
use App\Models\RealEstateTenant;
use App\Models\RealEstateUnit;
use App\Models\RealEstateUtilityStatement;
use App\Support\Life\PublicHolidays;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;

/**
 * The life of a tenancy: notice with its end, what is to do when the tenant changes, the deposit
 * and everything that has happened so far (tenant file).
 */
class Tenancy
{
    /**
     * When a flat has to be handed back after a notice (§ 573c BGB): received by the third working day
     * of a month, it ends with the second month after it. The landlord has to add three months after
     * five and another three after eight years.
     */
    public static function noticeEnd(RealEstateTenant $tenant, Carbon $received, string $by): Carbon
    {
        $months = 3;

        if ($by === 'landlord') {
            $years = $tenant->move_in_on->copy()->diffInYears($received);
            $months += ($years >= 5 ? 3 : 0) + ($years >= 8 ? 3 : 0);
        } elseif ($tenant->notice_months > 0) {
            // A longer notice period than the statutory one does not bind the tenant.
            $months = min(3, $tenant->notice_months);
        }

        // A fixed-term lease ends on its day; there is no ordinary notice before.
        if ($tenant->lease_end_on?->gt($received) && $by !== 'agreement') {
            return $tenant->lease_end_on->copy();
        }

        $late = $received->copy()->startOfDay()->gt(self::thirdWorkingDay($received, (string) $tenant->realEstate->state));

        return $received->copy()->startOfMonth()->addMonths($months - 1 + ($late ? 1 : 0))->endOfMonth()->startOfDay();
    }

    /**
     * Saturday is a working day here.
     */
    public static function thirdWorkingDay(Carbon $month, string $state): Carbon
    {
        $holidays = PublicHolidays::for($month->year, $state);
        $day = $month->copy()->startOfMonth();
        $count = 0;

        while (true) {
            if (! $day->isSunday() && ! isset($holidays[$day->toDateString()]) && ++$count === 3) {
                return $day;
            }

            $day->addDay();
        }
    }

    /**
     * @return array<string, list<mixed>>
     */
    public static function noticeRules(RealEstateTenant $tenant, string $prefix = ''): array
    {
        return [
            $prefix.'received_on' => ['required', 'date', 'after:2000-01-01', 'before:2100-01-01'],
            $prefix.'by' => ['required', Rule::in(RealEstateTenant::NOTICE_BY)],
            $prefix.'move_out_on' => ['nullable', 'date', 'after_or_equal:'.$tenant->move_in_on->toDateString(), 'before:2100-01-01'],
            $prefix.'new_address' => ['nullable', 'string', 'max:255'],
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public static function giveNotice(RealEstateTenant $tenant, array $data): void
    {
        $received = Carbon::parse((string) $data['received_on']);
        $tenant->update([
            'notice_received_on' => $received->toDateString(),
            'notice_by' => $data['by'],
            'move_out_on' => ($data['move_out_on'] ?? null) ?: self::noticeEnd($tenant, $received, (string) $data['by'])->toDateString(),
            'new_address' => trim((string) ($data['new_address'] ?? '')) ?: $tenant->new_address,
        ]);
    }

    public static function withdrawNotice(RealEstateTenant $tenant): void
    {
        $tenant->update(['notice_received_on' => null, 'notice_by' => null, 'move_out_on' => null]);
    }

    /**
     * @return array<string, list<mixed>>
     */
    public static function depositRules(string $prefix = ''): array
    {
        $money = ['nullable', 'numeric', 'min:0', 'max:1000000'];

        return [
            $prefix.'settled_on' => ['required', 'date', 'after:2000-01-01', 'before:2100-01-01'],
            $prefix.'deposit' => ['required', 'numeric', 'min:0', 'max:1000000'],
            $prefix.'interest' => $money,
            $prefix.'retained' => $money,
            $prefix.'paid_out_on' => ['nullable', 'date'],
            $prefix.'notes' => ['nullable', 'string', 'max:5000'],
            $prefix.'deductions' => ['array', 'max:30'],
            $prefix.'deductions.*.label' => ['required', 'string', 'max:255'],
            $prefix.'deductions.*.amount' => ['required', 'numeric', 'min:0', 'max:1000000'],
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public static function settleDeposit(RealEstateTenant $tenant, array $data): RealEstateDepositSettlement
    {
        $settlement = RealEstateDepositSettlement::updateOrCreate(['tenant_id' => $tenant->id], [
            'settled_on' => $data['settled_on'],
            'deposit' => round((float) $data['deposit'], 2),
            'interest' => round((float) ($data['interest'] ?? 0), 2),
            'retained' => round((float) ($data['retained'] ?? 0), 2),
            'deductions' => array_values(array_map(fn (array $row) => ['label' => trim((string) $row['label']), 'amount' => round((float) $row['amount'], 2)], $data['deductions'] ?? [])),
            'paid_out_on' => ($data['paid_out_on'] ?? null) ?: null,
            'notes' => trim((string) ($data['notes'] ?? '')) ?: null,
        ]);
        $tenant->setRelation('depositSettlement', $settlement);

        return $settlement;
    }

    /**
     * What is to do until the flat is let again. Empty while nobody is moving out.
     *
     * @return list<array{key: string, label: string, done: bool, hint: ?string}>
     */
    public static function checklist(RealEstateTenant $tenant): array
    {
        if ($tenant->move_out_on === null) {
            return [];
        }

        $handover = $tenant->handovers()->where('kind', 'move_out')->first();
        $settlement = $tenant->depositSettlement;
        $year = $tenant->move_out_on->year;
        $statement = RealEstateUtilityStatement::where('real_estate_id', $tenant->real_estate_id)->where('year', $year)->first();
        $next = self::nextTenant($tenant);
        $date = fn (?Carbon $value) => $value?->format('d.m.Y');
        $steps = [
            ['key' => 'handover', 'label' => __('Hand over the flat'), 'done' => $handover !== null, 'hint' => $handover ? $date($handover->handed_over_on) : __('planned for :date', ['date' => $date($tenant->move_out_on)])],
            ['key' => 'address', 'label' => __('Note the new address'), 'done' => (bool) $tenant->new_address, 'hint' => $tenant->new_address],
            ['key' => 'statement', 'label' => __('Send the utility statement :year', ['year' => $year]), 'done' => $statement?->sent_on !== null, 'hint' => $statement?->sent_on ? null : __('by :date', ['date' => '31.12.'.($year + 1)])],
        ];

        if ($tenant->deposit > 0) {
            $steps[] = ['key' => 'deposit', 'label' => __('Settle the deposit'), 'done' => $settlement?->paid_out_on !== null || ($settlement !== null && $settlement->payout() <= 0), 'hint' => $settlement ? null : __('usually within six months')];
        }

        if ($tenant->unit_id && $tenant->rentedUnit?->kind !== RealEstateUnit::OWN) {
            $steps[] = ['key' => 'next', 'label' => __('Find the next tenant'), 'done' => $next !== null, 'hint' => $next?->name];
        }

        return $steps;
    }

    public static function nextTenant(RealEstateTenant $tenant): ?RealEstateTenant
    {
        return $tenant->unit_id === null ? null : RealEstateTenant::where('unit_id', $tenant->unit_id)->whereKeyNot($tenant->id)->whereDate('move_in_on', '>', $tenant->move_in_on)->orderBy('move_in_on')->first();
    }

    /**
     * Everything that has happened with this tenant, newest first; what is still to come is marked.
     *
     * @return list<array{date: string, icon: string, title: string, note: ?string, future: bool}>
     */
    public static function timeline(RealEstateTenant $tenant): array
    {
        $euro = fn (float $value) => number_format($value, 2, ',', '.').' €';
        $kinds = RealEstateRentChange::kindLabels();
        $statuses = RealEstateRentChange::statusLabels();
        $start = $tenant->rentOn($tenant->move_in_on);
        $rows = [[$tenant->move_in_on, '🔑', __('Move-in'), __('Cold rent :cold, advance :advance', ['cold' => $euro($start['cold']), 'advance' => $euro($start['advance'])])]];

        if ($tenant->deposit_paid_on) {
            $rows[] = [$tenant->deposit_paid_on, '🏦', __('Deposit received'), $euro($tenant->deposit)];
        }

        foreach ($tenant->rentChanges as $change) {
            $rows[] = [$change->effective_on, '📈', $kinds[$change->kind] ?? $change->kind, trim(($change->changesColdRent() ? $euro($change->old_cold_rent).' → '.$euro($change->new_cold_rent) : __('Advance').' '.$euro($change->old_advance).' → '.$euro($change->new_advance)).($change->status === RealEstateRentChange::ACCEPTED ? '' : ' · '.$statuses[$change->status]))];
        }

        foreach ($tenant->handovers as $handover) {
            $rows[] = [$handover->handed_over_on, '📋', __('Handover protocol'), RealEstateHandover::kindLabels()[$handover->kind] ?? null];
        }

        foreach (RealEstateUtilityStatement::where('real_estate_id', $tenant->real_estate_id)->whereNotNull('sent_on')->get() as $statement) {
            if ($tenant->daysIn($statement->period_start, $statement->period_end) > 0) {
                $rows[] = [Carbon::parse((string) $statement->sent_on), '🧮', __('Utility statement :year sent', ['year' => $statement->year]), null];
            }
        }

        if ($tenant->notice_received_on) {
            $rows[] = [$tenant->notice_received_on, '✉️', RealEstateTenant::noticeByLabels()[$tenant->notice_by] ?? __('Notice'), $tenant->move_out_on ? __('until :date', ['date' => $tenant->move_out_on->format('d.m.Y')]) : null];
        }

        if ($tenant->move_out_on) {
            $rows[] = [$tenant->move_out_on, '🚚', __('Move-out'), null];
        }

        if ($settlement = $tenant->depositSettlement) {
            $rows[] = [$settlement->paid_out_on ?? $settlement->settled_on, '💶', $settlement->paid_out_on ? __('Deposit paid back') : __('Deposit settled'), $euro($settlement->payout())];
        }

        return array_values(collect($rows)
            ->map(fn (array $row) => ['date' => $row[0]->toDateString(), 'icon' => $row[1], 'title' => $row[2], 'note' => $row[3], 'future' => $row[0]->gt(today())])
            ->sortByDesc('date')->values()->all());
    }

    /**
     * Rent still open from this and the last year.
     */
    public static function arrears(RealEstateTenant $tenant): float
    {
        return round((float) collect([(int) now()->year - 1, (int) now()->year])->sum(fn (int $year) => collect(RentalAccounting::openMonths($tenant, $year))->sum('open')), 2);
    }
}
