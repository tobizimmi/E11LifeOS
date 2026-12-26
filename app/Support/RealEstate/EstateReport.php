<?php

namespace App\Support\RealEstate;

use App\Models\ExternalLink;
use App\Models\RealEstate;
use App\Models\RealEstateInvoice;
use App\Models\RealEstateTenant;
use App\Models\RealEstateUnit;
use App\Models\User;
use App\Support\Paperless\PaperlessClient;
use App\Support\PdfTheme;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use ZipArchive;

/**
 * The year of a property on paper: a report as PDF and all receipts as one ZIP for the tax adviser.
 */
class EstateReport
{
    // ── Report ───────────────────────────────────────────────────────────

    /**
     * @return array<string, mixed>
     */
    public static function data(RealEstate $realEstate, int $year): array
    {
        $ledger = EstateLedger::for($realEstate, $year);
        $sum = fn (string $kind): float => round(array_sum(array_column(array_filter($ledger['rows'], fn (array $row): bool => $row['kind'] === $kind), 'amount')), 2);
        $rent = $realEstate->rentalShare() > 0 ? RentalAccounting::rentOverview($realEstate, $year) : null;
        $utilities = AnnexV::utilities($realEstate, $year);
        $cold = round($sum('rent') - $utilities, 2);
        $until = Carbon::create($year, 12, 31)->min(today());
        $recoverable = $until->year === $year ? RunningCosts::paidBetween($realEstate, Carbon::create($year, 1, 1), $until)['recoverable'] : 0.0;
        $own = round(-$sum('running') - $sum('upkeep') - $recoverable, 2);
        $invested = RealEstatePlan::summary($realEstate)['expected_total'];

        return [
            'realEstate' => $realEstate, 'year' => $year, 'ledger' => $ledger, 'sums' => array_map($sum, array_combine(array_keys(EstateLedger::kinds()), array_keys(EstateLedger::kinds()))),
            'cold' => $cold, 'utilities' => $utilities, 'own' => $own,
            'gross_yield' => $realEstate->purchase_price > 0 && $cold > 0 ? round($cold / $realEstate->purchase_price * 100, 2) : null,
            'net_yield' => $invested > 0 && $cold > 0 ? round(($cold - $own) / $invested * 100, 2) : null,
            'rent' => $rent, 'vacancy' => self::vacancy($realEstate, $year),
            'debt' => round((float) $realEstate->loans->sum(fn ($loan): float => $loan->balance($until)), 2),
            'tax' => RealEstateTax::forYear($realEstate, $year)['rental'],
            'until' => $until,
        ];
    }

    public static function pdf(RealEstate $realEstate, int $year): string
    {
        return PdfTheme::render(view('real-estate.pdf.year-report', self::data($realEstate, $year))->render(), $realEstate->household_id, footer: false, pageNumbers: true);
    }

    /**
     * Days without a tenant per flat, counted from the first letting.
     *
     * @return list<array{unit: string, days: int}>
     */
    public static function vacancy(RealEstate $realEstate, int $year): array
    {
        $rows = [];
        $end = Carbon::create($year, 12, 31)->min(today());

        foreach ($realEstate->units()->where('kind', '!=', RealEstateUnit::OWN)->with('tenants')->get() as $unit) {
            $first = $unit->tenants->min('move_in_on');
            $start = $first ? Carbon::create($year, 1, 1)->max($first) : null;

            if ($start === null || $start->gt($end)) {
                continue;
            }

            $let = $unit->tenants->sum(fn (RealEstateTenant $tenant): int => $tenant->daysIn($start, $end));
            $rows[] = ['unit' => $unit->name, 'days' => max(0, (int) $start->diffInDays($end) + 1 - $let)];
        }

        return $rows;
    }

    // ── Receipts ─────────────────────────────────────────────────────────

    /**
     * All receipts of the invoices of a year with a list; the path of a temporary file.
     */
    public static function archive(RealEstate $realEstate, int $year, User $user): string
    {
        $path = (string) tempnam(sys_get_temp_dir(), 'receipts');
        $zip = new ZipArchive;
        abort_unless($zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE) === true, 500);
        $list = fopen('php://temp', 'r+');
        fwrite($list, "\u{FEFF}");
        fputcsv($list, [__('Date'), __('Vendor'), __('Invoice number'), __('Amount (€)'), __('Paid on'), __('Tax treatment'), __('Files')], ';', '"', '');
        $used = [];
        $invoices = $realEstate->invoices()->with('budgetItem')->reorder()->orderBy('invoice_date')->orderBy('id')->get()
            ->filter(fn (RealEstateInvoice $invoice): bool => $invoice->invoice_date->year === $year || $invoice->paid_on?->year === $year);
        $links = ExternalLink::where('household_id', $realEstate->household_id)->where('linkable_type', 'real_estate_invoice')->whereIn('linkable_id', $invoices->pluck('id'))->orderBy('id')->get()->groupBy('linkable_id');

        foreach ($invoices as $invoice) {
            $name = $invoice->invoice_date->format('Y-m-d').' '.(Str::slug($invoice->vendor, '-', 'de') ?: 'rechnung');
            $files = [];

            foreach (self::contents($invoice, $links->get($invoice->id)?->all() ?? [], $user) as [$title, $content, $extension]) {
                if ($content === null) {
                    $files[] = __(':title (could not be fetched)', ['title' => $title]);

                    continue;
                }

                $file = $name.'.'.$extension;

                for ($number = 2; isset($used[$file]); $number++) {
                    $file = $name.' '.$number.'.'.$extension;
                }

                $used[$file] = true;
                $zip->addFromString($file, $content);
                $files[] = $file;
            }

            fputcsv($list, [$invoice->invoice_date->format('d.m.Y'), EstateLedger::safe((string) $invoice->vendor), EstateLedger::safe((string) $invoice->number), number_format($invoice->amount, 2, ',', ''), $invoice->paid_on?->format('d.m.Y') ?? '', RealEstateInvoice::taxTreatmentLabels()[RealEstateTax::treatment($invoice)], EstateLedger::safe(implode(', ', $files) ?: __('none'))], ';', '"', '');
        }

        rewind($list);
        $zip->addFromString(__('Invoices').' '.$year.'.csv', (string) stream_get_contents($list));
        $zip->close();

        return $path;
    }

    /**
     * @param  array<int, ExternalLink>  $links
     * @return iterable<array{0: string, 1: ?string, 2: string}> title, content and extension
     */
    private static function contents(RealEstateInvoice $invoice, array $links, User $user): iterable
    {
        $disk = Storage::disk(RealEstateInvoice::RECEIPT_DISK);

        if ($invoice->receipt_path) {
            yield [(string) $invoice->receipt_name, $disk->exists($invoice->receipt_path) ? $disk->get($invoice->receipt_path) : null, self::extension((string) $invoice->receipt_name, $invoice->receipt_mime)];
        }

        foreach ($links as $link) {
            if ($link->kind === ExternalLink::FILE && $link->path) {
                yield [(string) $link->title, Storage::disk(ExternalLink::DISK)->exists($link->path) ? Storage::disk(ExternalLink::DISK)->get($link->path) : null, self::extension((string) $link->title, $link->mime_type)];
            } elseif ($link->kind === ExternalLink::PAPERLESS && $link->paperless_document_id && $link->paperlessInstance) {
                $response = rescue(fn (): Response => PaperlessClient::for($link->paperlessInstance, $user)->file($link->paperless_document_id, 'download'), null, false);
                yield [(string) $link->title, $response?->successful() ? $response->body() : null, self::extension('', $response?->header('Content-Type'))];
            }
        }
    }

    private static function extension(string $name, ?string $mime): string
    {
        $known = strtolower(pathinfo($name, PATHINFO_EXTENSION));

        return preg_match('/^[a-z0-9]{2,5}$/', $known) ? $known : match (strtok((string) $mime, ';')) {
            'image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp', 'image/heic' => 'heic', default => 'pdf',
        };
    }
}
