<?php

namespace App\Support\Retirement;

use App\Models\RealEstate;
use App\Models\User;
use App\Support\Finance\RetirementPlan;

/**
 * The member's figures for "Retirement & wealth", for the web page and the mobile app.
 */
class PlanInputs
{
    public const RULES = [
        'birth_year' => ['required', 'integer', 'between:1940,2020'], 'retire' => ['required', 'integer', 'between:50,75'], 'until' => ['required', 'integer', 'between:80,105'],
        'monthly' => ['required', 'numeric', 'between:0,20000'], 'start' => ['required', 'numeric', 'between:0,10000000'], 'gross' => ['required', 'numeric', 'between:0,2000000'],
        'joint' => ['boolean'], 'children' => ['required', 'integer', 'between:0,12'], 'child_years' => ['required', 'integer', 'between:0,30'],
        'return' => ['required', 'numeric', 'between:0,15'], 'interest' => ['required', 'numeric', 'between:0,10'], 'inflation' => ['required', 'numeric', 'between:0,10'],
        'cost_depot' => ['required', 'numeric', 'between:0,5'], 'cost_fund' => ['required', 'numeric', 'between:0,5'], 'cost_basic' => ['required', 'numeric', 'between:0,5'],
        'rate_old' => ['required', 'numeric', 'between:0,45'],
        'price' => ['required', 'numeric', 'between:1000,20000000'], 'side_costs' => ['required', 'numeric', 'between:0,20'], 'equity' => ['required', 'numeric', 'between:0,20000000'],
        'loan_rate' => ['required', 'numeric', 'between:0,15'], 'repayment' => ['required', 'numeric', 'between:0,20'], 'rent' => ['required', 'numeric', 'between:0,100000'],
        'costs' => ['required', 'numeric', 'between:0,100000'], 'growth' => ['required', 'numeric', 'between:-5,10'], 'rent_growth' => ['required', 'numeric', 'between:-5,10'], 'hold' => ['required', 'integer', 'between:1,40'],
    ];

    /**
     * What the member saved, completed by sensible starting values from the app.
     *
     * @return array<string, int|float|bool>
     */
    public static function for(User $user): array
    {
        $old = RetirementPlan::inputs($user);
        $flat = RealEstate::query()->visibleTo($user, (int) $user->currentHousehold()?->id)->where('usage', RealEstate::RENTAL)->latest('id')->first();
        $price = (float) ($flat->purchase_price ?? 250000);

        $defaults = [
            'birth_year' => $old['birth_year'], 'retire' => $old['retirement_age'], 'until' => 90, 'monthly' => 150.0, 'start' => 0.0, 'gross' => 50000.0,
            'joint' => false, 'children' => (int) $user->tax_children, 'child_years' => 15, 'return' => 6.0, 'interest' => 2.0, 'inflation' => 2.0,
            'cost_depot' => 0.5, 'cost_fund' => 0.2, 'cost_basic' => 0.8, 'rate_old' => 20.0,
            'price' => $price, 'side_costs' => 10.0, 'equity' => round($price * 0.2, -3), 'loan_rate' => 3.8, 'repayment' => 2.0,
            'rent' => (float) ($flat->monthly_rent ?? 0) ?: round($price * 0.04 / 12, -1), 'costs' => (float) ($flat->monthly_costs ?? 0) ?: 120.0, 'growth' => 2.0, 'rent_growth' => 1.5, 'hold' => 20,
        ];

        foreach (array_intersect_key($user->pension_plan ?? [], $defaults) as $key => $value) {
            $defaults[$key] = is_bool($defaults[$key]) ? (bool) $value : (is_int($defaults[$key]) ? (int) $value : (float) $value);
        }

        return $defaults;
    }
}
