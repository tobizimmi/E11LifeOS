<?php

namespace App\Http\Controllers;

use App\Models\RealEstate;
use App\Support\RealEstate\EstateLedger;
use App\Support\RealEstate\EstateReport;
use App\Support\RealEstate\TradesFile;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * The year of a property as files: report (PDF), all movements (CSV) and the receipts (ZIP).
 * Used by the web app and, with a token, by the mobile app.
 */
class RealEstateYearController extends Controller
{
    public function report(Request $request, int $realEstate, int $year): Response
    {
        $property = $this->find($request, $realEstate, $year);

        return response(EstateReport::pdf($property, $year), 200, ['Content-Type' => 'application/pdf', 'Content-Disposition' => 'inline; filename="jahresbericht-'.$year.'-'.Str::slug($property->name).'.pdf"', 'Cache-Control' => 'private, no-store']);
    }

    public function csv(Request $request, int $realEstate, int $year): Response
    {
        $property = $this->find($request, $realEstate, $year);

        return response(EstateLedger::csv($property, $year), 200, ['Content-Type' => 'text/csv; charset=UTF-8', 'Content-Disposition' => 'attachment; filename="objektkonto-'.$year.'-'.Str::slug($property->name).'.csv"', 'Cache-Control' => 'private, no-store']);
    }

    /**
     * The trades with budget and invoices, not bound to a year.
     */
    public function trades(Request $request, int $realEstate): Response
    {
        $property = $this->find($request, $realEstate, (int) now()->year);

        return response(TradesFile::csv($property), 200, ['Content-Type' => 'text/csv; charset=UTF-8', 'Content-Disposition' => 'attachment; filename="gewerke-'.Str::slug($property->name).'.csv"', 'Cache-Control' => 'private, no-store']);
    }

    public function zip(Request $request, int $realEstate, int $year): BinaryFileResponse
    {
        $property = $this->find($request, $realEstate, $year);

        return response()->download(EstateReport::archive($property, $year, $request->user()), 'belege-'.$year.'-'.Str::slug($property->name).'.zip', ['Content-Type' => 'application/zip'])->deleteFileAfterSend();
    }

    private function find(Request $request, int $id, int $year): RealEstate
    {
        abort_unless($year >= 1990 && $year <= 2100, 404);
        $user = $request->user();

        return RealEstate::query()->visibleTo($user, (int) $user->currentHousehold()?->id)->find($id) ?? abort(404);
    }
}
