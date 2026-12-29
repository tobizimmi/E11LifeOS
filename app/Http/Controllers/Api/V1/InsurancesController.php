<?php

namespace App\Http\Controllers\Api\V1;

use App\Models\Household;
use App\Models\Item;
use App\Support\ContractOverview;
use App\Support\Finance\InsuranceCheck;
use App\Support\Finance\Insurances;
use App\Support\Finance\SubscriptionMatcher;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;

/**
 * The insurance folder for the app: policies with premium, cover, deadlines and documents.
 */
class InsurancesController extends ApiController
{
    public function index(): JsonResponse
    {
        $this->household();
        $folder = Insurances::for($this->user());

        return $this->ok([
            'monthly' => $folder['monthly'],
            'yearly' => $folder['yearly'],
            'rows' => array_map(fn (array $row): array => [
                'id' => $row['item_id'], 'title' => $row['title'], 'type' => $row['type'] ?? 'other', 'type_label' => $row['type_label'], 'icon' => $row['icon'], 'provider' => $row['provider'],
                'policy_number' => $row['policy_number'], 'monthly' => $row['monthly'], 'interval' => $row['interval'], 'premium' => $row['premium'], 'starts_on' => $row['starts_on'], 'renewal_on' => $row['renewal_on'],
                'notice_months' => $row['notice_months'], 'cancel_by' => $row['cancel_by'], 'days_left' => $row['days_left'], 'sum_insured' => $row['sum_insured'], 'deductible' => $row['deductible'],
                'insured' => $row['insured'], 'claims_phone' => $row['claims_phone'], 'contact' => $row['contact'], 'notes' => $row['notes'], 'cancelled_to' => $row['cancelled_to'],
                'documents' => $row['documents'], 'payment_key' => $row['payments'][0] ?? null,
                'attachments' => collect($row['attachments'])->map(fn ($attachment): array => ['id' => $attachment->id, 'name' => $attachment->original_name])->values()->all(),
            ], $folder['rows']),
            'gaps' => array_map(fn (array $gap): array => ['key' => $gap['key'], 'label' => $gap['label']], $folder['gaps']),
            'duplicates' => $folder['duplicates'],
            'types' => [
                ...collect(InsuranceCheck::types())->map(fn (array $type, string $key): array => ['key' => $key, 'label' => $type['label'], 'icon' => $type['icon']])->values()->all(),
                ['key' => 'other', 'label' => __('Other insurance'), 'icon' => '📄'],
            ],
            'intervals' => collect(Insurances::intervals())->map(fn (string $label, int $months): array => ['key' => $months, 'label' => $label])->values()->all(),
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        return $this->save($request, null);
    }

    public function update(Request $request, int $item): JsonResponse
    {
        return $this->save($request, $this->find($item));
    }

    /**
     * Notes the day an insurance was cancelled to; null: it goes on after all.
     */
    public function cancel(Request $request, int $item): JsonResponse
    {
        $data = $request->validate(['date' => ['present', 'nullable', 'date']], attributes: ['date' => __('Cancelled to')]);
        Insurances::cancelTo($this->find($item), $data['date'] !== null ? Carbon::parse($data['date']) : null);

        return $this->index();
    }

    private function save(Request $request, ?Item $item): JsonResponse
    {
        $household = $this->household();
        $types = InsuranceCheck::types();
        $data = $request->validate([
            'type' => ['required', Rule::in([...array_keys($types), 'other'])],
            'title' => ['nullable', 'string', 'max:255'],
            'provider' => ['nullable', 'string', 'max:255'],
            'policy_number' => ['nullable', 'string', 'max:255'],
            'premium' => ['nullable', 'numeric', 'min:0', 'max:999999'],
            'interval' => ['required', Rule::in(Insurances::INTERVALS)],
            'starts_on' => ['nullable', 'date'],
            'renewal_on' => ['nullable', 'date'],
            'notice_months' => ['nullable', 'integer', 'between:0,24'],
            'sum_insured' => ['nullable', 'numeric', 'min:0', 'max:9999999999'],
            'deductible' => ['nullable', 'numeric', 'min:0', 'max:9999999'],
            'insured' => ['nullable', 'string', 'max:255'],
            'claims_phone' => ['nullable', 'string', 'max:100'],
            'contact' => ['nullable', 'string', 'max:255'],
            'notes' => ['nullable', 'string', 'max:5000'],
            'payment_key' => ['nullable', 'string', 'max:255'],
        ], attributes: ['premium' => __('Premium'), 'sum_insured' => __('Sum insured'), 'deductible' => __('Deductible'), 'notice_months' => __('Notice period')]);
        // What the app left out of an existing insurance stays as it is.
        if ($item !== null) {
            $data += Insurances::details($item) + ['title' => $item->title];
        }

        $label = $types[$data['type']]['label'] ?? __('Insurance');

        foreach (['premium', 'sum_insured', 'deductible'] as $field) {
            $data[$field] = ($data[$field] ?? null) !== null ? (float) $data[$field] : null;
        }

        $saved = Insurances::save($this->user(), $household->id, $item, [
            'title' => trim((string) ($data['title'] ?? '')) ?: $label.(! empty($data['provider']) ? ' – '.$data['provider'] : ''),
            'interval' => (int) $data['interval'],
            'notice_months' => ($data['notice_months'] ?? null) !== null ? (int) $data['notice_months'] : null,
        ] + $data);

        return $this->ok(['id' => $saved->id], $item === null ? 201 : 200);
    }

    /**
     * Debits to choose from in the form.
     */
    public function payees(): JsonResponse
    {
        return $this->ok(array_map(fn (array $payee): array => ['key' => $payee['key'], 'name' => $payee['name'], 'amount' => $payee['amount']], SubscriptionMatcher::payees($this->user(), $this->household()->id)));
    }

    private function find(int $id): Item
    {
        foreach (ContractOverview::for($this->user(), $this->household()->id)['contracts'] as $contract) {
            if ($contract['item']->id === $id) {
                return $contract['item'];
            }
        }

        abort(404);
    }

    private function household(): Household
    {
        return $this->user()->currentHousehold() ?? abort(404, __('You are not a member of a household yet.'));
    }
}
