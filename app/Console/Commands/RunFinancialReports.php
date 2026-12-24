<?php

namespace App\Console\Commands;

use App\Models\FinancialReport;
use App\Support\Finance\Reports\ReportRunner;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('finance:run-reports')]
#[Description('Create the scheduled finance reports that are due (PDF, paperless, notification)')]
class RunFinancialReports extends Command
{
    public function handle(ReportRunner $runner): int
    {
        $created = 0;

        FinancialReport::query()->whereNotNull('next_run_at')->where('next_run_at', '<=', now())->with('user')->orderBy('next_run_at')->get()
            ->each(function (FinancialReport $report) use ($runner, &$created) {
                // The next date first: whatever happens now, the report is not created again and again.
                $report->update(['next_run_at' => $report->nextRunAfter(now())]);
                $created += $runner->run($report, scheduled: true)->path !== null ? 1 : 0;
            });

        $this->info("Finance reports created: {$created}");

        return self::SUCCESS;
    }
}
