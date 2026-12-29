<?php

namespace App\Http\Controllers\Api\V1;

use App\Models\NetWorthItem;
use App\Models\SavingsGoal;
use App\Support\Finance\NetWorth;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Assets and debts entered by hand and the savings goals on the net worth page.
 */
class WealthItemsController extends ApiController
{
    public function storeItem(Request $request): JsonResponse
    {
        $user = $this->user();
        $item = NetWorthItem::create($this->item($request) + ['user_id' => $user->id, 'position' => (int) NetWorthItem::where('user_id', $user->id)->max('position') + 1]);
        NetWorth::snapshot($user);

        return $this->ok(['id' => $item->id], 201);
    }

    public function updateItem(Request $request, int $item): JsonResponse
    {
        NetWorthItem::where('user_id', $this->user()->id)->findOrFail($item)->update($this->item($request));
        NetWorth::snapshot($this->user());

        return $this->ok();
    }

    public function destroyItem(int $item): JsonResponse
    {
        NetWorthItem::where('user_id', $this->user()->id)->findOrFail($item)->delete();
        NetWorth::snapshot($this->user());

        return $this->ok();
    }

    public function storeGoal(Request $request): JsonResponse
    {
        $user = $this->user();
        $goal = SavingsGoal::create($this->goal($request) + ['user_id' => $user->id, 'position' => (int) SavingsGoal::where('user_id', $user->id)->max('position') + 1]);

        return $this->ok(['id' => $goal->id], 201);
    }

    public function updateGoal(Request $request, int $goal): JsonResponse
    {
        SavingsGoal::where('user_id', $this->user()->id)->findOrFail($goal)->update($this->onlySent($request, $this->goal($request)));

        return $this->ok();
    }

    public function destroyGoal(int $goal): JsonResponse
    {
        return $this->deleted(SavingsGoal::where('user_id', $this->user()->id)->findOrFail($goal));
    }

    /**
     * @return array<string, mixed>
     */
    private function item(Request $request): array
    {
        return $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'kind' => ['required', Rule::in([NetWorthItem::ASSET, NetWorthItem::LIABILITY])],
            'value' => ['required', 'numeric', 'min:0', 'max:999999999'],
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function goal(Request $request): array
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'icon' => ['nullable', 'string', 'max:16'],
            'target_amount' => ['required', 'numeric', 'min:1', 'max:999999999'],
            'target_date' => ['nullable', 'date'],
            'bank_account_id' => ['nullable', Rule::exists('bank_accounts', 'id')->where('user_id', $this->user()->id)],
            'saved_amount' => ['nullable', 'numeric', 'min:0', 'max:999999999'],
        ], attributes: ['name' => __('Name'), 'target_amount' => __('Target amount')]);

        return [
            'name' => trim($data['name']),
            'icon' => trim((string) ($data['icon'] ?? '')) ?: '🎯',
            'target_amount' => $data['target_amount'],
            'target_date' => $data['target_date'] ?? null,
            'bank_account_id' => $data['bank_account_id'] ?? null,
            'saved_amount' => $data['saved_amount'] ?? 0,
        ];
    }
}
