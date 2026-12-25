<?php

namespace App\Support\RealEstate;

use App\Models\RealEstate;
use App\Models\RealEstateHelper;
use App\Models\RealEstateInvoice;
use App\Models\RealEstateTimeEntry;
use App\Models\User;
use App\Support\Csv;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Working time of the helpers on a building site: clocking in and out, checking the entries and
 * carrying the approved hours into the budget as one open invoice per helper, month and trade.
 * Once such an invoice is paid its hours are locked; later hours go to a new invoice.
 */
class HelperTime
{
    /**
     * Self-registered helpers the owner has not looked at yet; more are turned away.
     */
    public const MAX_UNCONFIRMED = 20;

    public const MAX_BREAK = 600;

    // ── Helpers ─────────────────────────────────────────────────────────

    /**
     * A four-digit PIN nobody else on this property has. It identifies the helper at the clock.
     */
    public static function newPin(RealEstate $realEstate): string
    {
        $taken = RealEstateHelper::where('real_estate_id', $realEstate->id)->get()->map(fn (RealEstateHelper $helper) => $helper->pin)->all();

        do {
            $pin = (string) random_int(1000, 9999);
        } while (in_array($pin, $taken, true));

        return $pin;
    }

    public static function helperByPin(RealEstate $realEstate, string $pin): ?RealEstateHelper
    {
        return RealEstateHelper::where('real_estate_id', $realEstate->id)->where('active', true)->get()
            ->first(fn (RealEstateHelper $helper) => hash_equals((string) $helper->pin, $pin));
    }

    /**
     * @param  array{name: string, hourly_rate: float, budget_item_id: ?int}  $data
     */
    public static function addHelper(RealEstate $realEstate, array $data, ?User $user): RealEstateHelper
    {
        return RealEstateHelper::create($data + [
            'real_estate_id' => $realEstate->id,
            'created_by' => $user?->id,
            'pin' => self::newPin($realEstate),
            'confirmed' => $user !== null,
        ]);
    }

    /**
     * Changes a helper. A new rate also applies to the hours that are not checked yet.
     *
     * @param  array<string, mixed>  $data
     */
    public static function updateHelper(RealEstateHelper $helper, array $data): void
    {
        DB::transaction(function () use ($helper, $data): void {
            $helper->fill($data + ['confirmed' => true])->save();

            if ($helper->wasChanged('hourly_rate')) {
                RealEstateTimeEntry::where('helper_id', $helper->id)->where('status', RealEstateTimeEntry::PENDING)->update(['hourly_rate' => $helper->hourly_rate]);
            }
        });
    }

    // ── Clock ───────────────────────────────────────────────────────────

    public static function running(RealEstateHelper $helper): ?RealEstateTimeEntry
    {
        return RealEstateTimeEntry::where('helper_id', $helper->id)->whereNull('ended_at')->latest('started_at')->first();
    }

    /**
     * Starts the clock; a second tap returns the running entry.
     */
    public static function clockIn(RealEstateHelper $helper): RealEstateTimeEntry
    {
        return DB::transaction(function () use ($helper): RealEstateTimeEntry {
            RealEstateHelper::whereKey($helper->id)->lockForUpdate()->first();

            return self::running($helper) ?? RealEstateTimeEntry::create([
                'real_estate_id' => $helper->real_estate_id,
                'helper_id' => $helper->id,
                'started_at' => now()->startOfMinute(),
                'hourly_rate' => $helper->hourly_rate,
            ]);
        });
    }

    /**
     * Stops the clock; null when it is not running (any more).
     */
    public static function clockOut(RealEstateHelper $helper, int $break = 0, ?string $note = null, bool $donated = false): ?RealEstateTimeEntry
    {
        return DB::transaction(function () use ($helper, $break, $note, $donated): ?RealEstateTimeEntry {
            RealEstateHelper::whereKey($helper->id)->lockForUpdate()->first();
            $entry = self::running($helper);

            if (! $entry) {
                return null;
            }

            $end = now()->startOfMinute();
            $entry->update([
                'ended_at' => $end,
                'break_minutes' => $break,
                'minutes' => self::minutes($entry->started_at, $end, $break),
                'note' => $note,
                'donated' => $donated,
            ]);

            return $entry;
        });
    }

    public static function minutes(Carbon $start, Carbon $end, int $break): int
    {
        return max(0, (int) $start->diffInMinutes($end) - $break);
    }

    // ── Entries ─────────────────────────────────────────────────────────

    /**
     * Date and times of the form as start and end; an end before the start is on the next day.
     *
     * @param  array<string, mixed>  $data
     * @return array{helper_id: int, started_at: string, ended_at: string, break_minutes: int, budget_item_id: ?int, donated: bool, note: ?string}
     */
    public static function fromForm(array $data): array
    {
        $date = Carbon::parse((string) $data['date'])->toDateString();
        $overnight = strcmp((string) $data['end'], (string) $data['start']) < 0;

        return [
            'helper_id' => (int) $data['helper_id'],
            'started_at' => $date.' '.$data['start'],
            'ended_at' => ($overnight ? Carbon::parse($date)->addDay()->toDateString() : $date).' '.$data['end'],
            'break_minutes' => (int) ($data['break_minutes'] ?? 0),
            'budget_item_id' => ! empty($data['budget_item_id']) ? (int) $data['budget_item_id'] : null,
            'donated' => (bool) ($data['donated'] ?? false),
            'note' => trim((string) ($data['note'] ?? '')) ?: null,
        ];
    }

    /**
     * Adds an entry by hand or changes one. Entries of the owner count as checked.
     *
     * @param  array{helper_id: int, started_at: string, ended_at: string, break_minutes: int, budget_item_id: ?int, donated: bool, note: ?string}  $data
     */
    public static function save(RealEstate $realEstate, array $data, User $user, ?RealEstateTimeEntry $entry = null): RealEstateTimeEntry
    {
        $helper = RealEstateHelper::where('real_estate_id', $realEstate->id)->findOrFail($data['helper_id']);
        $start = Carbon::parse($data['started_at'])->startOfMinute();
        $end = Carbon::parse($data['ended_at'])->startOfMinute();

        if ($end->lte($start) || $start->diffInMinutes($end) > 24 * 60) {
            throw ValidationException::withMessages(['ended_at' => __('The end must be after the start, at most 24 hours later.')]);
        }

        if ($end->isAfter(now()->addMinute())) {
            throw ValidationException::withMessages(['ended_at' => __('The end is in the future.')]);
        }

        if ($data['break_minutes'] >= $start->diffInMinutes($end)) {
            throw ValidationException::withMessages(['break_minutes' => __('The break is longer than the work.')]);
        }

        $overlap = RealEstateTimeEntry::where('helper_id', $helper->id)
            ->where('status', '!=', RealEstateTimeEntry::REJECTED)
            ->when($entry, fn ($query) => $query->whereKeyNot($entry->id))
            ->where('started_at', '<', $end)
            ->where(fn ($query) => $query->whereNull('ended_at')->orWhere('ended_at', '>', $start))
            ->first();

        if ($overlap) {
            throw ValidationException::withMessages(['started_at' => __(':name already has an entry on :date at this time.', ['name' => $helper->name, 'date' => $overlap->started_at->format('d.m.Y, H:i')])]);
        }

        return DB::transaction(function () use ($realEstate, $data, $user, $entry, $helper, $start, $end): RealEstateTimeEntry {
            $before = $entry ? [$entry->helper, $entry->started_at->format('Y-m')] : null;

            if ($entry) {
                self::guard($entry);
            }

            $sameHelper = $entry && $entry->helper_id === $helper->id;
            $entry ??= new RealEstateTimeEntry(['real_estate_id' => $realEstate->id, 'source' => 'manual']);
            $entry->fill([
                'helper_id' => $helper->id,
                'started_at' => $start,
                'ended_at' => $end,
                'break_minutes' => $data['break_minutes'],
                'minutes' => self::minutes($start, $end, $data['break_minutes']),
                'hourly_rate' => $sameHelper ? $entry->hourly_rate : $helper->hourly_rate,
                'budget_item_id' => $data['budget_item_id'],
                'donated' => $data['donated'],
                'note' => $data['note'],
                'status' => RealEstateTimeEntry::APPROVED,
                'decided_by' => $user->id,
                'decided_at' => now(),
            ])->save();

            if ($before && $before[0]) {
                self::syncInvoices($before[0], $before[1]);
            }

            self::syncInvoices($helper, $start->format('Y-m'));

            return $entry->refresh();
        });
    }

    /**
     * Approves or rejects finished entries, or puts them back to be checked. Returns how many changed.
     *
     * @param  iterable<RealEstateTimeEntry>  $entries
     */
    public static function decide(iterable $entries, string $status, User $user): int
    {
        return DB::transaction(function () use ($entries, $status, $user): int {
            $changed = 0;
            $touched = [];

            foreach ($entries as $entry) {
                if ($entry->isRunning() || $entry->status === $status) {
                    continue;
                }

                self::guard($entry);
                $open = $status === RealEstateTimeEntry::PENDING;
                $entry->update(['status' => $status, 'decided_by' => $open ? null : $user->id, 'decided_at' => $open ? null : now()]);
                $month = $entry->started_at->format('Y-m');
                $touched[$entry->helper_id.'|'.$month] = [$entry->helper, $month];
                $changed++;
            }

            foreach ($touched as [$helper, $month]) {
                self::syncInvoices($helper, $month);
            }

            return $changed;
        });
    }

    /**
     * Takes an entry out of its invoice; the caller deletes it (so that it can be undone).
     */
    public static function release(RealEstateTimeEntry $entry): void
    {
        self::guard($entry);

        if ($entry->invoice_id !== null) {
            $entry->update(['invoice_id' => null]);
        }
    }

    /**
     * Hours of a paid month stay as they are.
     */
    public static function guard(RealEstateTimeEntry $entry): void
    {
        if ($entry->isLocked()) {
            throw ValidationException::withMessages(['entry' => __('These hours are already paid. Mark the invoice as open first.')]);
        }
    }

    // ── Budget ──────────────────────────────────────────────────────────

    /**
     * Brings the open invoices of a helper and month in line with the approved hours.
     */
    public static function syncInvoices(RealEstateHelper $helper, string $month): void
    {
        DB::transaction(function () use ($helper, $month): void {
            $start = Carbon::parse($month.'-01');
            $entries = RealEstateTimeEntry::where('helper_id', $helper->id)->with('invoice')
                ->where('started_at', '>=', $start)->where('started_at', '<', $start->copy()->addMonth())
                ->orderBy('started_at')->get()
                ->reject(fn (RealEstateTimeEntry $entry) => $entry->isLocked());
            $open = RealEstateInvoice::where('helper_id', $helper->id)->where('helper_month', $month)->whereNull('paid_on')->orderBy('id')->get();
            $kept = [];

            foreach ($entries->filter(fn (RealEstateTimeEntry $entry) => $entry->cost() > 0)->groupBy(fn (RealEstateTimeEntry $entry) => (int) ($entry->budget_item_id ?? $helper->budget_item_id)) as $item => $group) {
                $invoice = $open->first(fn (RealEstateInvoice $invoice) => (int) $invoice->budget_item_id === $item && ! in_array($invoice->id, $kept, true))
                    ?? new RealEstateInvoice(['real_estate_id' => $helper->real_estate_id, 'helper_id' => $helper->id, 'helper_month' => $month, 'created_by' => $helper->created_by]);
                $invoice->fill([
                    'budget_item_id' => $item ?: null,
                    'vendor' => $helper->name,
                    'number' => __('Helper hours :month', ['month' => $start->format('m/Y')]),
                    'invoice_date' => $group->last()->started_at->toDateString(),
                    'amount' => round((float) $group->sum(fn (RealEstateTimeEntry $entry) => $entry->cost()), 2),
                    // Private helpers issue no invoice, so nothing of it counts for § 35a EStG.
                    'tax_treatment' => 'maintenance',
                    'notes' => __(':hours h from the recorded hours. Changes there are carried over until the invoice is paid.', ['hours' => self::hours((int) $group->sum('minutes'))]),
                ])->save();
                $kept[] = $invoice->id;
                RealEstateTimeEntry::whereKey($group->modelKeys())->update(['invoice_id' => $invoice->id]);
            }

            RealEstateTimeEntry::whereKey($entries->filter(fn (RealEstateTimeEntry $entry) => $entry->cost() <= 0)->modelKeys())->update(['invoice_id' => null]);
            $open->reject(fn (RealEstateInvoice $invoice) => in_array($invoice->id, $kept, true))->each->delete();
        });
    }

    /**
     * Carries approved hours into the budget that are in no invoice, e.g. after it was deleted.
     */
    public static function bookMissing(RealEstate $realEstate): int
    {
        $missing = self::missing($realEstate);
        $missing->groupBy(fn (RealEstateTimeEntry $entry) => $entry->helper_id.'|'.$entry->started_at->format('Y-m'))
            ->each(fn (Collection $group) => $group->first()->helper ? self::syncInvoices($group->first()->helper, $group->first()->started_at->format('Y-m')) : null);

        return $missing->count();
    }

    /**
     * @return Collection<int, RealEstateTimeEntry>
     */
    private static function missing(RealEstate $realEstate): Collection
    {
        return RealEstateTimeEntry::where('real_estate_id', $realEstate->id)->with('helper')
            ->where('status', RealEstateTimeEntry::APPROVED)->where('donated', false)->whereNull('invoice_id')->get()
            ->filter(fn (RealEstateTimeEntry $entry) => $entry->cost() > 0)->values()->toBase();
    }

    // ── Reading ─────────────────────────────────────────────────────────

    /**
     * Key figures, helpers and the entries of a month (null = all). Running and unchecked entries
     * are always complete.
     *
     * @return array<string, mixed>
     */
    public static function overview(RealEstate $realEstate, ?string $month = null): array
    {
        $entries = RealEstateTimeEntry::where('real_estate_id', $realEstate->id)->with(['helper', 'budgetItem', 'invoice'])->orderByDesc('started_at')->orderByDesc('id')->get();
        $done = $entries->reject(fn (RealEstateTimeEntry $entry) => $entry->isRunning());
        $shown = $month ? $done->filter(fn (RealEstateTimeEntry $entry) => $entry->started_at->format('Y-m') === $month) : $done;
        $helpers = RealEstateHelper::where('real_estate_id', $realEstate->id)->orderByDesc('active')->orderBy('name')->get();

        return [
            'running' => $entries->filter(fn (RealEstateTimeEntry $entry) => $entry->isRunning())->values(),
            'pending' => $done->where('status', RealEstateTimeEntry::PENDING)->values(),
            'entries' => $shown->where('status', '!=', RealEstateTimeEntry::PENDING)->values(),
            'months' => $done->map(fn (RealEstateTimeEntry $entry) => $entry->started_at->format('Y-m'))->unique()->values()->all(),
            'totals' => self::totals($shown),
            'helpers' => $helpers->map(fn (RealEstateHelper $helper) => ['helper' => $helper, 'entries' => $entries->where('helper_id', $helper->id)->count()] + self::totals($shown->where('helper_id', $helper->id))),
            'unbooked' => self::missing($realEstate)->count(),
        ];
    }

    /**
     * @param  Collection<int, RealEstateTimeEntry>  $entries
     * @return array{minutes: int, cost: float, donated_minutes: int, donated_worth: float}
     */
    private static function totals(Collection $entries): array
    {
        $approved = $entries->where('status', RealEstateTimeEntry::APPROVED);
        $donated = $approved->where('donated', true);

        return [
            'minutes' => (int) $approved->sum('minutes'),
            'cost' => round((float) $approved->sum(fn (RealEstateTimeEntry $entry) => $entry->cost()), 2),
            'donated_minutes' => (int) $donated->sum('minutes'),
            'donated_worth' => round((float) $donated->sum(fn (RealEstateTimeEntry $entry) => $entry->worth()), 2),
        ];
    }

    /**
     * The helper with the most checked hours this month.
     *
     * @return array{name: string, minutes: int, donated_minutes: int}|null
     */
    public static function helperOfTheMonth(RealEstate $realEstate): ?array
    {
        $best = RealEstateTimeEntry::where('real_estate_id', $realEstate->id)->with('helper')
            ->where('status', RealEstateTimeEntry::APPROVED)->where('started_at', '>=', now()->startOfMonth())->get()
            ->groupBy('helper_id')->sortByDesc(fn (Collection $group) => $group->sum('minutes'))->first();

        return $best && $best->sum('minutes') > 0
            ? ['name' => (string) $best->first()->helper?->name, 'minutes' => (int) $best->sum('minutes'), 'donated_minutes' => (int) $best->where('donated', true)->sum('minutes')]
            : null;
    }

    /**
     * "7:30" for 450 minutes.
     */
    public static function hours(int $minutes): string
    {
        return intdiv($minutes, 60).':'.str_pad((string) ($minutes % 60), 2, '0', STR_PAD_LEFT);
    }

    /**
     * Semicolon CSV (Excel, German numbers) of the finished entries.
     */
    public static function csv(RealEstate $realEstate, ?string $month = null): string
    {
        $labels = RealEstateTimeEntry::statusLabels();
        $number = fn (float $value) => number_format($value, 2, ',', '');
        $out = fopen('php://temp', 'r+');
        fwrite($out, "\xEF\xBB\xBF");
        fputcsv($out, [__('Date'), __('Helper'), __('Start'), __('End'), __('Break (min)'), __('Hours'), __('Hourly rate'), __('Cost (€)'), __('Donated'), __('Status'), __('Trade'), __('Note')], ';', escape: '');

        RealEstateTimeEntry::where('real_estate_id', $realEstate->id)->with(['helper', 'budgetItem'])->whereNotNull('ended_at')->orderBy('started_at')->get()
            ->filter(fn (RealEstateTimeEntry $entry) => $month === null || $entry->started_at->format('Y-m') === $month)
            ->each(fn (RealEstateTimeEntry $entry) => fputcsv($out, [
                $entry->started_at->format('d.m.Y'), Csv::sanitizeCell($entry->helper?->name), $entry->started_at->format('H:i'), $entry->ended_at?->format('H:i'), $entry->break_minutes,
                $number($entry->minutes / 60), $number($entry->hourly_rate), $number($entry->donated ? 0.0 : $entry->worth()), $entry->donated ? __('yes') : __('no'),
                $labels[$entry->status] ?? $entry->status, Csv::sanitizeCell(($entry->budgetItem ?? $entry->helper?->budgetItem)?->title), Csv::sanitizeCell($entry->note),
            ], ';', escape: ''));

        rewind($out);
        $csv = (string) stream_get_contents($out);
        fclose($out);

        return $csv;
    }
}
