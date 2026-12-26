<?php

namespace App\Support\RealEstate;

use App\Models\ExternalLink;
use App\Models\RealEstate;
use App\Models\RealEstateBudgetItem;
use App\Models\RealEstateInvoice;
use App\Models\RealEstateRentChange;
use App\Models\RealEstateRepair;
use App\Models\RealEstateSnooze;
use App\Models\RealEstateTenant;
use App\Models\RealEstateTimeEntry;
use App\Models\User;
use Illuminate\Support\Carbon;

/**
 * "What is to do?": collects everything a member should look at for their properties, each with the way
 * to the next step. Nothing is stored except what was put off.
 */
class EstateTasks
{
    /** Days within which something with a date shows up. */
    private const SOON = 30;

    /** After this many years without a change the rent is worth a look. */
    private const RENT_UNCHANGED_YEARS = 3;

    /**
     * @return array{now: list<array<string, mixed>>, soon: list<array<string, mixed>>, snoozed: list<array<string, mixed>>}
     */
    public static function for(User $user, int $householdId, ?int $realEstateId = null): array
    {
        $estates = RealEstateLink::properties($user, $householdId)->when($realEstateId, fn ($all) => $all->where('id', $realEstateId));
        $snoozes = RealEstateSnooze::where('user_id', $user->id)->where('until', '>', today()->toDateString())->get()->keyBy(fn (RealEstateSnooze $snooze): string => $snooze->real_estate_id.':'.$snooze->key);
        $result = ['now' => [], 'soon' => [], 'snoozed' => []];

        foreach ($estates as $realEstate) {
            foreach (self::of($realEstate) as $task) {
                $snooze = $snoozes->get($realEstate->id.':'.$task['key']);
                $task += ['estate_id' => $realEstate->id, 'estate' => $realEstate->name, 'until' => $snooze?->until->toDateString()];
                // Put off while there was time, urgent by now: it comes back.
                $hidden = $snooze && ($snooze->urgent || ! $task['urgent']);
                $result[$hidden ? 'snoozed' : ($task['urgent'] ? 'now' : 'soon')][] = $task;
            }
        }

        foreach ($result as $key => $tasks) {
            usort($tasks, fn (array $a, array $b): int => ($a['date'] ?? '9999') <=> ($b['date'] ?? '9999'));
            $result[$key] = $tasks;
        }

        return $result;
    }

    /**
     * Puts a task off; 0 days brings it back.
     */
    public static function snooze(User $user, RealEstate $realEstate, string $key, int $days): void
    {
        if ($days <= 0) {
            RealEstateSnooze::where('user_id', $user->id)->where('real_estate_id', $realEstate->id)->where('key', $key)->delete();

            return;
        }

        $task = collect(self::of($realEstate))->firstWhere('key', $key) ?? abort(404);
        RealEstateSnooze::updateOrCreate(['user_id' => $user->id, 'real_estate_id' => $realEstate->id, 'key' => $key], ['urgent' => $task['urgent'], 'until' => today()->addDays(min(90, $days))]);
    }

    /**
     * @return list<array{key: string, icon: string, title: string, text: string, urgent: bool, date: ?string, url: string, action: string, screen: string, tenant_id: ?int}>
     */
    public static function of(RealEstate $realEstate): array
    {
        $realEstate->loadMissing(['invoices', 'subsidies', 'maintenances', 'repairs', 'loans', 'tenants.rentChanges', 'tenants.payments', 'tenants.depositSettlement', 'utilityStatements', 'budgetItems.invoices', 'assets', 'taxYears', 'costs']);

        $tasks = [
            ...self::money($realEstate), ...self::upkeep($realEstate), ...self::tenants($realEstate),
            ...self::statements($realEstate), ...self::loans($realEstate), ...self::tax($realEstate),
        ];

        // After the sale only what is left to finish: bills, arrears, old deposits, the last statement and the tax.
        return TaxCase::of($realEstate)->isSold()
            ? array_values(array_filter($tasks, fn (array $task): bool => preg_match('/^(invoice-|receipts$|hours$|arrears-|deposit-\d|utilities-|filed-)/', $task['key']) === 1))
            : $tasks;
    }

    // ── Invoices, subsidies, receipts ────────────────────────────────────

    /**
     * @return list<array<string, mixed>>
     */
    private static function money(RealEstate $realEstate): array
    {
        $tasks = [];

        foreach ($realEstate->invoices->filter(fn (RealEstateInvoice $invoice): bool => ! $invoice->isPaid() && $invoice->due_on !== null && $invoice->due_on->lte(today()->addDays(14))) as $invoice) {
            $tasks[] = self::task($realEstate, 'invoice-'.$invoice->id, '🧾', __('Pay :vendor', ['vendor' => $invoice->vendor]),
                self::euro($invoice->amount).' · '.($invoice->isOverdue() ? __('due since :date', ['date' => self::day($invoice->due_on)]) : __('due on :date', ['date' => self::day($invoice->due_on)])),
                $invoice->due_on->lte(today()->addDays(3)), $invoice->due_on, ['tab' => 'invoices'], __('To the invoice'), 'estate');
        }

        foreach ($realEstate->subsidies->whereIn('status', ['idea', 'applied'])->filter(fn ($subsidy): bool => $subsidy->deadline_on !== null && $subsidy->deadline_on->gte(today()->subDays(7)) && $subsidy->deadline_on->lte(today()->addDays(self::SOON))) as $subsidy) {
            $tasks[] = self::task($realEstate, 'subsidy-'.$subsidy->id, '🎁', __('Deadline :program', ['program' => $subsidy->title]), __('until :date', ['date' => self::day($subsidy->deadline_on)]),
                $subsidy->deadline_on->lte(today()->addDays(7)), $subsidy->deadline_on, ['tab' => 'subsidies'], __('To the subsidy'), 'finance');
        }

        $without = $realEstate->invoices->filter(fn (RealEstateInvoice $invoice): bool => $invoice->helper_id === null && $invoice->receipt_path === null && $invoice->amount > 0 && $invoice->invoice_date->gte(today()->subYear()));
        $linked = $without->isEmpty() ? [] : ExternalLink::where('linkable_type', 'real_estate_invoice')->whereIn('linkable_id', $without->pluck('id'))->pluck('linkable_id')->all();
        $count = $without->whereNotIn('id', $linked)->count();

        if ($count > 0) {
            $tasks[] = self::task($realEstate, 'receipts', '📎', trans_choice(':count invoice without a receipt|:count invoices without a receipt', $count), __('The tax office may ask for them. Photograph them while they are at hand.'), false, null, ['tab' => 'documents', 'show' => 'missing'], __('Add receipts'), 'receipts');
        }

        $pending = $realEstate->timeEntries()->where('status', RealEstateTimeEntry::PENDING)->count();

        if ($pending > 0) {
            $tasks[] = self::task($realEstate, 'hours', '⏱', trans_choice('Check :count helper entry|Check :count helper entries', $pending), __('Helpers are waiting for your approval.'), false, null, ['tab' => 'time'], __('Check hours'), 'time');
        }

        return $tasks;
    }

    // ── Repairs and maintenance ──────────────────────────────────────────

    /**
     * @return list<array<string, mixed>>
     */
    private static function upkeep(RealEstate $realEstate): array
    {
        $tasks = [];

        foreach (BuildingParts::overview($realEstate)['parts'] as $part) {
            if ($part['due']) {
                $tasks[] = self::task($realEstate, 'part-'.$part['id'], '🏗', __(':part: look at the condition', ['part' => $part['name']]), $part['left'] < 0 ? __('From :built, was expected to last until :due.', ['built' => $part['built_year'], 'due' => $part['due_year']]) : __('From :built, lasts until about :due.', ['built' => $part['built_year'], 'due' => $part['due_year']]), false, null, ['tab' => 'costs', 'section' => 'maintenance'], __('To the building parts'), 'costs');
            }
        }

        foreach ($realEstate->repairs->where('status', RealEstateRepair::REPORTED) as $repair) {
            $tasks[] = self::task($realEstate, 'repair-'.$repair->id, '🛠', $repair->title, __('Reported on :date, nobody ordered yet.', ['date' => self::day(Carbon::parse($repair->reported_on))]), true, Carbon::parse($repair->reported_on), ['tab' => 'costs', 'section' => 'repairs'], __('To the repair'), 'costs');
        }

        foreach ($realEstate->maintenances->filter(fn ($maintenance): bool => $maintenance->due_on->lte(today()->addDays(self::SOON))) as $maintenance) {
            $late = $maintenance->due_on->lt(today());
            $tasks[] = self::task($realEstate, 'maintenance-'.$maintenance->id, '🔧', $maintenance->title, $late ? __('due since :date', ['date' => self::day($maintenance->due_on)]) : __('due on :date', ['date' => self::day($maintenance->due_on)]), $late, $maintenance->due_on, ['tab' => 'costs', 'section' => 'maintenance'], __('To the maintenance'), 'costs');
        }

        return $tasks;
    }

    // ── Tenants ──────────────────────────────────────────────────────────

    /**
     * @return list<array<string, mixed>>
     */
    private static function tenants(RealEstate $realEstate): array
    {
        $tasks = [];

        foreach ($realEstate->tenants as $tenant) {
            $tenant->setRelation('realEstate', $realEstate);
            $name = ['tenant' => $tenant->name];
            $arrears = Tenancy::arrears($tenant);

            if ($arrears >= 1 && $tenant->payments->isEmpty()) {
                $tasks[] = self::task($realEstate, 'payments-'.$tenant->id, '💶', __('Has the rent arrived? :tenant', $name), __('No payment has been entered yet.'), false, null, ['tab' => 'rental', 'rental' => 'rent'], __('To the payments'), 'rental', $tenant);
            } elseif ($arrears >= 1) {
                $tasks[] = self::task($realEstate, 'arrears-'.$tenant->id, '💶', __(':tenant owes :amount', $name + ['amount' => self::euro($arrears)]), __('Check the payments or send a reminder.'), true, null, ['tab' => 'rental', 'rental' => 'rent'], __('To the payments'), 'rental', $tenant);
            }

            foreach ($tenant->rentChanges->where('status', RealEstateRentChange::REQUESTED) as $change) {
                if ($change->consent_until?->lte(today()->addDays(7))) {
                    $over = $change->consent_until->lt(today());
                    $tasks[] = self::task($realEstate, 'consent-'.$change->id, '📈', __('Has :tenant agreed to the new rent?', $name), $over && $change->lawsuit_until ? __('The time to agree is over. You can sue for consent until :date.', ['date' => self::day($change->lawsuit_until)]) : __('Time to agree until :date', ['date' => self::day($change->consent_until)]), $over, $change->consent_until, null, __('Enter the answer'), 'tenant', $tenant);
                }
            }

            if ($tenant->move_out_on?->lt(today()) && $tenant->deposit > 0 && ! $tenant->depositSettlement) {
                $limit = $tenant->move_out_on->copy()->addMonthsNoOverflow(6);
                $tasks[] = self::task($realEstate, 'deposit-'.$tenant->id, '🔐', __('Settle the deposit: :tenant', $name), __(':amount, usually within six months until :date', ['amount' => self::euro($tenant->deposit), 'date' => self::day($limit)]), $limit->lte(today()->addDays(self::SOON)), $limit, null, __('Settle the deposit'), 'tenant', $tenant);
            }

            if (! $tenant->isActiveOn(today()) || $tenant->move_out_on !== null) {
                continue;
            }

            if ($tenant->deposit > 0 && $tenant->deposit_paid_on === null && $tenant->move_in_on->lte(today()->subDays(self::SOON))) {
                $tasks[] = self::task($realEstate, 'deposit-in-'.$tenant->id, '🔐', __('Has the deposit arrived? :tenant', $name), __(':amount agreed, no receipt entered', ['amount' => self::euro($tenant->deposit)]), false, null, ['tab' => 'rental', 'rental' => 'tenants'], __('To the tenant'), 'rental', $tenant);
            }

            if ($tenant->rentChanges->contains('status', RealEstateRentChange::REQUESTED) || $tenant->agreedRent()['cold'] !== $tenant->rentOn(today())['cold']) {
                continue;
            }

            if ($tenant->rent_adjustment === 'index' && $tenant->index_base && $tenant->nextIndexChangeOn()->lte(today())) {
                $tasks[] = self::task($realEstate, 'index-'.$tenant->id, '📈', __('Index rent can be adjusted: :tenant', $name), __('Possible since :date', ['date' => self::day($tenant->nextIndexChangeOn())]), false, null, ['tab' => 'rental', 'rental' => 'tenants'], __('Calculate the new rent'), 'rental', $tenant);
            } elseif ($tenant->rent_adjustment === 'none' && RentIncrease::lastIncreaseOn($tenant)->lte(today()->subYears(self::RENT_UNCHANGED_YEARS))) {
                $tasks[] = self::task($realEstate, 'rent-'.$tenant->id, '📈', __('Is the rent still right? :tenant', $name), __('Unchanged since :date', ['date' => self::day(RentIncrease::lastIncreaseOn($tenant))]), false, null, null, __('Check an increase'), 'tenant', $tenant);
            }
        }

        return $tasks;
    }

    // ── Utility statement: twelve months after the period (§ 556 Abs. 3 BGB) ─

    /**
     * @return list<array<string, mixed>>
     */
    private static function statements(RealEstate $realEstate): array
    {
        $year = (int) now()->year - 1;
        $statement = $realEstate->utilityStatements->firstWhere('year', $year);
        $from = $statement->period_start ?? Carbon::create($year, 1, 1);
        $to = $statement->period_end ?? Carbon::create($year, 12, 31);
        $owed = $realEstate->tenants->contains(fn (RealEstateTenant $tenant): bool => $tenant->daysIn($from, $to) > 0 && $tenant->rentOn($from->copy()->max($tenant->move_in_on))['advance'] > 0);

        if ($statement?->sent_on || ! $owed) {
            return [];
        }

        $until = $to->copy()->addYearNoOverflow();

        return [self::task($realEstate, 'utilities-'.$year, '🧮', __('Utility statement :year', ['year' => $year]), __('Has to reach the tenants by :date, later you cannot claim back payments.', ['date' => self::day($until)]), $until->lte(today()->addDays(90)), $until, ['tab' => 'rental', 'rental' => 'utilities', 'rent_year' => $year], __('To the statement'), 'utility')];
    }

    // ── Loans ────────────────────────────────────────────────────────────

    /**
     * @return list<array<string, mixed>>
     */
    private static function loans(RealEstate $realEstate): array
    {
        $tasks = [];

        foreach ($realEstate->loans as $loan) {
            $end = $loan->fixedUntil();

            if ($end && $end->gte(today()) && $end->lte(today()->addYear()) && $loan->plan()->balanceOn($end) > 0) {
                $tasks[] = self::task($realEstate, 'loan-'.$loan->id, '🏦', __('Follow-up loan for :lender', ['lender' => $loan->lender]), __('The fixed interest ends on :date with :amount left.', ['date' => self::day($end), 'amount' => self::euro($loan->plan()->balanceOn($end))]), $end->lte(today()->addMonths(3)), $end, ['tab' => 'financing', 'loan' => $loan->id], __('To the loan'), 'finance');
            }
        }

        return $tasks;
    }

    // ── Tax ──────────────────────────────────────────────────────────────

    /**
     * @return list<array<string, mixed>>
     */
    private static function tax(RealEstate $realEstate): array
    {
        if ($realEstate->rentalShare() === 0 || in_array($realEstate->status, ['search', 'planning'], true)) {
            return [];
        }

        $tasks = [];

        if (! $realEstate->purchase_date) {
            $tasks[] = self::task($realEstate, 'purchase-date', '📅', __('The purchase date is missing'), __('Without it there is no depreciation and no 15 % limit.'), false, null, ['tab' => 'purchase'], __('Enter it'), 'web');
        }

        $limit = FifteenPercentLimit::of($realEstate);
        $open = $realEstate->budgetItems->contains(fn (RealEstateBudgetItem $item): bool => $item->status !== 'done');

        if ($limit && $open && $limit['over_with_plan']) {
            $tasks[] = self::task($realEstate, 'limit', '⚖️', __('The renovation budget exceeds the 15 % limit'), __('Until :date only :amount (net) can be deducted at once.', ['date' => self::day($limit['ends_on']), 'amount' => self::euro($limit['left'])]), false, $limit['ends_on'], ['tab' => 'tax'], __('To the limit'), 'tax');
        }

        foreach ($realEstate->taxYears->whereNotNull('filed') as $kept) {
            $rental = RealEstateTax::forYear($realEstate, $kept->year)['rental'];

            if ($rental && (FiledYear::compare($realEstate, $kept->year, $rental)['changes'] ?? []) !== []) {
                $tasks[] = self::task($realEstate, 'filed-'.$kept->year, '🏛', __('Tax year :year has changed since filing', ['year' => $kept->year]), __('Tell the tax office if the notice is already there.'), false, null, ['tab' => 'tax', 'year' => $kept->year], __('Show the changes'), 'tax');
            }
        }

        return $tasks;
    }

    /**
     * @param  array<string, int|string>|null  $query  of the property page; null for the page of the tenant
     * @param  string  $screen  where the mobile app goes: estate, rental, tenant, utility, costs, finance, time, tax, receipts or web
     * @return array{key: string, icon: string, title: string, text: string, urgent: bool, date: ?string, url: string, action: string, screen: string, tenant_id: ?int}
     */
    private static function task(RealEstate $realEstate, string $key, string $icon, string $title, string $text, bool $urgent, ?Carbon $date, ?array $query, string $action, string $screen, ?RealEstateTenant $tenant = null): array
    {
        return [
            'key' => $key, 'icon' => $icon, 'title' => $title, 'text' => $text, 'urgent' => $urgent, 'date' => $date?->toDateString(),
            'url' => $query === null ? route('real-estate.tenant', $tenant) : route('real-estate.show', ['realEstate' => $realEstate->id] + $query),
            'action' => $action, 'screen' => $screen, 'tenant_id' => $tenant?->id,
        ];
    }

    private static function euro(float $value): string
    {
        return number_format($value, 2, ',', '.').' €';
    }

    private static function day(Carbon $date): string
    {
        return $date->format('d.m.Y');
    }
}
