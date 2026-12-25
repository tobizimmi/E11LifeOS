<?php

namespace App\Support\Tax;

use App\Models\RealEstateAsset;
use App\Models\TaxReturn;
use App\Support\RealEstate\BuildingDepreciation;
use Dompdf\Dompdf;
use Dompdf\Options;
use Illuminate\Support\Carbon;

/**
 * PDFs of the tax return: the filled-in official forms of 2025 (drawn over the pages in
 * resources/tax-forms) and an overview by annex, line and code for typing it into ELSTER.
 */
class TaxReturnPdf
{
    /** @var list<array{image: string, texts: list<array{x: float, y: float, w: float, h: float, text: string, align: string, size: float}>}> */
    private array $pages = [];

    /** @var array<string, array<string, array<string, array{0: float, 1: float, 2: float, 3: float}>>> */
    private array $positions;

    /**
     * @param  array<string, array<string, mixed>>  $fields
     * @param  array<string, mixed>  $result
     */
    private function __construct(private readonly TaxReturn $return, private readonly TaxReturnData $data, private readonly array $fields, private readonly array $result)
    {
        $this->positions = json_decode((string) file_get_contents(self::path('fields.json')), true);
    }

    private static function path(string $file): string
    {
        return resource_path('tax-forms/'.TaxParameters::FORM_YEAR.'/'.$file);
    }

    public static function hasForms(int $year): bool
    {
        return $year === TaxParameters::FORM_YEAR;
    }

    /**
     * The official forms with everything filled in.
     *
     * @param  array<string, array<string, mixed>>  $fields
     * @param  array<string, mixed>  $result
     */
    public static function forms(TaxReturn $return, TaxReturnData $data, array $fields, array $result): string
    {
        $pdf = new self($return, $data, $fields, $result);
        $pdf->build();

        return self::render(view('tax.forms-pdf', ['pages' => $pdf->pages])->render());
    }

    /**
     * @param  array<string, array<string, mixed>>  $fields
     * @param  array<string, mixed>  $result
     */
    public static function overview(TaxReturn $return, TaxReturnData $data, array $fields, array $result): string
    {
        return self::render(view('tax.overview-pdf', [
            'return' => $return,
            'data' => $data,
            'fields' => collect($fields)->filter(fn (array $field) => abs($field['value']) >= 0.005 && ($field['section'] !== 'kap' || $return->personal('kap')))->groupBy('section', true),
            'sections' => TaxReturnFields::sections(),
            'result' => $result,
        ])->render());
    }

    /**
     * @param  array<string, mixed>  $business
     */
    public static function business(TaxReturn $return, array $business): string
    {
        return self::render(view('tax.business-pdf', ['return' => $return, 'business' => $business])->render());
    }

    private static function render(string $html): string
    {
        $dompdf = new Dompdf((new Options)->setIsRemoteEnabled(false)->setDefaultFont('DejaVu Sans'));
        $dompdf->loadHtml($html, 'UTF-8');
        $dompdf->setPaper('A4');
        $dompdf->render();

        return (string) $dompdf->output();
    }

    private function value(string $key): float
    {
        return (float) ($this->fields[$key]['value'] ?? 0);
    }

    private function hasSection(string $pattern): bool
    {
        foreach ($this->fields as $key => $field) {
            if (abs($field['value']) >= 0.005 && preg_match($pattern, $key)) {
                return true;
            }
        }

        return false;
    }

    private function build(): void
    {
        $this->mainForm();

        foreach ($this->return->isJoint() ? ['', '_b'] : [''] as $suffix) {
            if ($this->value('n.gross'.$suffix) > 0) {
                $this->employment($suffix);
            }
        }

        if ($this->hasSection('/^vor\./')) {
            $this->form('vor', $this->header() + $this->amounts('vor.'));
        }

        if ($this->hasSection('/^sa\./')) {
            $this->form('sa', $this->header() + $this->amounts('sa.'));
        }

        if ($this->hasSection('/^haa\./')) {
            $labour = $this->money($this->value('haa.craft_labour'));
            $this->form('haa', $this->header() + $this->amounts('haa.') + array_filter([
                'services_name' => $this->value('haa.services') > 0 ? 'Haushaltsnahe Dienstleistungen lt. Aufstellung' : '',
                'minijob_name' => $this->value('haa.minijob') > 0 ? 'Haushaltshilfe' : '',
                'craft_name' => $labour !== '' ? 'Handwerkerleistungen lt. Aufstellung' : '',
                'craft_labour_1' => $labour,
            ]));
        }

        if ($this->hasSection('/^agb\./')) {
            $this->form('agb', $this->header() + ['medical_name' => 'Krankheitskosten lt. Aufstellung', 'medical' => $this->money($this->value('agb.medical')), 'medical_refund' => $this->money($this->value('agb.medical_refund'), true)]);
        }

        foreach ($this->return->children() as $index => $child) {
            $this->child($index, $child);
        }

        $number = 0;

        foreach ($this->data->properties as $id => $property) {
            $this->letting($id, ++$number);
        }

        foreach ($this->data->energyProperties as $id => $property) {
            $this->form('energie', $this->header() + $this->amounts('energie.'.$id.'.') + [
                'street' => (string) $property->street, 'city' => trim($property->postal_code.' '.$property->city), 'built' => (string) $property->construction_year,
                'area' => $property->living_area ? $this->number((float) $property->living_area) : '', 'own_area' => $property->living_area ? $this->number($property->living_area * (1 - $property->rentalShare() / 100)) : '',
                'funded' => '2',
            ]);
        }

        if ($this->return->personal('kap')) {
            $this->form('kap', $this->header() + $this->amounts('kap.') + ['est' => 'X', 'person_a' => 'X', 'check' => '1']);
        }
    }

    private function mainForm(): void
    {
        $r = $this->return;
        $joint = $r->isJoint();
        [$street, $number] = preg_match('/^(.*?)\s+(\d+\s*[a-zA-Z]?)$/u', trim((string) $r->personal('street')), $match) ? [$match[1], $match[2]] : [(string) $r->personal('street'), ''];

        $this->form('est1a', array_filter([
            'kind' => 'X',
            'tax_number' => (string) $r->personal('tax_number'),
            'office' => (string) $r->personal('office'),
            'phone' => (string) $r->personal('phone'),
            'id' => (string) $r->personal('tax_id'),
            'birth' => $this->date($r->personal('birth')),
            'name' => (string) $r->personal('name'),
            'first' => (string) $r->personal('first'),
            'job' => (string) $r->personal('job'),
            'religion' => (string) $r->personal('religion', 'VD'),
            'street' => $street,
            'number' => $number,
            'zip' => (string) $r->personal('zip'),
            'city' => (string) $r->personal('city'),
            'married' => $joint ? $this->date($r->personal('married')) : '',
            'joint' => $joint ? 'X' : '',
            'replacement' => $this->value('pay.replacement') > 0 ? $this->money($this->value('pay.replacement')) : '',
            'b_id' => $joint ? (string) $r->personal('b_tax_id') : '',
            'b_birth' => $joint ? $this->date($r->personal('b_birth')) : '',
            'b_name' => $joint ? (string) ($r->personal('b_name') ?: $r->personal('name')) : '',
            'b_first' => $joint ? (string) $r->personal('b_first') : '',
            'b_job' => $joint ? (string) $r->personal('b_job') : '',
            'b_religion' => $joint ? (string) $r->personal('b_religion', 'VD') : '',
            'iban' => preg_replace('/^DE/', '', strtoupper(str_replace(' ', '', (string) $r->personal('iban')))),
            'holder' => filled($r->personal('iban')) ? 'X' : '',
        ], fn (?string $value) => filled($value)));
    }

    private function employment(string $suffix): void
    {
        $partner = $suffix === '_b';
        $km = $this->value('n.commute_km'.$suffix);
        $days = $this->value('n.commute_days'.$suffix);
        $texts = $this->header($partner) + [$partner ? 'person_b' : 'person_a' => 'X'];

        foreach ($this->fields as $key => $field) {
            if ($field['section'] === 'n' && str_ends_with($key, '_b') === $partner && $field['pdf'] !== '') {
                $texts[$field['pdf']] = $this->format($field);
            }
        }

        if ($days > 0 && $km > 0) {
            $texts += [
                'place_kind' => '1', 'place' => (string) $this->return->personal($partner ? 'b_workplace' : 'workplace'), 'week' => '5',
                'from' => '01.01.', 'to' => '31.12.', 'commute_car' => $this->return->personal('commute', 'car') === 'car' ? $this->number(floor($km)) : '',
                'commute_other' => $this->return->personal('commute', 'car') === 'car' ? '' : $this->number(floor($km)),
            ];
        }

        $texts += array_filter([
            'equipment_name' => $this->value('n.equipment'.$suffix) > 0 ? 'Arbeitsmittel lt. Aufstellung' : '',
            'equipment_1' => $this->money($this->value('n.equipment'.$suffix)),
            'union_name' => $this->value('n.union'.$suffix) > 0 ? 'Berufsverband' : '',
            'training_name' => $this->value('n.training'.$suffix) > 0 ? 'Fortbildung lt. Aufstellung' : '',
            'other_name' => $this->value('n.other'.$suffix) > 0 ? 'Weitere Werbungskosten lt. Aufstellung' : '',
            'other_1' => $this->money($this->value('n.other'.$suffix)),
            'travel_1' => $this->money($this->value('n.travel'.$suffix)),
        ]);
        $this->form('n', $texts);
    }

    /**
     * @param  array{first: string, name: string, birth: string, id: string}  $child
     */
    private function child(int $index, array $child): void
    {
        $birth = rescue(fn () => $child['birth'] !== '' ? Carbon::parse($child['birth']) : null, null, false);
        $bornInYear = $birth && $birth->year === $this->return->year;
        $care = $this->value('kind.'.($index + 1).'.care');
        $from = $bornInYear ? $birth->format('d.m.') : '01.01.';

        $this->form('kind', $this->header() + $this->amounts('kind.'.($index + 1).'.') + array_filter([
            'index' => (string) ($index + 1), 'id' => $child['id'], 'child_first' => $child['first'], 'birth' => $birth?->format('d.m.Y') ?? '',
            'office' => (string) $this->return->personal('family_office'), 'from' => $from, 'to' => '31.12.',
            'relation' => '1', 'relation_b' => $this->return->isJoint() ? '1' : '',
            'care_name' => $care > 0 ? 'Kinderbetreuung lt. Bescheinigung' : '', 'care_from' => $care > 0 ? $from : '', 'care_to' => $care > 0 ? '31.12.' : '',
        ]));
    }

    private function letting(int $id, int $number): void
    {
        $property = $this->data->properties[$id];
        $sum = $this->result['rental'][$id] ?? ['income' => 0.0, 'costs' => 0.0, 'result' => 0.0];
        $value = fn (string $key): string => $this->money($this->value('v.'.$id.'.'.$key));
        $rate = BuildingDepreciation::rate($property);
        $items = $property->assets->where('kind', RealEstateAsset::ITEM)->filter(fn (RealEstateAsset $asset): bool => $asset->depreciationIn($this->return->year) > 0);

        $this->form('v', $this->header() + $this->amounts('v.'.$id.'.') + array_filter([
            'index' => (string) $number, 'street' => (string) $property->street, 'zip' => (string) $property->postal_code, 'city' => (string) $property->city,
            'contract' => Carbon::make($property->purchase_date)?->format('d.m.Y') ?? '', 'transfer' => Carbon::make($property->purchase_date)?->format('d.m.Y') ?? '',
            'holiday' => '2', 'short' => '2', 'family' => '2',
            'area' => $property->living_area ? $this->number((float) $property->living_area) : '',
            'own_area' => $property->living_area && $property->rentalShare() < 100 ? $this->number($property->living_area * (1 - $property->rentalShare() / 100)) : '',
            'unit' => 'Wohnung', 'unit_area' => $property->living_area ? $this->number($property->living_area * $property->rentalShare() / 100) : '',
            'rent_1' => $value('rent'), 'income' => $this->money($sum['income'], true),
            'afa_kind' => $value('afa') !== '' ? ($property->depreciation_method === 'degressive' ? '2' : '1') : '', 'afa_rate' => $value('afa') !== '' ? number_format($rate, 1, ',', '') : '', 'afa_1' => $value('afa'),
            'bank' => $value('interest') !== '' ? (string) $property->loans->pluck('lender')->filter()->unique()->take(2)->implode(', ') : '', 'interest_1' => $value('interest'),
            'shared_1' => $value('shared'), 'unshared_1' => $value('unshared'), 'other_1' => $value('other'),
            'afa_items_name' => $value('afa_items') !== '' ? $items->map(fn (RealEstateAsset $asset): string => $asset->label.' '.$asset->acquired_on->format('m/Y'))->implode(', ') : '',
            'spread_part' => $value('spread_0'), ...collect(['grants', 'afa_special', 'afa_monument', 'afa_items', 'financing', 'annuities', 'spread_0', 'spread_1', 'spread_2', 'spread_3', 'spread_4'])->mapWithKeys(fn (string $key): array => [$key.'_in' => $value($key)])->all(),
            'costs' => $this->money($sum['costs'], true), 'result' => $this->money($sum['result'], true), 'result_a' => $this->money($sum['result'], true),
        ], filled(...)));
    }

    /**
     * @return array<string, string>
     */
    private function header(bool $partner = false): array
    {
        return array_filter([
            'name' => (string) ($partner ? ($this->return->personal('b_name') ?: $this->return->personal('name')) : $this->return->personal('name')),
            'first' => (string) $this->return->personal($partner ? 'b_first' : 'first'),
            'tax_number' => (string) $this->return->personal('tax_number'),
        ]);
    }

    /**
     * The formatted figures of all fields whose key starts with the prefix, by place on the form.
     *
     * @return array<string, string>
     */
    private function amounts(string $prefix): array
    {
        $texts = [];

        foreach ($this->fields as $key => $field) {
            if (str_starts_with($key, $prefix) && $field['pdf'] !== '') {
                $texts[$field['pdf']] = $this->format($field);
            }
        }

        return array_filter($texts, fn (string $text) => $text !== '');
    }

    /**
     * @param  array<string, mixed>  $field
     */
    private function format(array $field): string
    {
        if (abs($field['value']) < 0.005) {
            return '';
        }

        return match ($field['type']) {
            'cents' => number_format($field['value'], 2, ',', '.'),
            'days', 'km' => $this->number(floor($field['value'])),
            'percent' => $this->number(round($field['value'])),
            default => $this->money($field['value']),
        };
    }

    private function money(float $value, bool $evenZero = false): string
    {
        return abs($value) < 0.005 && ! $evenZero ? '' : number_format(round($value), 0, ',', '.');
    }

    private function number(float $value): string
    {
        return number_format($value, 0, ',', '');
    }

    private function date(mixed $value): string
    {
        return filled($value) ? (string) rescue(fn () => Carbon::parse((string) $value)->format('d.m.Y'), '', false) : '';
    }

    /**
     * Adds all pages of a form with the given texts at their places.
     *
     * @param  array<string, string>  $texts
     */
    private function form(string $form, array $texts): void
    {
        foreach ($this->positions[$form] as $page => $places) {
            $entries = [];

            foreach ($places as $key => [$x, $y, $w, $h]) {
                $text = trim($texts[$key] ?? '');

                if ($text === '') {
                    continue;
                }

                $isNumber = preg_match('/^-?[\d.,]+$/', $text) === 1 && $w < 160;
                // Long texts get smaller instead of running out of the box.
                $size = max(5.5, min(10, $w / max(1, mb_strlen($text)) * 1.75));
                $entries[] = ['x' => $x, 'y' => $y, 'w' => $w, 'h' => $h, 'text' => $text, 'align' => $w < 20 ? 'center' : ($isNumber ? 'right' : 'left'), 'size' => round($size, 1)];
            }

            $this->pages[] = ['image' => 'data:image/png;base64,'.base64_encode((string) file_get_contents(self::path($form.'-'.$page.'.png'))), 'texts' => $entries];
        }
    }
}
