<?php

namespace App\Support\Finance\Reports;

use App\Models\BankAccount;
use App\Models\FinancialReport;
use App\Models\FinancialReportRun;
use App\Models\PaperlessInstance;
use App\Models\Portfolio;
use App\Models\User;
use App\Support\Finance\FinanceCategories;
use App\Support\Finance\FinanceScope;
use App\Support\Paperless\PaperlessUploader;
use App\Support\PdfTheme;
use App\Support\WebPush;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

/**
 * Creates a finance report as PDF, keeps it encrypted, files it in paperless and tells the member.
 */
class ReportRunner
{
    /** PDFs kept per report; older ones are removed. */
    public const KEEP = 36;

    public function __construct(private ReportBuilder $builder, private PaperlessUploader $uploader, private WebPush $push) {}

    /**
     * The report as HTML body and its data, also used for the preview in the app.
     *
     * @return array{title: string, subtitle: string, from: Carbon, to: Carbon, sections: list<array<string, mixed>>}
     */
    public function data(FinancialReport $report, User $user): array
    {
        [$from, $to] = $report->range();
        $scope = $report->financeScope()->ownedBy($user);

        return [
            'title' => $report->name,
            'subtitle' => ReportPeriod::label($from, $to),
            'from' => $from,
            'to' => $to,
            'limits' => $this->limits($scope),
            'sections' => $this->builder->build($user, $report->household_id, $report->sections, $from, $to, $scope, (bool) ($report->options['compare'] ?? false)),
        ];
    }

    /**
     * What the report leaves out, in one line below the title (null: nothing).
     */
    private function limits(FinanceScope $scope): ?string
    {
        $labels = FinanceScope::groupLabels();
        $parts = array_filter([
            $scope->groups !== [] ? implode(', ', array_map(fn (string $group) => $labels[$group]['label'], $scope->groups)) : null,
            $scope->accountIds !== [] ? BankAccount::whereIn('id', $scope->accountIds)->orderBy('name')->pluck('name')->implode(', ') : null,
            $scope->portfolioIds !== [] ? Portfolio::whereIn('id', $scope->portfolioIds)->orderBy('name')->pluck('name')->implode(', ') : null,
            $scope->excludedCategories !== [] ? __('without :categories', ['categories' => implode(', ', array_map(fn (string $key) => FinanceCategories::label($key), $scope->excludedCategories))]) : null,
        ]);

        return $parts !== [] ? implode(' · ', $parts) : null;
    }

    public function pdf(FinancialReport $report, User $user): string
    {
        $html = view('finance.reports.pdf', ['report' => $report, 'user' => $user] + $this->data($report, $user))->render();

        return PdfTheme::render($html, $report->household_id);
    }

    /**
     * Creates the PDF and everything that follows. A failure is recorded as a run without a file.
     */
    public function run(FinancialReport $report, bool $scheduled = false): FinancialReportRun
    {
        $user = $report->user;
        [$from, $to] = $report->range();
        $title = mb_substr($report->name.' '.ReportPeriod::label($from, $to), 0, 255);
        $run = new FinancialReportRun(['financial_report_id' => $report->id, 'user_id' => $user->id, 'title' => $title, 'period_from' => $from, 'period_to' => $to, 'scheduled' => $scheduled]);

        try {
            $pdf = $this->as($user, fn (): string => $this->pdf($report, $user));
            $path = 'finance-reports/'.$user->id.'/'.Str::uuid()->toString().'.pdf';

            if (! Storage::disk(FinancialReportRun::DISK)->put($path, $pdf)) {
                throw new RuntimeException('The report could not be stored.');
            }

            $run->fill(['path' => $path, 'size' => strlen($pdf)]);
        } catch (Throwable $exception) {
            report($exception);
            $run->fill(['error' => class_basename($exception)])->save();
            $this->notify($report, $run);

            return $run;
        }

        if ($report->to_paperless) {
            $run->paperless_status = $this->file($report, $user, $title, $pdf);
        }

        $run->save();
        $report->update(['last_run_at' => now()]);
        $report->runs()->skip(self::KEEP)->take(100)->get()->each->delete();
        $this->notify($report, $run);

        return $run;
    }

    /**
     * Uploads the PDF; an unreachable paperless is tried again later by the scheduler.
     */
    private function file(FinancialReport $report, User $user, string $title, string $pdf): string
    {
        $instance = PaperlessInstance::query()->availableTo($user)->find($report->paperless_instance_id) ?? PaperlessInstance::defaultFor($user);

        if (! $instance) {
            return FinancialReportRun::FAILED;
        }

        $queued = $this->uploader->store($instance, $user, $report->household_id, $pdf, Str::slug($title).'.pdf', $title, array_map('intval', $report->paperless_tag_ids ?? []), $report->paperless_correspondent_id, $report->paperless_document_type_id);

        return $queued ? FinancialReportRun::QUEUED : FinancialReportRun::UPLOADED;
    }

    /**
     * Only for scheduled runs: whoever pressed the button sees the result anyway.
     */
    private function notify(FinancialReport $report, FinancialReportRun $run): void
    {
        if (! $run->scheduled || (! $report->notify && $run->path !== null)) {
            return;
        }

        $body = match (true) {
            $run->path === null => __('The report could not be created. Please try it by hand.'),
            $run->paperless_status === FinancialReportRun::UPLOADED => __('Created and filed in paperless.'),
            $run->paperless_status === FinancialReportRun::QUEUED => __('Created. paperless was not reachable, the upload follows automatically.'),
            $run->paperless_status === FinancialReportRun::FAILED => __('Created, but there is no paperless connection to file it.'),
            default => __('Created and ready to open.'),
        };

        rescue(fn () => $this->push->send($report->user, '📊 '.$run->title, $body, route('finance-reports.index')), report: true);
    }

    /**
     * Runs with the member signed in: categories and settings of the household are looked up by the session.
     */
    private function as(User $user, callable $callback): string
    {
        $before = Auth::user();

        if ($before?->is($user)) {
            return $callback();
        }

        Auth::setUser($user);
        FinanceCategories::flush();

        try {
            return $callback();
        } finally {
            $before ? Auth::setUser($before) : Auth::forgetUser();
            FinanceCategories::flush();
        }
    }
}
