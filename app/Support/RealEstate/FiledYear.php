<?php

namespace App\Support\RealEstate;

use App\Models\RealEstate;
use App\Models\RealEstateTaxYear;

/**
 * Keeps the Anlage V of a year as it was handed in. Later changes (a missing invoice, a corrected
 * amount) then stand out, because the tax office still has the old figures.
 */
class FiledYear
{
    /** Smaller differences come from rounding. */
    private const TOLERANCE = 1;

    public static function keep(RealEstate $realEstate, int $year): void
    {
        $rental = RealEstateTax::forYear($realEstate, $year)['rental'];
        abort_if($rental === null || $year > (int) now()->year, 422);

        RealEstateTaxYear::updateOrCreate(['real_estate_id' => $realEstate->id, 'year' => $year], [
            'filed' => ['values' => AnnexV::values($realEstate, $year, $rental), 'result' => $rental['result']],
            'filed_on' => today(),
        ]);
        $realEstate->unsetRelation('taxYears');
    }

    public static function release(RealEstate $realEstate, int $year): void
    {
        RealEstateTaxYear::where('real_estate_id', $realEstate->id)->where('year', $year)->first()?->update(['filed' => null, 'filed_on' => null]);
        $realEstate->unsetRelation('taxYears');
    }

    /**
     * What has changed since; null when the year is not kept.
     *
     * @param  array<string, mixed>  $rental  the "rental" part of {@see RealEstateTax::forYear()}
     * @return array{filed_on: ?string, result: float, changes: list<array{key: string, label: string, line: string, filed: float, now: float}>}|null
     */
    public static function compare(RealEstate $realEstate, int $year, array $rental): ?array
    {
        $realEstate->loadMissing('taxYears');
        $kept = $realEstate->taxYears->firstWhere('year', $year);

        if ($kept?->filed === null) {
            return null;
        }

        $now = AnnexV::values($realEstate, $year, $rental);
        $changes = [];

        foreach (AnnexV::lines($year) as $key => $line) {
            $filed = (float) ($kept->filed['values'][$key] ?? 0);

            if (abs($now[$key] - $filed) >= self::TOLERANCE) {
                $changes[] = ['key' => $key, 'label' => $line['label'], 'line' => $line['line'], 'filed' => $filed, 'now' => $now[$key]];
            }
        }

        return ['filed_on' => $kept->filed_on?->toDateString(), 'result' => (float) $kept->filed['result'], 'changes' => $changes];
    }
}
