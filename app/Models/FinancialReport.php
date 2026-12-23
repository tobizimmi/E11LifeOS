<?php

namespace App\Models;

use App\Support\Finance\FinanceScope;
use App\Support\Finance\Reports\ReportPeriod;
use Database\Factories\FinancialReportFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * A finance report a member put together: sections, period and accounts, optionally created on a
 * schedule and filed in paperless. Every created PDF is a FinancialReportRun.
 *
 * @property ?Carbon $custom_from
 * @property ?Carbon $custom_to
 * @property list<string> $sections
 * @property ?list<int> $account_ids
 * @property ?array{compare?: bool, scope?: array<string, mixed>} $options
 * @property ?Carbon $first_run_on
 * @property ?Carbon $next_run_at
 * @property ?Carbon $last_run_at
 * @property ?list<int> $paperless_tag_ids
 */
#[Fillable([
    'user_id', 'household_id', 'name', 'intro', 'period', 'custom_from', 'custom_to', 'sections', 'account_ids', 'options', 'frequency', 'first_run_on', 'run_time',
    'next_run_at', 'last_run_at', 'notify', 'to_paperless', 'paperless_instance_id', 'paperless_tag_ids', 'paperless_correspondent_id', 'paperless_document_type_id',
])]
class FinancialReport extends Model
{
    /** @use HasFactory<FinancialReportFactory> */
    use HasFactory;

    public const MANUAL = 'none';

    public const ONCE = 'once';

    public const FREQUENCIES = [self::MANUAL, self::ONCE, 'weekly', 'monthly', 'quarterly', 'half_yearly', 'yearly'];

    /** Months between two runs. */
    private const MONTHS = ['monthly' => 1, 'quarterly' => 3, 'half_yearly' => 6, 'yearly' => 12];

    protected static function booted(): void
    {
        // One by one, so the stored PDFs go too.
        static::deleting(function (FinancialReport $report): void {
            $report->runs()->get()->each->delete();
        });
    }

    protected function casts(): array
    {
        return [
            'custom_from' => 'date',
            'custom_to' => 'date',
            'sections' => 'array',
            'account_ids' => 'array',
            'options' => 'array',
            'first_run_on' => 'date',
            'next_run_at' => 'datetime',
            'last_run_at' => 'datetime',
            'notify' => 'boolean',
            'to_paperless' => 'boolean',
            'paperless_tag_ids' => 'array',
            'paperless_correspondent_id' => 'integer',
            'paperless_document_type_id' => 'integer',
        ];
    }

    /**
     * @return array<string, string>
     */
    public static function frequencies(): array
    {
        return [
            self::MANUAL => __('Only when I press the button'),
            self::ONCE => __('Once on a date'),
            'weekly' => __('Every week'),
            'monthly' => __('Every month'),
            'quarterly' => __('Every quarter'),
            'half_yearly' => __('Every half-year'),
            'yearly' => __('Every year'),
        ];
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * @return BelongsTo<PaperlessInstance, $this>
     */
    public function paperlessInstance(): BelongsTo
    {
        return $this->belongsTo(PaperlessInstance::class);
    }

    /**
     * @return HasMany<FinancialReportRun, $this>
     */
    public function runs(): HasMany
    {
        return $this->hasMany(FinancialReportRun::class)->orderByDesc('id');
    }

    /**
     * What the report counts; reports made before there was a scope only know their accounts.
     */
    public function financeScope(): FinanceScope
    {
        return FinanceScope::fromArray(($this->options['scope'] ?? []) + ['account_ids' => $this->account_ids ?? []]);
    }

    /**
     * @return array{0: Carbon, 1: Carbon}
     */
    public function range(): array
    {
        return ReportPeriod::range($this->period, $this->custom_from, $this->custom_to);
    }

    /**
     * The next run after a moment, counted from the first day so a monthly report on the 31st stays at the end of the month.
     */
    public function nextRunAfter(Carbon $moment): ?Carbon
    {
        if (! $this->first_run_on || $this->frequency === self::MANUAL) {
            return null;
        }

        $first = $this->first_run_on->copy()->setTimeFromTimeString($this->run_time ?: '07:00');

        if ($first->gt($moment)) {
            return $first;
        }

        if ($this->frequency === self::ONCE) {
            return null;
        }

        if ($this->frequency === 'weekly') {
            $next = $first->copy()->addWeeks((int) $first->diffInWeeks($moment));

            return $next->gt($moment) ? $next : $next->addWeek();
        }

        $step = self::MONTHS[$this->frequency] ?? 1;
        $count = intdiv(max(0, (int) $first->diffInMonths($moment)), $step);

        while (($next = $first->copy()->addMonthsNoOverflow($count * $step))->lte($moment)) {
            $count++;
        }

        return $next;
    }
}
