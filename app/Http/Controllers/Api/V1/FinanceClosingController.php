<?php

namespace App\Http\Controllers\Api\V1;

use App\Models\Household;
use App\Models\Transaction;
use App\Support\Banking\BankStatus;
use App\Support\Finance\FinanceCategories;
use App\Support\Finance\MonthClosing;
use App\Support\Finance\UntilSalary;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Closing a month, what is free until the next salary and how the bank connections are doing.
 */
class FinanceClosingController extends ApiController
{
    public function show(Request $request): JsonResponse
    {
        $month = MonthClosing::month($request->string('month')->toString());
        $closing = $this->closing();

        return $this->ok([
            'month' => $month->format('Y-m'),
            'closed' => $closing->isClosed($month),
            'due' => $closing->due()?->format('Y-m'),
            'unclear' => $closing->unclear($month)->map(fn (Transaction $booking): array => [
                'id' => $booking->id,
                'booked_on' => $booking->booked_on->toDateString(),
                'counterparty' => $booking->counterparty,
                'purpose' => $booking->purpose,
                'amount' => $booking->amount,
                'suggestions' => array_map(fn (string $key): array => ['key' => $key, 'label' => FinanceCategories::label($key), 'icon' => FinanceCategories::icon($key)], $closing->suggestions($booking)),
            ])->values()->all(),
            'summary' => $closing->summary($month),
        ]);
    }

    public function assign(Request $request): JsonResponse
    {
        $data = $request->validate([
            'id' => ['required', 'integer'],
            'category' => ['required', Rule::in(array_keys(FinanceCategories::all()))],
            'remember' => ['sometimes', 'boolean'],
        ]);
        $booking = Transaction::where('user_id', $this->user()->id)->where('household_id', $this->household()->id)->findOrFail($data['id']);

        return $this->ok(['undo' => $this->closing()->assign($booking, $data['category'], (bool) ($data['remember'] ?? true))]);
    }

    public function undo(Request $request): JsonResponse
    {
        $data = $request->validate([
            'undo.bookings' => ['required', 'array', 'max:5000'],
            'undo.bookings.*.id' => ['required', 'integer'],
            'undo.bookings.*.category' => ['nullable', Rule::in(array_keys(FinanceCategories::all()))],
            'undo.bookings.*.locked' => ['required', 'boolean'],
            'undo.rule' => ['nullable', 'array'],
            'undo.rule.pattern' => ['required_with:undo.rule', 'string', 'max:100'],
            'undo.rule.before' => ['nullable', Rule::in(array_keys(FinanceCategories::all()))],
        ])['undo'];
        $rule = $data['rule'] ?? null;

        $this->closing()->undo([
            'bookings' => array_values(array_map(fn (array $row): array => ['id' => (int) $row['id'], 'category' => $row['category'] ?? null, 'locked' => (bool) $row['locked']], $data['bookings'])),
            'rule' => $rule ? ['pattern' => (string) $rule['pattern'], 'before' => $rule['before'] ?? null] : null,
        ]);

        return $this->ok();
    }

    public function close(Request $request): JsonResponse
    {
        $month = MonthClosing::month($request->validate(['month' => ['required', 'date_format:Y-m']])['month']);
        $this->closing()->close($month);

        return $this->ok(['closed' => $month->format('Y-m')]);
    }

    public function untilSalary(): JsonResponse
    {
        return $this->ok(UntilSalary::for($this->user(), $this->household()->id));
    }

    public function banks(): JsonResponse
    {
        return $this->ok(array_map(fn (array $row): array => ['synced_at' => $row['synced_at']?->toIso8601String()] + array_diff_key($row, ['url' => true]), BankStatus::for($this->user())));
    }

    private function closing(): MonthClosing
    {
        return new MonthClosing($this->user(), $this->household()->id);
    }

    private function household(): Household
    {
        return $this->user()->currentHousehold() ?? abort(404);
    }
}
