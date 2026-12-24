<?php

namespace App\Http\Controllers;

use App\Models\TaxReturn;
use App\Support\Tax\TaxReturnData;
use App\Support\Tax\TaxReturnPdf;
use App\Support\Tax\TaxReturnResult;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * The member's own tax return as PDF: official forms, overview for ELSTER or the business declaration.
 */
class TaxReturnPdfController extends Controller
{
    public function __invoke(Request $request, int $year, string $kind): Response
    {
        $return = TaxReturn::where('user_id', $request->user()->id)->where('year', $year)->firstOrFail();
        $data = TaxReturnData::for($return);
        $fields = $data->fields();
        $result = TaxReturnResult::calculate($return, $fields);
        abort_if($kind === 'forms' && ! TaxReturnPdf::hasForms($year), 404);
        abort_if($kind === 'business' && $data->business === null, 404);

        $pdf = match ($kind) {
            'forms' => TaxReturnPdf::forms($return, $data, $fields, $result),
            'business' => TaxReturnPdf::business($return, $data->business),
            default => TaxReturnPdf::overview($return, $data, $fields, $result),
        };
        $name = ['forms' => 'steuererklaerung', 'overview' => 'steueruebersicht', 'business' => 'unternehmen'][$kind].'-'.$year.'.pdf';

        return response($pdf, 200, ['Content-Type' => 'application/pdf', 'Content-Disposition' => 'inline; filename="'.$name.'"', 'Cache-Control' => 'private, no-store']);
    }
}
