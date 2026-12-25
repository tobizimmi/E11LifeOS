<?php

namespace App\Support\Tax;

use App\Models\Item;
use App\Models\RealEstate;
use App\Models\TaxReturn;
use App\Models\User;
use App\Support\Finance\AmountInput;
use App\Support\Life\PublicHolidays;
use App\Support\QuickCapture;
use Illuminate\Support\Carbon;

/**
 * Compares the notice of the tax office with the return: what they counted differently and until when an
 * objection is possible.
 */
class TaxAssessment
{
    /** Smaller differences come from rounding. */
    private const TOLERANCE = 5;

    /**
     * @param  array<string, mixed>  $result  {@see TaxReturnResult::calculate()}
     * @param  array<int, RealEstate>  $properties
     * @return array{notice_on: ?string, deadline: ?string, days_left: ?int, task: bool, rows: list<array{key: string, label: string, own: float, office: ?float, difference: ?float, worse: bool}>, checked: int, worse: int}
     */
    public static function compare(TaxReturn $return, array $result, array $properties): array
    {
        $stored = $return->assessment ?? [];
        $own = [];

        foreach ($result['rental'] as $id => $rental) {
            $own['rental.'.$id] = [__('Letting: :name', ['name' => $properties[$id]->name ?? '']), $rental['result']];
        }

        $own += [
            'taxable' => [__('Taxable income'), (float) $result['taxable']],
            'income_tax' => [__('Income tax'), $result['due']['income_tax']],
            'soli' => [__('Solidarity surcharge'), $result['due']['soli']],
            'church' => [__('Church tax'), $result['due']['church']],
        ];

        $rows = [];

        foreach ($own as $key => [$label, $amount]) {
            $office = $stored['values'][$key] ?? null;
            $difference = $office === null ? null : round($office - $amount, 2);
            // More income or more tax than declared is to the member's disadvantage.
            $rows[] = ['key' => $key, 'label' => $label, 'own' => round($amount, 2), 'office' => $office === null ? null : (float) $office, 'difference' => $difference, 'worse' => $difference !== null && $difference > self::TOLERANCE];
        }

        $noticeOn = $stored['notice_on'] ?? null;
        $deadline = $noticeOn ? self::deadline(Carbon::parse($noticeOn), (string) $return->personal('state')) : null;

        return [
            'notice_on' => $noticeOn,
            'deadline' => $deadline?->toDateString(),
            'days_left' => $deadline ? (int) today()->diffInDays($deadline, false) : null,
            'task' => isset($stored['task_id']) && Item::whereKey($stored['task_id'])->exists(),
            'rows' => $rows,
            'checked' => count(array_filter($rows, fn (array $row): bool => $row['office'] !== null)),
            'worse' => count(array_filter($rows, fn (array $row): bool => $row['worse'])),
        ];
    }

    /**
     * One month after the notice counts as received: the fourth day after its date (§ 122 AO, since 2025),
     * moved to the next working day (§ 108 Abs. 3 AO), as is the end.
     */
    public static function deadline(Carbon $noticeOn, string $state = ''): Carbon
    {
        $received = self::workingDay($noticeOn->copy()->addDays($noticeOn->year >= 2025 ? 4 : 3), $state);

        return self::workingDay($received->addMonthNoOverflow(), $state);
    }

    private static function workingDay(Carbon $day, string $state): Carbon
    {
        while ($day->isWeekend() || isset(PublicHolidays::for($day->year, $state)[$day->toDateString()])) {
            $day->addDay();
        }

        return $day;
    }

    /**
     * Saves one figure of the notice; empty removes it. False: no usable number or date.
     */
    public static function set(TaxReturn $return, string $key, string $value): bool
    {
        $stored = $return->assessment ?? [];
        $value = trim(str_replace(['€', ' '], '', $value));

        if ($key === 'notice_on') {
            $date = $value === '' ? null : rescue(fn () => Carbon::createFromFormat('!Y-m-d', $value), null, false);

            if ($value !== '' && (! $date || $date->isFuture() || $date->year < $return->year)) {
                return false;
            }

            $stored['notice_on'] = $date?->toDateString();
        } elseif ($value === '') {
            unset($stored['values'][$key]);
        } else {
            abort_unless(preg_match('/^(taxable|income_tax|soli|church|rental\.\d+)$/', $key) === 1, 404);
            $number = AmountInput::normalise(ltrim($value, '-'));

            if (! is_numeric($number) || (float) $number > 100000000) {
                return false;
            }

            $stored['values'][$key] = round((float) $number * (str_starts_with($value, '-') ? -1 : 1), 2);
        }

        $return->update(['assessment' => $stored]);

        return true;
    }

    /**
     * A private task a few days before the deadline, once.
     */
    public static function remind(TaxReturn $return, User $user): ?Item
    {
        $stored = $return->assessment ?? [];

        if (empty($stored['notice_on']) || (isset($stored['task_id']) && Item::whereKey($stored['task_id'])->exists())) {
            return null;
        }

        $deadline = self::deadline(Carbon::parse($stored['notice_on']), (string) $return->personal('state'));
        $day = $deadline->copy()->subDays(5)->max(today());
        $task = QuickCapture::task($user, $return->household_id, __('Decide on an objection to the tax notice'), $day->toDateString(), private: true);
        $task?->update(['content' => ['body' => __('The objection for :year must reach the tax office by :date.', ['year' => $return->year, 'date' => $deadline->format('d.m.Y')])] + ($task->content ?? [])]);
        $return->update(['assessment' => ['task_id' => $task?->id] + $stored]);

        return $task;
    }
}
