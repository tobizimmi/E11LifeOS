<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;

/**
 * One created finance report: the stored PDF with its period and whether it reached paperless.
 *
 * @property Carbon $period_from
 * @property Carbon $period_to
 */
#[Fillable(['financial_report_id', 'user_id', 'title', 'period_from', 'period_to', 'scheduled', 'path', 'size', 'paperless_status', 'error'])]
class FinancialReportRun extends Model
{
    /** Reports hold bank data, so they are stored encrypted. */
    public const DISK = 'secure';

    public const UPLOADED = 'uploaded';

    public const QUEUED = 'queued';

    public const FAILED = 'failed';

    protected static function booted(): void
    {
        static::deleted(function (FinancialReportRun $run): void {
            if ($run->path) {
                Storage::disk(self::DISK)->delete($run->path);
            }
        });
    }

    protected function casts(): array
    {
        return [
            'period_from' => 'date',
            'period_to' => 'date',
            'scheduled' => 'boolean',
            'size' => 'integer',
        ];
    }

    /**
     * @return BelongsTo<FinancialReport, $this>
     */
    public function report(): BelongsTo
    {
        return $this->belongsTo(FinancialReport::class, 'financial_report_id');
    }
}
