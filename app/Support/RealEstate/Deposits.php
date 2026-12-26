<?php

namespace App\Support\RealEstate;

use App\Models\RealEstateTenant;
use App\Models\User;

/**
 * The deposits of all tenants: agreed, received, where they lie and what was paid back.
 */
class Deposits
{
    /**
     * @return array{rows: list<array{tenant_id: int, estate_id: int, estate: string, tenant: string, unit: ?string, agreed: float, received_on: ?string, account: ?string, moved_out_on: ?string, paid_back: ?float, paid_back_on: ?string, status: string}>, held: float, open: float}
     */
    public static function all(User $user, int $householdId): array
    {
        $rows = [];
        $estates = RealEstateLink::properties($user, $householdId)->load(['tenants.depositSettlement']);

        foreach ($estates as $realEstate) {
            foreach ($realEstate->tenants->filter(fn (RealEstateTenant $tenant): bool => $tenant->deposit > 0) as $tenant) {
                $settlement = $tenant->depositSettlement;
                $settled = $settlement !== null && ($settlement->paid_out_on !== null || $settlement->payout() <= 0);
                $rows[] = [
                    'tenant_id' => $tenant->id, 'estate_id' => $realEstate->id, 'estate' => $realEstate->name, 'tenant' => $tenant->name, 'unit' => $tenant->unit, 'agreed' => $tenant->deposit,
                    'received_on' => $tenant->deposit_paid_on?->toDateString(), 'account' => $tenant->deposit_account, 'moved_out_on' => $tenant->move_out_on?->lt(today()) ? $tenant->move_out_on->toDateString() : null,
                    'paid_back' => $settlement ? max(0, $settlement->payout()) : null, 'paid_back_on' => $settlement?->paid_out_on?->toDateString(),
                    'status' => match (true) {
                        $settled => 'settled',
                        $tenant->deposit_paid_on === null => 'missing',
                        (bool) $tenant->move_out_on?->lt(today()) => 'settle',
                        default => 'held',
                    },
                ];
            }
        }

        // What needs doing first, what is over last.
        $order = ['settle' => 0, 'missing' => 1, 'held' => 2, 'settled' => 3];
        usort($rows, fn (array $a, array $b): int => [$order[$a['status']], $a['estate'], $a['tenant']] <=> [$order[$b['status']], $b['estate'], $b['tenant']]);
        $sum = fn (array $states): float => round((float) array_sum(array_map(fn (array $row): float => in_array($row['status'], $states, true) ? $row['agreed'] : 0.0, $rows)), 2);

        return ['rows' => $rows, 'held' => $sum(['held', 'settle']), 'open' => $sum(['missing'])];
    }

    /**
     * @return array<string, string>
     */
    public static function statusLabels(): array
    {
        return ['settle' => __('To be settled'), 'missing' => __('Not received yet'), 'held' => __('With you'), 'settled' => __('Accounted for')];
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    public static function rules(string $prefix = ''): array
    {
        return [$prefix.'deposit_paid_on' => ['nullable', 'date', 'before_or_equal:today'], $prefix.'deposit_account' => ['nullable', 'string', 'max:120']];
    }

    /**
     * @param  array{deposit_paid_on?: ?string, deposit_account?: ?string}  $data
     */
    public static function save(User $user, int $householdId, int $tenantId, array $data): void
    {
        $tenant = RealEstateTenant::whereIn('real_estate_id', RealEstateLink::properties($user, $householdId)->pluck('id'))->findOrFail($tenantId);
        $tenant->update(['deposit_paid_on' => ($data['deposit_paid_on'] ?? null) ?: null, 'deposit_account' => trim((string) ($data['deposit_account'] ?? '')) ?: null]);
    }
}
