<?php

namespace App\Http\Controllers;

use App\Models\OdysseyPlan;
use App\Support\PdfTheme;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Str;

/**
 * The member's three Odyssey plans as a PDF to keep, print or hand to someone.
 */
class OdysseyPlanPdfController extends Controller
{
    public function __invoke(Request $request): Response
    {
        $user = $request->user();
        $householdId = (int) $user->currentHousehold()?->id;

        $plans = OdysseyPlan::where('user_id', $user->id)->get()->keyBy('variant');

        $html = view('odyssey.plan', [
            'user' => $user,
            'variants' => OdysseyPlan::variants(),
            'gauges' => OdysseyPlan::gauges(),
            'gaugeMax' => OdysseyPlan::GAUGE_MAX,
            'years' => OdysseyPlan::YEARS,
            'questions' => OdysseyPlan::QUESTIONS,
            'plans' => collect(OdysseyPlan::VARIANTS)->mapWithKeys(fn (string $variant) => [$variant => $plans->get($variant)])->all(),
        ])->render();

        return response(PdfTheme::render($html, $householdId, footer: false), 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'inline; filename="'.(Str::slug(__('Odyssey plan').' '.$user->name, '-', 'de') ?: 'odyssey-plan').'.pdf"',
            'Cache-Control' => 'private, no-store',
        ]);
    }
}
