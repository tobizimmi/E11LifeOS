<?php

namespace App\Http\Controllers\Api\V1;

use App\Support\Finance\SalaryPlan;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * "My net pay" for the app: goals from the salary and whether each month reached them.
 */
class SalaryPlanController extends ApiController
{
    public function show(): JsonResponse
    {
        $household = $this->user()->currentHousehold() ?? abort(403);

        return $this->ok(SalaryPlan::for($this->user(), $household->id) + ['templates' => SalaryPlan::templates(), 'extra' => SalaryPlan::extras($this->user()), 'categories' => SalaryPlan::categories()]);
    }

    public function update(Request $request): JsonResponse
    {
        $data = $request->validate(SalaryPlan::RULES + SalaryPlan::extraRules());

        if ($conflict = SalaryPlan::conflict($data)) {
            throw ValidationException::withMessages(['savings' => $conflict]);
        }

        // An app that does not know the own goals yet leaves them as they are.
        $this->user()->update(['salary_plan' => $data + ['extra' => SalaryPlan::extras($this->user())]]);

        return $this->show();
    }
}
