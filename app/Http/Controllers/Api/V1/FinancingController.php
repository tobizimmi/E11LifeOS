<?php

namespace App\Http\Controllers\Api\V1;

use App\Models\Financing;
use App\Models\Household;
use App\Models\Vehicle;
use App\Support\Finance\FinancingOverview;
use App\Support\Finance\NetWorth;
use App\Support\Finance\SubscriptionMatcher;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;

/**
 * Loans and leasing for the app: remaining debt, instalments, repayment plan, extra repayments and
 * the payments found in the bank bookings. Loans on properties are only shown here.
 */
class FinancingController extends ApiController
{
    public function index(): JsonResponse
    {
        $this->household();
        $overview = FinancingOverview::for($this->user());
        $day = fn (?Carbon $date): ?string => $date?->toDateString();

        return $this->ok([
            'debt' => $overview['debt'],
            'monthly' => $overview['monthly'],
            'leasing_monthly' => $overview['leasing_monthly'],
            'leasing_left' => $overview['leasing_left'],
            'interest_left' => $overview['interest_left'],
            'average_rate' => $overview['average_rate'],
            'debt_free_on' => $day($overview['debt_free_on']),
            'never_free' => $overview['never_free'],
            'points' => $overview['points'],
            'hints' => array_map(fn (array $hint): array => ['icon' => $hint['icon'], 'text' => $hint['text']], $overview['hints']),
            'loans' => $overview['loans']->map(fn (Financing $financing): array => $this->present($financing))->values()->all(),
            'leasing' => $overview['leasing']->map(fn (Financing $financing): array => $this->present($financing))->values()->all(),
            'closed' => $overview['closed']->map(fn (Financing $financing): array => ['id' => $financing->id, 'name' => $financing->name, 'icon' => $financing->icon(), 'closed_on' => $financing->closed_on?->toDateString()])->values()->all(),
            'property' => array_map(fn (array $row): array => ['label' => $row['label'], 'lender' => $row['lender'], 'kind' => $row['kind'], 'rate' => $row['rate'], 'monthly' => $row['monthly'], 'ends_on' => $day($row['ends_on']), 'debt' => $row['debt']], $overview['property']),
            'candidates' => array_map(fn (array $row): array => ['key' => $row['key'], 'name' => $row['name'], 'amount' => $row['amount'], 'match' => $row['match'] ? ['id' => $row['match']->id, 'name' => $row['match']->name] : null], FinancingOverview::candidates($this->user())),
            'kinds' => collect(Financing::kinds())->map(fn (array $kind, string $key): array => ['key' => $key, 'label' => $kind['label'], 'icon' => $kind['icon']])->values()->all(),
        ]);
    }

    /**
     * Vehicles and debits to choose from in the form.
     */
    public function options(): JsonResponse
    {
        $household = $this->household();

        return $this->ok([
            'vehicles' => Vehicle::query()->visibleTo($this->user(), $household->id)->orderBy('name')->get()->map(fn (Vehicle $vehicle): array => ['id' => $vehicle->id, 'name' => $vehicle->name])->values()->all(),
            'payees' => array_map(fn (array $payee): array => ['key' => $payee['key'], 'name' => $payee['name'], 'amount' => $payee['amount']], SubscriptionMatcher::payees($this->user(), $household->id)),
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $household = $this->household();

        return $this->save($request, new Financing(['user_id' => $this->user()->id, 'household_id' => $household->id]), 201);
    }

    public function update(Request $request, int $financing): JsonResponse
    {
        return $this->save($request, $this->find($financing));
    }

    public function destroy(int $financing): JsonResponse
    {
        $this->find($financing)->delete();
        NetWorth::snapshot($this->user());

        return $this->index();
    }

    /**
     * Marks the contract as finished or opens it again.
     */
    public function close(int $financing): JsonResponse
    {
        $model = $this->find($financing);
        $model->update(['closed_on' => $model->closed_on ? null : today()]);
        NetWorth::snapshot($this->user());

        return $this->index();
    }

    public function addExtra(Request $request, int $financing): JsonResponse
    {
        $data = $request->validate(['date' => ['required', 'date'], 'amount' => ['required', 'numeric', 'min:0.01', 'max:99999999']]);
        $model = $this->find($financing);
        abort_if($model->isLeasing(), 404);
        $model->update(['extra_payments' => collect($model->extra_payments ?? [])->push(['date' => Carbon::parse($data['date'])->toDateString(), 'amount' => (float) $data['amount']])->sortBy('date')->values()->all()]);

        return $this->index();
    }

    public function removeExtra(int $financing, int $index): JsonResponse
    {
        $model = $this->find($financing);
        $extras = $model->extra_payments ?? [];
        abort_unless(isset($extras[$index]), 404);
        unset($extras[$index]);
        $model->update(['extra_payments' => array_values($extras)]);

        return $this->index();
    }

    public function whatIf(Request $request, int $financing): JsonResponse
    {
        $data = $request->validate(['monthly' => ['nullable', 'numeric', 'min:0', 'max:9999999'], 'once' => ['nullable', 'numeric', 'min:0', 'max:99999999']]);
        $result = FinancingOverview::whatIf($this->find($financing), (float) ($data['monthly'] ?? 0), (float) ($data['once'] ?? 0));

        return $this->ok($result === null ? null : ['months' => $result['months'], 'interest' => $result['interest'], 'ends_on' => $result['ends_on']?->toDateString()]);
    }

    /**
     * A payment found in the bookings: connect it with a contract, or hide it ("not a loan").
     */
    public function payment(Request $request): JsonResponse
    {
        $data = $request->validate(['key' => ['required', 'string', 'max:255'], 'financing' => ['nullable', 'integer']]);
        $user = $this->user();
        $this->household();
        abort_unless(collect(FinancingOverview::candidates($user))->contains('key', $data['key']), 404);

        if (! empty($data['financing'])) {
            $this->find((int) $data['financing'])->update(['payment_key' => $data['key']]);
        } else {
            $user->update(['dismissed_subscriptions' => array_values(array_unique([...$user->dismissed_subscriptions ?? [], $data['key']]))]);
        }

        return $this->index();
    }

    private function save(Request $request, Financing $financing, int $status = 200): JsonResponse
    {
        $household = $this->household();
        $leasing = $request->input('kind') === Financing::LEASING;
        $data = $request->validate([
            'kind' => ['required', Rule::in(Financing::KINDS)],
            'name' => ['required', 'string', 'max:255'],
            'lender' => ['nullable', 'string', 'max:255'],
            'contract_number' => ['nullable', 'string', 'max:255'],
            'amount' => [$leasing ? 'nullable' : 'required', 'numeric', $leasing ? 'min:0' : 'min:0.01', 'max:99999999'],
            'down_payment' => ['nullable', 'numeric', 'min:0', $leasing ? 'max:99999999' : 'lt:amount'],
            'interest_rate' => ['nullable', 'numeric', 'between:0,40'],
            'monthly_rate' => ['required', 'numeric', 'min:0', 'max:9999999'],
            'final_payment' => ['nullable', 'numeric', 'min:0', 'max:99999999'],
            'starts_on' => ['required', 'date', 'after:1970-01-01', 'before:2100-01-01'],
            'term_months' => [$leasing ? 'required' : 'nullable', 'integer', 'between:1,600'],
            'balance' => ['nullable', 'numeric', 'min:0', 'max:99999999'],
            'balance_on' => ['nullable', 'required_with:balance', 'date', 'before_or_equal:today'],
            'km_per_year' => ['nullable', 'integer', 'between:0,200000'],
            'km_start' => ['nullable', 'integer', 'between:0,2000000'],
            'km_extra_cost' => ['nullable', 'numeric', 'between:0,10'],
            'vehicle_id' => ['nullable', Rule::in(Vehicle::query()->visibleTo($this->user(), $household->id)->pluck('id')->all())],
            'cancel_by' => ['nullable', 'date'],
            'remind_days' => ['required', 'integer', 'between:0,365'],
            'payment_key' => ['nullable', 'string', 'max:255'],
            'notes' => ['nullable', 'string', 'max:5000'],
        ], attributes: [
            'name' => __('Name'), 'amount' => __('Loan amount'), 'down_payment' => __('Down payment'), 'monthly_rate' => __('Instalment per month'),
            'starts_on' => __('First instalment'), 'term_months' => __('Term in months'), 'balance_on' => __('As of'), 'interest_rate' => __('Interest rate'),
        ]);

        // Fields that do not belong to the chosen kind keep no left-over values.
        foreach ($leasing ? ['interest_rate', 'balance', 'balance_on'] : ['km_per_year', 'km_start', 'km_extra_cost'] as $field) {
            $data[$field] = null;
        }

        if (! $financing->exists || array_key_exists('balance', $data)) {
            $data['balance_on'] = ($data['balance'] ?? null) === null ? null : $data['balance_on'];
        }

        foreach (['amount', 'down_payment', 'final_payment'] as $field) {
            if (! $financing->exists || array_key_exists($field, $data)) {
                $data[$field] ??= 0;
            }
        }

        $financing->fill($data)->save();
        NetWorth::snapshot($this->user());

        return $this->ok(['id' => $financing->id], $status);
    }

    /**
     * @return array<string, mixed>
     */
    private function present(Financing $financing): array
    {
        $leasing = $financing->isLeasing();

        return [
            'id' => $financing->id,
            'kind' => $financing->kind,
            'icon' => $financing->icon(),
            'name' => $financing->name,
            'lender' => $financing->lender,
            'contract_number' => $financing->contract_number,
            'amount' => $financing->amount,
            'down_payment' => $financing->down_payment,
            'interest_rate' => $financing->interest_rate,
            'effective_rate' => $leasing ? null : $financing->effectiveRate(),
            'monthly_rate' => $financing->monthly_rate,
            'final_payment' => $financing->final_payment,
            'starts_on' => $financing->starts_on->toDateString(),
            'term_months' => $financing->term_months,
            'balance' => $financing->balance,
            'balance_on' => $financing->balance_on?->toDateString(),
            'km_per_year' => $financing->km_per_year,
            'km_start' => $financing->km_start,
            'km_extra_cost' => $financing->km_extra_cost,
            'vehicle' => $financing->vehicle ? ['id' => $financing->vehicle->id, 'name' => $financing->vehicle->name] : null,
            'cancel_by' => $financing->cancel_by?->toDateString(),
            'remind_days' => $financing->remind_days,
            'payment_key' => $financing->payment_key,
            'notes' => $financing->notes,
            'left' => $leasing ? $financing->remainingPayments() : $financing->remainingDebt(),
            'progress' => $financing->progress(),
            'ends_on' => $financing->endsOn()?->toDateString(),
            'months_left' => $financing->monthsLeft(),
            'mileage' => $financing->mileage(),
            'extra_payments' => $financing->extra_payments ?? [],
            'years' => $leasing ? [] : $financing->schedule()->years(),
        ];
    }

    private function find(int $id): Financing
    {
        return Financing::where('user_id', $this->user()->id)->findOrFail($id);
    }

    private function household(): Household
    {
        return $this->user()->currentHousehold() ?? abort(404, __('You are not a member of a household yet.'));
    }
}
