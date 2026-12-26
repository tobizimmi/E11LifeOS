<?php

namespace App\Support\RealEstate;

use App\Models\RealEstate;
use App\Models\RealEstateLoan;
use App\Models\User;
use App\Support\Finance\NetWorth;
use App\Support\PdfTheme;

/**
 * All properties, loans and rents on a few pages for a talk with the bank, on request with the
 * member's assets and debts.
 */
class EstateBankFolder
{
    /**
     * @return array{rows: list<array<string, mixed>>, total: array<string, float>, loans: list<array<string, mixed>>, rents: list<array<string, mixed>>, worth: ?array<string, mixed>}
     */
    public static function data(User $user, int $householdId, bool $names = false, bool $worth = false): array
    {
        $rows = $loans = $rents = [];
        $estates = RealEstateLink::properties($user, $householdId)->load(['loans', 'costs', 'units', 'valuations', 'invoices', 'budgetItems.invoices', 'subsidies']);

        // Only what is owned counts, not what is being looked at.
        foreach ($estates->reject(fn (RealEstate $realEstate): bool => in_array($realEstate->status, ['search', 'planning'], true) || TaxCase::of($realEstate)->isSold()) as $realEstate) {
            $start = EstateOutlook::starting($realEstate);
            $debt = (float) $realEstate->loans->sum(fn (RealEstateLoan $loan): float => $loan->balance());
            $instalments = RealEstatePlan::summary($realEstate)['monthly']['loan'];
            $rows[] = [
                'id' => $realEstate->id, 'name' => $realEstate->name, 'address' => $realEstate->address(), 'usage' => RealEstate::usageLabels()[$realEstate->usage], 'bought_on' => $realEstate->purchase_date?->toDateString(), 'construction_year' => $realEstate->construction_year,
                'area' => (float) $realEstate->living_area, 'price' => (float) $realEstate->purchase_price, 'value' => round($start['value'], 2), 'estimated' => $start['value_source'] === 'valuation',
                'debt' => round($debt, 2), 'loan_to_value' => $start['value'] > 0 ? round($debt / $start['value'] * 100, 1) : null,
                'rent' => round($start['rent'], 2), 'costs' => round($start['costs'], 2), 'instalments' => round($instalments, 2), 'left' => round($start['rent'] - $start['costs'] - $instalments, 2),
            ];

            foreach ($realEstate->loans as $loan) {
                $loans[] = [
                    'estate' => $realEstate->name, 'lender' => $loan->lender ?: RealEstateLoan::kindLabels()[$loan->kind] ?? '–', 'amount' => (float) $loan->amount, 'balance' => round($loan->balance(), 2),
                    'rate' => (float) $loan->interest_rate, 'fixed_until' => $loan->fixedUntil()?->toDateString(), 'instalment' => round($loan->plan()->instalmentOn(today()), 2), 'ends_on' => $loan->startsOn() ? $loan->plan()->endsOn()?->toDateString() : null,
                ];
            }

            foreach (Units::overview($realEstate)['units'] as $row) {
                if ($row['status'] === 'own') {
                    continue;
                }

                $rents[] = [
                    'estate' => $realEstate->name, 'unit' => $row['unit']->name, 'tenant' => $names ? $row['tenant']?->name : null, 'let' => $row['tenant'] !== null,
                    'area' => $row['unit']->area ?: $row['tenant']?->area, 'rent' => round($row['rent'], 2), 'per_area' => $row['per_area'], 'since' => $row['tenant']?->move_in_on->toDateString(),
                ];
            }
        }

        $total = collect(['price', 'value', 'debt', 'rent', 'costs', 'instalments', 'left'])->mapWithKeys(fn (string $key): array => [$key => round((float) array_sum(array_column($rows, $key)), 2)])->all();

        return ['rows' => $rows, 'total' => $total, 'loans' => $loans, 'rents' => $rents, 'worth' => $worth ? self::worth($user, $total) : null];
    }

    /**
     * Assets and debts with only the properties listed here, not those still being planned.
     *
     * @param  array<string, float>  $total
     * @return array{groups: list<array{label: string, liability: bool, total: float}>, net: float}
     */
    private static function worth(User $user, array $total): array
    {
        $groups = array_values(array_filter(array_map(fn (array $group): array => [
            'label' => $group['label'], 'liability' => $group['liability'],
            'total' => match ($group['key']) {
                'real_estate' => $total['value'],
                'loans' => $total['debt'],
                default => $group['total'],
            },
        ], NetWorth::for($user)['groups']), fn (array $group): bool => abs($group['total']) >= 0.005));

        return ['groups' => $groups, 'net' => round(array_sum(array_map(fn (array $group): float => $group['liability'] ? -$group['total'] : $group['total'], $groups)), 2)];
    }

    public static function pdf(User $user, int $householdId, bool $names, bool $worth): string
    {
        return PdfTheme::render(view('real-estate.pdf.bank-folder', ['data' => self::data($user, $householdId, $names, $worth), 'user' => $user, 'names' => $names])->render(), $householdId, footer: false, pageNumbers: true);
    }

    /**
     * What a bank usually wants to see besides.
     *
     * @return list<string>
     */
    public static function checklist(): array
    {
        return [
            __('Identity card or passport'),
            __('Last three payslips and the wage tax certificate'),
            __('Last two tax assessments and tax returns'),
            __('Account statements that show your own money'),
            __('Lease contracts and the rents received'),
            __('Loan contracts and the last yearly statements'),
            __('For the new property: exposé, land register extract, floor plans, area calculation, energy certificate, pictures and quotes for the work'),
        ];
    }
}
