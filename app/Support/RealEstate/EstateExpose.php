<?php

namespace App\Support\RealEstate;

use App\Models\RealEstate;
use App\Models\RealEstatePhoto;
use App\Models\RealEstateUnit;
use App\Models\User;
use App\Support\PdfTheme;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Intervention\Image\Drivers\Gd\Driver;
use Intervention\Image\ImageManager;

/**
 * The exposé of a property as PDF, with own texts, figures and pictures: to let a flat, to sell, or
 * to show a bank what is planned. Each purpose is saved on its own.
 */
class EstateExpose
{
    public const RENT = 'rent';

    public const SALE = 'sale';

    public const BANK = 'bank';

    public const PURPOSES = [self::RENT, self::SALE, self::BANK];

    public const MAX_PHOTOS = 24;

    public const ENERGY_TYPES = ['demand', 'consumption', 'exempt'];

    public const ENERGY_CLASSES = ['A+', 'A', 'B', 'C', 'D', 'E', 'F', 'G', 'H'];

    private const TEXTS = ['headline', 'location', 'description', 'equipment', 'plan', 'other', 'available_from', 'contact_name', 'contact_phone', 'contact_email', 'energy_type', 'energy_class', 'energy_carrier'];

    private const NUMBERS = ['price', 'utilities', 'deposit', 'energy_value'];

    /**
     * What stays the same for every purpose.
     */
    private const SHARED = ['location', 'equipment', 'contact_name', 'contact_phone', 'contact_email', 'energy_type', 'energy_class', 'energy_carrier', 'energy_value', 'show_address'];

    /**
     * @return array<string, string>
     */
    public static function purposeLabels(): array
    {
        return [self::RENT => __('For letting'), self::SALE => __('For selling'), self::BANK => __('For the bank')];
    }

    /**
     * @return array<string, string>
     */
    public static function energyLabels(): array
    {
        return ['demand' => __('Demand certificate'), 'consumption' => __('Consumption certificate'), 'exempt' => __('Not needed (e.g. listed building)')];
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    public static function rules(RealEstate $realEstate, string $prefix = ''): array
    {
        $text = ['nullable', 'string', 'max:4000'];

        return [
            $prefix.'unit_id' => ['nullable', 'integer', Rule::exists('real_estate_units', 'id')->where('real_estate_id', $realEstate->id)],
            $prefix.'headline' => ['nullable', 'string', 'max:120'],
            $prefix.'location' => $text, $prefix.'description' => $text, $prefix.'equipment' => $text, $prefix.'plan' => $text, $prefix.'other' => $text,
            $prefix.'price' => ['nullable', 'numeric', 'min:0', 'max:999999999'],
            $prefix.'utilities' => ['nullable', 'numeric', 'min:0', 'max:100000'],
            $prefix.'deposit' => ['nullable', 'numeric', 'min:0', 'max:1000000'],
            $prefix.'available_from' => ['nullable', 'date'],
            $prefix.'contact_name' => ['nullable', 'string', 'max:120'],
            $prefix.'contact_phone' => ['nullable', 'string', 'max:60'],
            $prefix.'contact_email' => ['nullable', 'email', 'max:200'],
            $prefix.'energy_type' => ['nullable', Rule::in(self::ENERGY_TYPES)],
            $prefix.'energy_class' => ['nullable', Rule::in(self::ENERGY_CLASSES)],
            $prefix.'energy_carrier' => ['nullable', 'string', 'max:120'],
            $prefix.'energy_value' => ['nullable', 'numeric', 'min:0', 'max:2000'],
            $prefix.'show_address' => ['boolean'],
            $prefix.'compare' => ['boolean'],
            $prefix.'photos' => ['array', 'max:'.self::MAX_PHOTOS],
            $prefix.'photos.*' => ['integer'],
        ];
    }

    /**
     * What is saved for a purpose, otherwise what the property tells.
     *
     * @return array<string, mixed>
     */
    public static function inputs(RealEstate $realEstate, string $purpose, User $user): array
    {
        $saved = $realEstate->expose ?? [];

        if (isset($saved[$purpose])) {
            return array_replace(self::blank(), $saved[$purpose]);
        }

        $shared = array_intersect_key(collect($saved)->first() ?? [], array_flip(self::SHARED));
        $unit = $purpose === self::RENT ? collect(Units::overview($realEstate)['units'])->firstWhere('status', 'vacant')['unit'] ?? $realEstate->units->first() : null;

        return array_replace(self::blank(), [
            'headline' => $realEstate->name, 'show_address' => $purpose === self::BANK, 'contact_name' => (string) ($realEstate->landlord_name ?: $user->name), 'contact_email' => $user->email,
            'unit_id' => $unit?->id, 'price' => $unit?->target_rent, 'deposit' => $unit?->target_rent ? $unit->target_rent * 3 : null,
        ], $shared, [
            'photos' => $realEstate->photos->where('starred', true)->take(self::MAX_PHOTOS)->pluck('id')->values()->all(),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private static function blank(): array
    {
        return array_fill_keys(self::TEXTS, '') + array_fill_keys(self::NUMBERS, null) + ['unit_id' => null, 'show_address' => false, 'compare' => true, 'photos' => []];
    }

    /**
     * @param  array<string, mixed>  $data  validated with {@see rules()}
     */
    public static function save(RealEstate $realEstate, string $purpose, array $data): void
    {
        $clean = self::blank();

        foreach (self::TEXTS as $key) {
            $clean[$key] = trim((string) ($data[$key] ?? ''));
        }

        foreach (self::NUMBERS as $key) {
            $clean[$key] = is_numeric($data[$key] ?? null) ? (float) $data[$key] : null;
        }

        $known = $realEstate->photos->pluck('id')->all();
        $clean['unit_id'] = ($data['unit_id'] ?? null) ? (int) $data['unit_id'] : null;
        $clean['show_address'] = (bool) ($data['show_address'] ?? false);
        $clean['compare'] = (bool) ($data['compare'] ?? false);
        $clean['photos'] = array_values(array_intersect(array_unique(array_map('intval', $data['photos'] ?? [])), $known));
        $realEstate->update(['expose' => [$purpose => $clean] + ($realEstate->expose ?? [])]);
    }

    /**
     * What an ad has to say by law but does not yet.
     *
     * @param  array<string, mixed>  $in
     * @return list<string>
     */
    public static function missing(RealEstate $realEstate, string $purpose, array $in): array
    {
        if ($purpose === self::BANK) {
            return array_values(array_filter([
                $realEstate->purchase_price ? null : __('Purchase price'),
                $realEstate->living_area ? null : __('Living area'),
                $in['plan'] === '' ? __('What you plan') : null,
            ]));
        }

        $energy = $in['energy_type'] === 'exempt' ? [] : [
            $in['energy_type'] === '' ? __('Type of energy certificate') : null,
            $in['energy_value'] === null ? __('Energy value') : null,
            $in['energy_carrier'] === '' ? __('Energy source of the heating') : null,
            $in['energy_class'] === '' ? __('Efficiency class') : null,
            $realEstate->construction_year ? null : __('Year of construction'),
        ];

        return array_values(array_filter([$in['price'] === null ? ($purpose === self::RENT ? __('Cold rent') : __('Purchase price')) : null, ...$energy]));
    }

    // ── PDF ──────────────────────────────────────────────────────────────

    public static function pdf(RealEstate $realEstate, string $purpose, User $user): string
    {
        $realEstate->loadMissing(['photos.unit', 'units', 'loans']);
        $in = self::inputs($realEstate, $purpose, $user);
        $unit = $purpose === self::RENT ? $realEstate->units->firstWhere('id', $in['unit_id']) : null;
        $photos = collect($in['photos'])->map(fn (int $id): ?RealEstatePhoto => $realEstate->photos->firstWhere('id', $id))->filter()->values();
        $cover = $realEstate->photos->firstWhere('is_cover', true) ?? $photos->first();
        $pairs = $in['compare'] && $purpose !== self::RENT ? array_slice(EstatePhotos::comparisons($realEstate), 0, 6) : [];
        $shown = collect($pairs)->flatMap(fn (array $pair): array => [$pair['before'][0]->id, $pair['after'][0]->id])->push($cover?->id)->all();

        $html = view('real-estate.pdf.expose', [
            'realEstate' => $realEstate, 'purpose' => $purpose, 'in' => $in, 'unit' => $unit,
            'facts' => self::facts($realEstate, $purpose, $in, $unit),
            'money' => $purpose === self::BANK ? self::money($realEstate) : null,
            'cover' => $cover ? self::image($cover, 1400) : null,
            'pairs' => array_map(fn (array $pair): array => ['title' => $pair['title'], 'before' => self::image($pair['before'][0]), 'after' => self::image($pair['after'][0])], $pairs),
            // No picture twice.
            'photos' => $photos->reject(fn (RealEstatePhoto $photo): bool => in_array($photo->id, $shown, true))->map(fn (RealEstatePhoto $photo): array => ['uri' => self::image($photo), 'caption' => $photo->place()])->filter(fn (array $photo): bool => $photo['uri'] !== null)->values()->all(),
        ])->render();

        return PdfTheme::render($html, $realEstate->household_id, footer: false, pageNumbers: true);
    }

    /**
     * @param  array<string, mixed>  $in
     * @return array<string, string>
     */
    private static function facts(RealEstate $realEstate, string $purpose, array $in, ?RealEstateUnit $unit): array
    {
        $euro = fn (float $value): string => number_format($value, 0, ',', '.').' €';
        $number = fn (float $value): string => rtrim(rtrim(number_format($value, 2, ',', '.'), '0'), ',');
        $area = $unit->area ?? $realEstate->living_area;
        $flats = $realEstate->units->where('kind', '!=', RealEstateUnit::PARKING)->count();
        $facts = [];

        if ($purpose === self::RENT) {
            $facts += array_filter([
                'Kaltmiete' => $in['price'] ? $euro($in['price']) : null,
                'Nebenkosten' => $in['utilities'] ? $euro($in['utilities']) : null,
                'Gesamtmiete' => $in['price'] && $in['utilities'] ? $euro($in['price'] + $in['utilities']) : null,
                'Kaution' => $in['deposit'] ? $euro($in['deposit']) : null,
                'Zimmer' => $unit?->rooms ? $number($unit->rooms) : null,
                'Etage' => $unit?->floor ?: null,
                'Frei ab' => $in['available_from'] ? Carbon::parse($in['available_from'])->format('d.m.Y') : null,
            ]);
        } elseif ($purpose === self::SALE) {
            $rent = EstateOutlook::starting($realEstate)['rent'];
            $facts += array_filter(['Kaufpreis' => $in['price'] ? $euro($in['price']) : null, 'Kaltmiete im Jahr' => $rent > 0 ? $euro($rent * 12) : null]);
        }

        return $facts + array_filter([
            'Wohnfläche' => $area ? $number($area).' m²' : null,
            'Grundstück' => $realEstate->plot_area && $purpose !== self::RENT ? $number($realEstate->plot_area).' m²' : null,
            'Wohnungen' => $flats > 1 && $purpose !== self::RENT ? (string) $flats : null,
            'Baujahr' => $realEstate->construction_year ? (string) $realEstate->construction_year : null,
        ]);
    }

    /**
     * Costs, financing and what is left per month, for the bank.
     *
     * @return array<string, array<string, float>>
     */
    private static function money(RealEstate $realEstate): array
    {
        $summary = RealEstatePlan::summary($realEstate);
        $start = EstateOutlook::starting($realEstate);
        $closing = $summary['purchase']['closing'];
        $renovation = round($summary['expected_total'] - $summary['purchase']['total'], 2);
        $funding = $summary['funding'];
        $loan = $summary['monthly']['loan'];

        return [
            'Kosten' => array_filter(['Kaufpreis' => $summary['purchase']['price'], 'Kaufnebenkosten' => $closing, 'Renovierung und Weiteres' => $renovation]) + ['Summe' => $summary['expected_total']],
            'Finanzierung' => array_filter(['Eigenkapital' => $funding['equity'], 'Darlehen' => $funding['loans'], 'Zugesagte Zuschüsse' => $funding['grants'], 'Noch offen' => max(0, $funding['gap'])]),
            'Im Monat' => ($start['rent'] > 0 ? ['Kaltmiete' => $start['rent']] : []) + ['Eigene laufende Kosten' => -$start['costs'], 'Raten' => -$loan, ($start['rent'] > 0 ? 'Bleibt übrig, vor Steuern' : 'Belastung') => round($start['rent'] - $start['costs'] - $loan, 2)],
        ] + ($start['value_source'] === 'valuation' ? ['Wert' => ['Geschätzter Marktwert vom '.$start['valued_on']?->format('d.m.Y') => $start['value']]] : []);
    }

    /**
     * Smaller for the PDF, so it can be sent by mail.
     */
    private static function image(RealEstatePhoto $photo, int $side = 1000): ?string
    {
        $disk = Storage::disk(RealEstatePhoto::DISK);

        if (! $disk->exists($photo->path)) {
            return null;
        }

        return rescue(fn (): string => 'data:image/jpeg;base64,'.base64_encode((string) (new ImageManager(new Driver))->read((string) $disk->get($photo->path))->scaleDown($side, $side)->toJpeg(78)), null, false);
    }

    public static function filename(RealEstate $realEstate, string $purpose): string
    {
        return 'expose-'.($purpose === self::BANK ? 'bank-' : '').Str::slug($realEstate->name, '-', 'de').'.pdf';
    }

    /**
     * Pictures to choose from, the chosen ones first in their order.
     *
     * @param  list<int>  $chosen
     * @return Collection<int, RealEstatePhoto>
     */
    public static function choices(RealEstate $realEstate, array $chosen): Collection
    {
        return $realEstate->photos->toBase()->sortBy(fn (RealEstatePhoto $photo): int => ($position = array_search($photo->id, $chosen, true)) === false ? 1000000 - $photo->id : $position)->values();
    }
}
