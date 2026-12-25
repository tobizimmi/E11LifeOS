<?php

namespace App\Support\RealEstate;

use App\Models\RealEstate;
use App\Models\RealEstateInvoice;
use App\Models\RealEstateMaintenance;
use App\Models\RealEstateRepair;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/**
 * Repairs and regular maintenance. What they cost becomes an invoice of the property: it counts for
 * the tax, but not in the budget of purchase and renovation.
 */
class Upkeep
{
    /**
     * @return array<string, list<mixed>>
     */
    public static function repairRules(int $realEstateId, string $prefix = ''): array
    {
        return [
            $prefix.'title' => ['required', 'string', 'max:255'],
            $prefix.'description' => ['nullable', 'string', 'max:5000'],
            $prefix.'unit_id' => ['nullable', Rule::exists('real_estate_units', 'id')->where('real_estate_id', $realEstateId)],
            $prefix.'status' => ['required', Rule::in([RealEstateRepair::REPORTED, RealEstateRepair::ORDERED])],
            $prefix.'reported_on' => ['required', 'date', 'before_or_equal:today'],
            $prefix.'contractor' => ['nullable', 'string', 'max:255'],
        ];
    }

    /**
     * @return array<string, list<mixed>>
     */
    public static function maintenanceRules(int $realEstateId, string $prefix = ''): array
    {
        return [
            $prefix.'title' => ['required', 'string', 'max:255'],
            $prefix.'unit_id' => ['nullable', Rule::exists('real_estate_units', 'id')->where('real_estate_id', $realEstateId)],
            $prefix.'interval_months' => ['required', 'integer', 'min:1', 'max:240'],
            $prefix.'due_on' => ['required', 'date'],
            $prefix.'contractor' => ['nullable', 'string', 'max:255'],
            $prefix.'notes' => ['nullable', 'string', 'max:1000'],
        ];
    }

    /**
     * What is asked when something is finished; the amount can follow later as an invoice.
     *
     * @return array<string, list<mixed>>
     */
    public static function doneRules(string $prefix = ''): array
    {
        return [
            $prefix.'done_on' => ['required', 'date', 'before_or_equal:today'],
            $prefix.'contractor' => ['nullable', 'string', 'max:255'],
            $prefix.'amount' => ['nullable', 'numeric', 'min:0', 'max:10000000'],
            $prefix.'labor_amount' => ['nullable', 'numeric', 'min:0', 'lte:'.$prefix.'amount'],
            $prefix.'paid' => ['boolean'],
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public static function finishRepair(RealEstateRepair $repair, array $data, ?int $userId): void
    {
        DB::transaction(function () use ($repair, $data, $userId): void {
            $repair->contractor = ($data['contractor'] ?? null) ?: $repair->contractor;
            $invoice = $repair->invoice ? null : self::invoice($repair->real_estate_id, $repair->title, $repair->contractor, RealEstateInvoice::REPAIR, $data, $userId, unitId: $repair->unit_id);
            $repair->fill(['status' => RealEstateRepair::DONE, 'done_on' => $data['done_on']] + ($invoice ? ['invoice_id' => $invoice->id] : []))->save();
        });
    }

    /**
     * Done: the date goes into the history, the next one is due at the end of the month.
     *
     * @param  array<string, mixed>  $data
     */
    public static function finishMaintenance(RealEstateMaintenance $maintenance, array $data, ?int $userId): void
    {
        DB::transaction(function () use ($maintenance, $data, $userId): void {
            $done = Carbon::parse((string) $data['done_on']);
            $maintenance->contractor = ($data['contractor'] ?? null) ?: $maintenance->contractor;
            self::invoice($maintenance->real_estate_id, $maintenance->title, $maintenance->contractor, RealEstateInvoice::MAINTENANCE, $data, $userId, $maintenance->id);
            $dates = collect($maintenance->done_dates ?? [])->push($done->toDateString())->unique()->sortDesc()->take(50)->values()->all();
            $next = Carbon::parse($dates[0])->startOfMonth()->addMonths($maintenance->interval_months)->endOfMonth();
            $maintenance->fill(['done_dates' => $dates, 'due_on' => $next->toDateString()])->save();
        });
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private static function invoice(int $realEstateId, string $title, ?string $contractor, string $kind, array $data, ?int $userId, ?int $maintenanceId = null, ?int $unitId = null): ?RealEstateInvoice
    {
        if ((float) ($data['amount'] ?? 0) <= 0) {
            return null;
        }

        return RealEstateInvoice::create([
            'real_estate_id' => $realEstateId,
            'created_by' => $userId,
            'vendor' => $contractor ?: $title,
            'notes' => $title,
            'invoice_date' => $data['done_on'],
            'paid_on' => ($data['paid'] ?? true) ? $data['done_on'] : null,
            'amount' => round((float) $data['amount'], 2),
            'labor_amount' => round((float) ($data['labor_amount'] ?? 0), 2),
            'tax_treatment' => 'auto',
            'upkeep' => $kind,
            'unit_id' => $unitId,
            'work_done_on' => $data['done_on'],
            'maintenance_id' => $maintenanceId,
        ]);
    }

    /**
     * Usual checks that are not in the plan yet.
     *
     * @return list<array{title: string, interval_months: int}>
     */
    public static function suggestions(RealEstate $realEstate): array
    {
        $planned = $realEstate->maintenances->map(fn (RealEstateMaintenance $row) => mb_strtolower($row->title));

        return collect([
            [__('Boiler service'), 12], [__('Chimney sweep visit'), 12], [__('Check the smoke detectors'), 12],
            [__('Clean the gutters'), 12], [__('Check the roof'), 24], [__('Legionella test'), 36],
        ])->reject(fn (array $row) => $planned->contains(mb_strtolower($row[0])))->map(fn (array $row) => ['title' => $row[0], 'interval_months' => $row[1]])->values()->all();
    }
}
