<?php

namespace App\Http\Controllers\Api\V1;

use App\Models\Household;
use App\Models\Item;
use App\Support\ContractOverview;
use App\Support\Finance\SubscriptionMatcher;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Contract costs for the app: all contracts with their monthly cost, the sums and the upcoming
 * cancellation deadlines.
 */
class ContractController extends ApiController
{
    public function index(): JsonResponse
    {
        $household = $this->household();
        $overview = ContractOverview::for($this->user(), $household->id);
        $matching = SubscriptionMatcher::for($this->user(), $household->id);

        return $this->ok([
            // Regular debits without a contract, and contracts whose debit differs from the entered cost.
            'payments' => array_map(fn (array $payment): array => $this->payee($payment), $matching['unmatched']),
            'differences' => array_values(array_map(fn (array $match): array => ['id' => $match['contract']['item']->id, 'title' => $match['contract']['item']->title, 'monthly' => $match['contract']['monthly'], 'paid' => $match['payment']['monthly']], array_filter($matching['matched'], fn (array $match): bool => $match['difference'] !== null))),
            'monthly' => round($overview['monthly'], 2),
            'yearly' => round($overview['yearly'], 2),
            'by_category' => collect($overview['by_category'])->map(fn (float $amount, string $category) => ['category' => $category, 'monthly' => round($amount, 2)])->values()->all(),
            'contracts' => collect($overview['contracts'])->map(fn (array $contract) => [
                'id' => $contract['item']->id,
                'title' => $contract['item']->title,
                'provider' => $contract['provider'],
                'customer_number' => $contract['customer_number'],
                'category' => $contract['category'],
                'monthly' => round($contract['monthly'], 2),
                'cancel_by' => $contract['cancel_by'],
                'days_to_cancel' => $contract['cancel_by'] ? ContractOverview::daysUntil($contract['cancel_by']) : null,
                'ends_on' => $contract['ends_on'],
                'collection_id' => $contract['collection']->id,
            ])->values()->all(),
        ]);
    }

    /**
     * A new contract entered by hand, added to the household's contracts list.
     */
    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'title' => ['required', 'string', 'max:255'],
            'provider' => ['nullable', 'string', 'max:255'],
            'monthly' => ['nullable', 'numeric', 'min:0', 'max:1000000'],
            'payment' => ['nullable', 'string', 'max:255'],
        ]);

        $household = $this->household();
        $payment = ! empty($data['payment']) ? $this->payment($data['payment']) : null;
        $item = SubscriptionMatcher::create(
            $this->user(),
            $household->id,
            SubscriptionMatcher::contractCollection($this->user(), $household->id),
            trim($data['title']),
            trim((string) ($data['provider'] ?? '')) ?: null,
            ($data['monthly'] ?? null) !== null ? (float) $data['monthly'] : (($payment['frequency'] ?? null) !== null ? $payment['monthly'] : null),
            $payment['key'] ?? null,
        );

        return $this->ok(['id' => $item->id, 'title' => $item->title, 'collection_id' => $item->collection_id], 201);
    }

    /**
     * Every other debit of the last months, to link one that is not recognised as regular.
     */
    public function payees(): JsonResponse
    {
        return $this->ok(array_map(fn (array $payee): array => $this->payee($payee), SubscriptionMatcher::payees($this->user(), $this->household()->id)));
    }

    /**
     * A debit from the bank bookings: link it with a contract, or hide it because it is none.
     */
    public function handlePayment(Request $request): JsonResponse
    {
        $data = $request->validate(['key' => ['required', 'string', 'max:255'], 'contract' => ['nullable', 'integer']]);
        $user = $this->user();
        $payment = $this->payment($data['key']);

        if (! empty($data['contract'])) {
            SubscriptionMatcher::link($this->contract((int) $data['contract']), $payment['key']);
        } else {
            $user->update(['dismissed_subscriptions' => array_values(array_unique([...$user->dismissed_subscriptions ?? [], $payment['key']]))]);
        }

        return $this->index();
    }

    /**
     * Takes over the amount actually paid as the cost of the contract.
     */
    public function updateCost(int $item): JsonResponse
    {
        foreach (SubscriptionMatcher::for($this->user(), $this->household()->id)['matched'] as $match) {
            if ($match['contract']['item']->id === $item && $match['difference'] !== null) {
                SubscriptionMatcher::updateCost($match['contract']['item'], $match['payment']['monthly']);

                return $this->index();
            }
        }

        abort(404);
    }

    private function contract(int $id): Item
    {
        foreach (ContractOverview::for($this->user(), $this->household()->id)['contracts'] as $contract) {
            if ($contract['item']->id === $id) {
                return $contract['item'];
            }
        }

        abort(404);
    }

    /**
     * @return array<string, mixed>
     */
    private function payment(string $key): array
    {
        $household = $this->household();

        return collect(SubscriptionMatcher::for($this->user(), $household->id)['unmatched'])->firstWhere('key', $key)
            ?? collect(SubscriptionMatcher::payees($this->user(), $household->id, PHP_INT_MAX))->firstWhere('key', $key)
            ?? abort(404);
    }

    /**
     * @param  array<string, mixed>  $payment
     * @return array<string, mixed>
     */
    private function payee(array $payment): array
    {
        return ['key' => $payment['key'], 'name' => $payment['name'], 'frequency' => $payment['frequency'], 'amount' => $payment['amount'], 'monthly' => $payment['monthly']];
    }

    private function household(): Household
    {
        return $this->user()->currentHousehold() ?? abort(404, __('You are not a member of a household yet.'));
    }
}
