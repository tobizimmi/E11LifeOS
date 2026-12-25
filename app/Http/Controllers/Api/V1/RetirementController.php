<?php

namespace App\Http\Controllers\Api\V1;

use App\Support\Retirement\PensionDepot;
use App\Support\Retirement\PlanInputs;
use App\Support\Retirement\Projection;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * "Retirement & wealth" for the app: ways to save compared, the pension depot explained, and a let
 * flat against a fund.
 */
class RetirementController extends ApiController
{
    public function show(): JsonResponse
    {
        $in = PlanInputs::for($this->user());
        $in['age'] = max(0, (int) now()->year - $in['birth_year']);
        $compare = Projection::compare($in);
        $monthly = min(150, $in['monthly']);

        return $this->ok([
            'inputs' => array_diff_key($in, ['age' => true]),
            'age' => $in['age'],
            'compare' => $compare,
            'info' => trans('pension-depot', [], 'de'),
            'subsidies' => array_map(fn (int $amount): array => ['monthly' => $amount] + PensionDepot::subsidy($amount * 12, $in['children'], $compare['tax_rate']), [10, 30, 50, 100, 150]),
            'early' => $in['monthly'] >= 10 ? PensionDepot::earlyWithdrawal($monthly, 10, $in['children'], $compare['tax_rate'], $in['return'], $in['cost_depot']) : null,
            'cost_gap' => Projection::grow(0, $monthly, $in['return'] - 0.3, $compare['years']) - Projection::grow(0, $monthly, $in['return'] - PensionDepot::STANDARD_COST_CAP, $compare['years']),
            'property' => Projection::property(['years' => $in['hold'], 'tax_rate' => $compare['tax_rate'] * 100, 'building_share' => 80.0] + $in),
        ]);
    }

    public function update(Request $request): JsonResponse
    {
        $this->user()->update(['pension_plan' => $request->validate(PlanInputs::RULES)]);

        return $this->show();
    }

    public function reset(): JsonResponse
    {
        $this->user()->update(['pension_plan' => null]);

        return $this->show();
    }
}
