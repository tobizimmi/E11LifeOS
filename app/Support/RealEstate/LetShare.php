<?php

namespace App\Support\RealEstate;

use App\Models\RealEstate;
use App\Models\RealEstateInvoice;
use App\Models\RealEstateUnit;
use App\Models\RealEstateUnitUse;

/**
 * Which part of the costs of a year belongs to letting and which to the owner's own home. As soon as
 * the use of a flat is entered for the year the area of the flats decides, otherwise the share
 * entered at the property.
 */
class LetShare
{
    private function __construct(public readonly float $let, public readonly float $own, private readonly RealEstate $realEstate, private readonly int $year) {}

    public static function for(RealEstate $realEstate, int $year): self
    {
        $let = $realEstate->rentalShare() / 100;
        $realEstate->loadMissing('units.uses');
        $units = $realEstate->units->reject(fn (RealEstateUnit $unit) => $unit->kind === RealEstateUnit::PARKING);

        if ($units->isEmpty() || ! $units->contains(fn (RealEstateUnit $unit) => $unit->useIn($year) !== null)) {
            return new self($let, 1 - $let, $realEstate, $year);
        }

        // Without all areas every flat counts the same.
        $byArea = $units->every(fn (RealEstateUnit $unit) => $unit->area > 0);
        $total = $byArea ? (float) $units->sum('area') : (float) $units->count();
        $sum = fn (\Closure $share): float => $units->sum(fn (RealEstateUnit $unit) => ($byArea ? $unit->area : 1) * $share($unit)) / $total;

        return new self($sum(fn (RealEstateUnit $unit) => self::ofUnit($unit, $year)), $sum(fn (RealEstateUnit $unit) => self::ownOfUnit($unit, $year)), $realEstate, $year);
    }

    /**
     * An invoice for one flat follows its use, everything else the whole property.
     */
    public function ofInvoice(RealEstateInvoice $invoice): float
    {
        $unit = $this->unit($invoice);

        return $unit ? self::ofUnit($unit, $this->year) : $this->let;
    }

    public function ownOfInvoice(RealEstateInvoice $invoice): float
    {
        $unit = $this->unit($invoice);

        return $unit ? self::ownOfUnit($unit, $this->year) : $this->own;
    }

    private function unit(RealEstateInvoice $invoice): ?RealEstateUnit
    {
        return $invoice->unit_id && $this->realEstate->isLet() ? $this->realEstate->units->firstWhere('id', $invoice->unit_id) : null;
    }

    public static function ofUnit(RealEstateUnit $unit, int $year): float
    {
        return $unit->useIn($year)?->letShare() ?? ($unit->kind === RealEstateUnit::OWN ? 0.0 : 1.0);
    }

    private static function ownOfUnit(RealEstateUnit $unit, int $year): float
    {
        $use = $unit->useIn($year);

        return match (true) {
            $use === null => $unit->kind === RealEstateUnit::OWN ? 1.0 : 0.0,
            $use->kind === RealEstateUnitUse::OWN => 1 - $use->letShare(),
            default => 0.0,
        };
    }
}
