<?php

namespace App\Support\RealEstate;

/**
 * Who bears the CO₂ costs of the heating (CO2KostAufG): ten steps by kg CO₂ per m² and year for
 * residential buildings (annex to §§ 5–7), half each for others (§ 8).
 */
class Co2Split
{
    /** Below this many kg/m² the landlord bears the percentage; from 52 on it is 95 %. */
    private const STEPS = [12 => 0, 17 => 10, 22 => 20, 27 => 30, 32 => 40, 37 => 50, 42 => 60, 47 => 70, 52 => 80];

    private const LAST_STEP = 95;

    /** Public-law rules stand in the way of better insulation or a better heating (§ 9). */
    public const RESTRICTIONS = ['none', 'one', 'both'];

    /**
     * @param  array{costs: float, emissions: float, residential?: bool, restriction?: string}  $input
     * @return array{costs: float, emissions: float, specific: ?float, step: ?int, landlord_percent: float, landlord: float, tenants: float, restriction: string, residential: bool}|null
     */
    public static function calculate(array $input, float $area, int $days): ?array
    {
        $costs = (float) $input['costs'];
        $emissions = (float) $input['emissions'];
        $residential = (bool) ($input['residential'] ?? true);
        $restriction = (string) ($input['restriction'] ?? 'none');

        if ($costs <= 0 || ($residential && ($emissions <= 0 || $area <= 0))) {
            return null;
        }

        $specific = $area > 0 ? round($emissions / $area, 1) : null;
        [$step, $percent] = $residential ? self::step((float) $specific, $days) : [null, 50];
        $percent = match ($restriction) {
            'one' => $percent / 2,
            'both' => 0,
            default => $percent,
        };
        $landlord = round($costs * $percent / 100, 2);

        return [
            'costs' => round($costs, 2), 'emissions' => round($emissions, 1), 'specific' => $specific, 'step' => $step,
            'landlord_percent' => (float) $percent, 'landlord' => $landlord, 'tenants' => round($costs - $landlord, 2),
            'restriction' => $restriction, 'residential' => $residential,
        ];
    }

    /**
     * For a period of less than a year the steps shrink with it (§ 5 Abs. 1 Satz 4).
     *
     * @return array{0: int, 1: int}
     */
    private static function step(float $specific, int $days): array
    {
        $factor = $days < 365 ? $days / 365 : 1;
        $step = 1;

        foreach (self::STEPS as $limit => $percent) {
            if ($specific < $limit * $factor) {
                return [$step, $percent];
            }

            $step++;
        }

        return [$step, self::LAST_STEP];
    }
}
