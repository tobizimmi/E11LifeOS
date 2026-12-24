<?php

namespace App\Support\Finance;

use App\Models\Collection;
use App\Models\ExternalLink;
use App\Models\Item;
use App\Models\User;
use App\Support\ContractOverview;
use Illuminate\Support\Carbon;

/**
 * The insurance folder: every insurance contract with its policy details, premium, cover, cancellation
 * deadline and documents. The contracts stay entries of the contracts lists (see InsuranceCheck); what
 * those lists have no field for is kept in the entry's content under "insurance".
 */
class Insurances
{
    /** Months between two payments. */
    public const INTERVALS = [1, 3, 6, 12];

    /** Details without a field of their own in the contracts template. */
    public const DETAILS = ['interval', 'premium', 'starts_on', 'renewal_on', 'notice_months', 'sum_insured', 'deductible', 'insured', 'claims_phone', 'contact', 'notes', 'cancelled_to'];

    /**
     * @return array<int, string>
     */
    public static function intervals(): array
    {
        return [1 => __('monthly'), 3 => __('quarterly'), 6 => __('half-yearly'), 12 => __('yearly')];
    }

    /**
     * @param  ?array<string, mixed>  $check  result of InsuranceCheck::for(), when it is at hand
     * @return array{rows: list<array<string, mixed>>, monthly: float, yearly: float, deadlines: list<array<string, mixed>>, gaps: list<array<string, mixed>>, duplicates: list<string>}
     */
    public static function for(User $user, ?array $check = null): array
    {
        $check ??= InsuranceCheck::for($user);
        $household = $user->currentHousehold();
        $types = InsuranceCheck::types();
        $kinds = [];

        foreach ($check['found'] as $type => $contracts) {
            foreach ($contracts as $contract) {
                $kinds[$contract['item_id']] = $type;
            }
        }

        $ids = [...array_keys($kinds), ...array_column([...$check['candidates'], ...$check['other'], ...$check['unnecessary']], 'item_id')];
        $contracts = $household ? collect(ContractOverview::for($user, $household->id)['contracts'])->filter(fn (array $contract) => in_array($contract['item']->id, $ids, true)) : collect();
        $contracts->each(fn (array $contract) => $contract['item']->loadMissing('attachments'));

        $links = ExternalLink::where('linkable_type', 'item')->whereIn('linkable_id', $ids)->selectRaw('linkable_id, COUNT(*) as total')->groupBy('linkable_id')->pluck('total', 'linkable_id');

        $rows = $contracts->map(function (array $contract) use ($kinds, $types, $links) {
            $type = $kinds[$contract['item']->id] ?? null;

            return self::row($contract, $type, $type ? $types[$type] : null, (int) ($links[$contract['item']->id] ?? 0));
        })->sortBy(fn (array $row) => [$row['cancelled_to'] !== null ? 1 : 0, -$row['monthly']])->values()->all();
        $running = array_filter($rows, fn (array $row) => $row['cancelled_to'] === null || $row['cancelled_to'] >= today()->toDateString());
        $deadlines = array_filter($rows, fn (array $row) => $row['cancelled_to'] === null && $row['days_left'] !== null && $row['days_left'] >= 0 && $row['days_left'] <= 90);
        usort($deadlines, fn (array $a, array $b) => $a['days_left'] <=> $b['days_left']);
        $monthly = round(array_sum(array_column($running, 'monthly')), 2);

        return [
            'rows' => $rows,
            'monthly' => $monthly,
            'yearly' => round($monthly * 12, 2),
            'deadlines' => $deadlines,
            'gaps' => array_values(array_filter($check['rows'], fn (array $row) => $row['status'] === 'missing' && $row['level'] === 'essential')),
            'duplicates' => array_column(array_filter($check['rows'], fn (array $row) => $row['status'] === 'duplicate'), 'label'),
        ];
    }

    /**
     * Creates or changes an insurance with all its details.
     *
     * @param  array{type: string, title: string, provider?: ?string, policy_number?: ?string, premium?: ?float, interval?: int, starts_on?: ?string, renewal_on?: ?string, notice_months?: ?int, sum_insured?: ?float, deductible?: ?float, insured?: ?string, claims_phone?: ?string, contact?: ?string, notes?: ?string, payment_key?: ?string}  $data
     */
    public static function save(User $user, int $householdId, ?Item $item, array $data): Item
    {
        $interval = in_array($data['interval'] ?? 1, self::INTERVALS, true) ? (int) ($data['interval'] ?? 1) : 1;
        $premium = $data['premium'] ?? null;
        $monthly = $premium !== null ? round($premium / $interval, 2) : 0.0;

        $item ??= SubscriptionMatcher::adopt($user, $householdId, ['name' => $data['title'], 'monthly' => $monthly, 'category' => 'insurance']);
        $collection = Collection::with('properties')->findOrFail($item->collection_id);
        $cancelBy = self::cancelBy($data['renewal_on'] ?? null, $data['notice_months'] ?? null);

        $item->title = mb_substr($data['title'], 0, 255);
        self::setField($item, $collection, 'Provider', $data['provider'] ?? null);
        self::setField($item, $collection, 'Customer number', $data['policy_number'] ?? null);

        // Without a renewal date an earlier date typed into the list stays as it is.
        if (($data['renewal_on'] ?? null) !== null) {
            self::setField($item, $collection, 'Ends on', $data['renewal_on']);
            self::setField($item, $collection, 'Cancel by', $cancelBy);
        }

        $details = array_filter(['interval' => $interval, 'premium' => $premium] + array_intersect_key($data, array_flip(self::DETAILS)), fn ($value) => $value !== null && $value !== '');
        $details += array_intersect_key(self::details($item), ['cancelled_to' => true]);
        // Kept here as well, so it is not lost when the list has no such field.
        $details['provider'] = $data['provider'] ?? null;
        $details['policy_number'] = $data['policy_number'] ?? null;

        $content = $item->content ?? [];
        $content['insurance_type'] = $data['type'];
        $content['insurance'] = $details;

        if (array_key_exists('payment_key', $data)) {
            $content['payment_keys'] = $data['payment_key'] ? [$data['payment_key']] : [];
        }

        $item->content = $content;
        $item->save();
        SubscriptionMatcher::updateCost($item, $monthly);

        return $item;
    }

    /**
     * Notes that the insurance was cancelled to a day (null: it goes on). Once the day has passed the entry is ticked off.
     */
    public static function cancelTo(Item $item, ?Carbon $day): void
    {
        $content = $item->content ?? [];
        $content['insurance'] = self::details($item);

        if ($day) {
            $content['insurance']['cancelled_to'] = $day->toDateString();
        } else {
            unset($content['insurance']['cancelled_to']);
        }

        $item->update(['content' => $content, 'done' => $day !== null && $day->isBefore(today())]);
    }

    /**
     * Last day to cancel: the notice period before the renewal date.
     */
    public static function cancelBy(?string $renewalOn, ?int $noticeMonths): ?string
    {
        return $renewalOn ? Carbon::parse($renewalOn)->subMonthsNoOverflow($noticeMonths ?? 3)->toDateString() : null;
    }

    /**
     * Moves passed renewal dates on by a year (the contract went on) with a new cancellation deadline, and
     * ticks off cancelled insurances that have ended.
     */
    public static function rollForward(): int
    {
        $changed = 0;

        Item::query()->whereNotNull('content->insurance')->where('done', false)->chunkById(100, function ($items) use (&$changed) {
            foreach ($items as $item) {
                $details = self::details($item);

                if ($cancelledTo = $details['cancelled_to'] ?? null) {
                    if ($cancelledTo < today()->toDateString()) {
                        $item->update(['done' => true]);
                        $changed++;
                    }

                    continue;
                }

                $renewal = $details['renewal_on'] ?? null;

                $collection = $renewal && $renewal < today()->toDateString() ? Collection::with('properties')->find($item->collection_id) : null;

                if (! $collection) {
                    continue;
                }

                $next = Carbon::parse($renewal);

                while ($next->isBefore(today())) {
                    $next->addYearNoOverflow();
                }

                $details['renewal_on'] = $next->toDateString();
                self::setField($item, $collection, 'Ends on', $details['renewal_on']);
                self::setField($item, $collection, 'Cancel by', self::cancelBy($details['renewal_on'], $details['notice_months'] ?? null));
                $item->content = ['insurance' => $details] + ($item->content ?? []);
                $item->save();
                $changed++;
            }
        });

        return $changed;
    }

    /**
     * @return array<string, mixed>
     */
    public static function details(Item $item): array
    {
        $details = $item->content['insurance'] ?? [];

        return is_array($details) ? $details : [];
    }

    /**
     * @param  array<string, mixed>  $contract  row of ContractOverview
     * @param  ?array{label: string, icon: string}  $kind
     * @return array<string, mixed>
     */
    private static function row(array $contract, ?string $type, ?array $kind, int $links): array
    {
        /** @var Item $item */
        $item = $contract['item'];
        $details = self::details($item);
        $renewal = $details['renewal_on'] ?? $contract['ends_on'];
        $interval = (int) ($details['interval'] ?? 1);
        $premium = (float) ($details['premium'] ?? 0);
        // The cost may have been changed in the contracts list since; that is the newer figure then.
        $premium = abs($premium / $interval - $contract['monthly']) > 0.02 ? round($contract['monthly'] * $interval, 2) : $premium;
        $cancelBy = $contract['cancel_by'] ?? self::cancelBy($details['renewal_on'] ?? null, $details['notice_months'] ?? null);

        return [
            'item_id' => $item->id,
            'title' => $item->title,
            'type' => $type,
            'type_label' => $kind['label'] ?? __('Other insurance'),
            'icon' => $kind['icon'] ?? '📄',
            'provider' => $contract['provider'] ?? $details['provider'] ?? null,
            'policy_number' => $contract['customer_number'] ?? $details['policy_number'] ?? null,
            'monthly' => $contract['monthly'],
            'interval' => $interval,
            'premium' => $premium,
            'starts_on' => $details['starts_on'] ?? null,
            'renewal_on' => $renewal,
            'notice_months' => $details['notice_months'] ?? null,
            'cancel_by' => $cancelBy,
            'days_left' => $cancelBy ? ContractOverview::daysUntil($cancelBy) : null,
            'sum_insured' => isset($details['sum_insured']) ? (float) $details['sum_insured'] : null,
            'deductible' => isset($details['deductible']) ? (float) $details['deductible'] : null,
            'insured' => $details['insured'] ?? null,
            'claims_phone' => $details['claims_phone'] ?? null,
            'contact' => $details['contact'] ?? null,
            'notes' => $details['notes'] ?? null,
            'cancelled_to' => $details['cancelled_to'] ?? null,
            'attachments' => $item->attachments,
            'documents' => $item->attachments->count() + $links,
            'payments' => SubscriptionMatcher::linkedKeys($item),
            'url' => $contract['url'],
        ];
    }

    private static function setField(Item $item, Collection $collection, string $name, ?string $value): void
    {
        if ($property = ContractOverview::property($collection, [$name])) {
            $item->setPropertyValue($property, $value !== null && $value !== '' ? $value : null);
        }
    }
}
