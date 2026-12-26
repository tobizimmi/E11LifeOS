<?php

namespace App\Support\RealEstate;

use App\Models\RealEstate;
use App\Models\RealEstateApplicant;
use App\Models\RealEstateHandover;
use App\Models\RealEstateRentChange;
use App\Models\RealEstateTenant;
use App\Models\RealEstateUtilityStatement;
use App\Support\PdfTheme;
use App\Support\QrCode;

/**
 * PDFs for letting: residential lease (draft to review), utility statement per tenant, the
 * self-disclosure of an applicant (filled in or blank for viewings), index rent increase,
 * payment reminder, handover protocol, the letters of a tenancy (rent change, deposit, notice, move-in) and the notice with the QR code of the time clock.
 */
class RentalPdf
{
    public static function lease(RealEstateTenant $tenant): string
    {
        return self::render(view('real-estate.pdf.lease', [
            'tenant' => $tenant,
            'realEstate' => $tenant->realEstate,
            'texts' => LeaseTexts::forTenant($tenant),
        ])->render());
    }

    /**
     * The letter to a rent change (request, declaration or agreement).
     */
    public static function rentChange(RealEstateRentChange $change): string
    {
        // An index rent has its own letter with both index values.
        abort_if($change->kind === RealEstateRentChange::INDEX, 404);

        return self::letter('rent-increase', $change->tenant, ['change' => $change]);
    }

    public static function deposit(RealEstateTenant $tenant): string
    {
        return self::letter('deposit', $tenant, ['settlement' => $tenant->depositSettlement ?? abort(404)]);
    }

    /**
     * Confirms the tenant's notice or the end both agreed on.
     */
    public static function noticeConfirmation(RealEstateTenant $tenant): string
    {
        abort_if($tenant->notice_received_on === null || $tenant->move_out_on === null || $tenant->notice_by === 'landlord', 404);

        return self::letter('notice-confirmation', $tenant);
    }

    /**
     * Confirmation of the move-in for the registration office (§ 19 BMG).
     */
    public static function housingConfirmation(RealEstateTenant $tenant): string
    {
        return self::letter('housing-confirmation', $tenant);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private static function letter(string $view, RealEstateTenant $tenant, array $data = []): string
    {
        return self::render(view('real-estate.pdf.'.$view, ['tenant' => $tenant, 'realEstate' => $tenant->realEstate] + $data)->render());
    }

    public static function utilityStatement(RealEstateUtilityStatement $statement, RealEstateTenant $tenant): string
    {
        $result = RentalAccounting::utilityStatement($statement);
        $row = collect($result['tenants'])->first(fn (array $row) => $row['tenant']->id === $tenant->id);
        abort_if($row === null, 404);

        return self::render(view('real-estate.pdf.utility-statement', [
            'statement' => $statement,
            'realEstate' => $statement->realEstate,
            'row' => $row,
            'periodDays' => $result['period_days'],
            'co2' => $result['co2'],
        ])->render());
    }

    /**
     * The tenant's part of labour costs for the tax return (§ 35a EStG), after the model of the tax authorities.
     */
    public static function laborCertificate(RealEstateUtilityStatement $statement, RealEstateTenant $tenant): string
    {
        $result = RentalAccounting::utilityStatement($statement);
        $row = collect($result['tenants'])->first(fn (array $row) => $row['tenant']->id === $tenant->id);
        abort_if($row === null || $row['labor_lines'] === [], 404);

        return self::letter('labor-certificate', $tenant, ['statement' => $statement, 'row' => $row]);
    }

    public static function selfDisclosure(RealEstate $realEstate, ?RealEstateApplicant $applicant = null): string
    {
        return self::render(view('real-estate.pdf.self-disclosure', [
            'realEstate' => $realEstate,
            'applicant' => $applicant,
        ])->render());
    }

    /**
     * Rent increase letter for an index rent with the new cold rent and when it applies.
     */
    public static function indexRent(RealEstateTenant $tenant, float $currentIndex, ?string $currentMonth): string
    {
        $calculation = RentalAccounting::indexRent($tenant, $currentIndex);
        abort_if($calculation === null, 404);

        return self::render(view('real-estate.pdf.index-rent', [
            'tenant' => $tenant,
            'realEstate' => $tenant->realEstate,
            'calculation' => $calculation,
            'currentIndex' => $currentIndex,
            'currentMonth' => $currentMonth,
        ])->render());
    }

    /**
     * Payment reminder (level 1) or dunning letter (level 2) for the months still open in a year.
     */
    public static function dunning(RealEstateTenant $tenant, int $year, int $level): string
    {
        $months = RentalAccounting::openMonths($tenant, $year);
        abort_if($months === [], 404);

        return self::render(view('real-estate.pdf.dunning', [
            'tenant' => $tenant,
            'realEstate' => $tenant->realEstate,
            'months' => $months,
            'year' => $year,
            'level' => $level,
            'deadline' => today()->addDays(14),
        ])->render());
    }

    public static function handover(RealEstateHandover $handover): string
    {
        return self::render(view('real-estate.pdf.handover', [
            'handover' => $handover,
            'realEstate' => $handover->realEstate,
            'photos' => $handover->photoDataUris(),
        ])->render());
    }

    /**
     * A page with the QR code of the time clock for the building site.
     */
    public static function clockPoster(RealEstate $realEstate): string
    {
        $token = $realEstate->getAttribute('clock_token');
        abort_if(! is_string($token) || $token === '', 404);
        $url = route('real-estate.clock', ['token' => $token]);

        return self::render(view('real-estate.pdf.clock-poster', [
            'realEstate' => $realEstate,
            'qr' => 'data:image/svg+xml;base64,'.base64_encode(self::qrForPdf($url)),
        ])->render());
    }

    /**
     * The PDF renderer ignores the viewBox of an SVG, so this QR code is drawn in its real size, one bar per run.
     */
    private static function qrForPdf(string $text): string
    {
        $matrix = QrCode::matrix($text);
        $module = 10;
        $width = (count($matrix) + 2) * $module;
        $path = '';

        foreach ($matrix as $y => $row) {
            $line = implode('', array_map(fn (bool $dark) => $dark ? '1' : '0', $row));
            preg_match_all('/1+/', $line, $runs, PREG_OFFSET_CAPTURE);

            foreach ($runs[0] as [$run, $x]) {
                $length = strlen($run) * $module;
                $path .= 'M'.(($x + 1) * $module).' '.(($y + 1) * $module)."h{$length}v{$module}h-{$length}z";
            }
        }

        return '<svg xmlns="http://www.w3.org/2000/svg" width="'.$width.'" height="'.$width.'"><path d="'.$path.'" fill="#000"/></svg>';
    }

    private static function render(string $html): string
    {
        $pdf = PdfTheme::render($html, footer: false);

        return $pdf;
    }
}
