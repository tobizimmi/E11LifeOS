<?php

namespace App\Http\Controllers;

use App\Models\FinancialReportRun;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Opens a created finance report of the signed-in user (with ?download=1 as a file).
 */
class FinancialReportDownloadController extends Controller
{
    public function __invoke(Request $request, int $run): StreamedResponse
    {
        $report = FinancialReportRun::where('user_id', $request->user()->id)->find($run) ?? abort(404);
        abort_unless($report->path && Storage::disk(FinancialReportRun::DISK)->exists($report->path), 404);

        return Storage::disk(FinancialReportRun::DISK)->response($report->path, (Str::slug($report->title) ?: 'report').'.pdf', [
            'Content-Type' => 'application/pdf',
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'private, no-store',
        ], $request->boolean('download') ? 'attachment' : 'inline');
    }
}
