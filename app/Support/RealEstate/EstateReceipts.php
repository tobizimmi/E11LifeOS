<?php

namespace App\Support\RealEstate;

use App\Models\ExternalLink;
use App\Models\RealEstate;
use App\Models\RealEstateInvoice;
use App\Models\User;
use App\Support\ExternalLinks;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * All invoices and documents of a member's properties in one searchable list. Every word has to occur
 * (company, number, note, trade, date or amount); without a hit, words spelled alike are found.
 */
class EstateReceipts
{
    public const FILTERS = ['all', 'missing', 'refunds', 'documents'];

    /**
     * @param  array{term?: string, estate?: ?int, year?: ?int, filter?: string}  $filters
     * @return array{entries: list<array<string, mixed>>, similar: bool, total: float, years: list<int>}
     */
    public static function search(User $user, int $householdId, array $filters = []): array
    {
        $estates = RealEstateLink::properties($user, $householdId)->when($filters['estate'] ?? null, fn (Collection $all, int $id) => $all->where('id', $id));
        $entries = $estates->toBase()->flatMap(fn (RealEstate $realEstate): array => self::of($realEstate));
        $years = $entries->map(fn (array $entry): int => (int) substr($entry['date'], 0, 4))->unique()->sortDesc()->values()->all();

        $year = (string) ($filters['year'] ?? '');
        $entries = $entries
            ->filter(fn (array $entry): bool => $year === '' || str_starts_with($entry['date'], $year) || str_starts_with((string) $entry['paid_on'], $year))
            ->filter(fn (array $entry): bool => match ($filters['filter'] ?? 'all') {
                'missing' => $entry['type'] === 'invoice' && $entry['files'] === [] && ! $entry['helper'],
                'refunds' => ($entry['amount'] ?? 0) < 0,
                'documents' => $entry['type'] === 'document',
                default => true,
            });

        $words = self::words((string) ($filters['term'] ?? ''));
        $found = $entries->filter(fn (array $entry): bool => collect($words)->every(fn (string $word): bool => str_contains($entry['text'], $word)));
        $similar = $words !== [] && $found->isEmpty();

        if ($similar) {
            $found = $entries->filter(fn (array $entry): bool => collect($words)->every(fn (string $word): bool => str_contains($entry['text'], $word) || self::isAlike($word, $entry['text'])));
        }

        return [
            'entries' => array_values($found->sortByDesc('date')->map(fn (array $entry): array => array_diff_key($entry, ['text' => true]))->all()),
            'similar' => $similar && $found->isNotEmpty(),
            'total' => round((float) $found->sum('amount'), 2),
            'years' => array_values($years),
        ];
    }

    /**
     * @return list<array{type: string, id: int, estate_id: int, estate: string, icon: string, title: string, hint: string, date: string, paid_on: ?string, amount: ?float, helper: bool, files: list<array{title: string, url: string, api: ?string, link_id: ?int}>, url: string, text: string}>
     */
    public static function of(RealEstate $realEstate): array
    {
        $realEstate->loadMissing(['invoices.budgetItem', 'tenants', 'repairs', 'maintenances', 'costs']);
        $places = [
            'real_estate' => ['📄', [$realEstate->id => __('Object')], ['tab' => 'overview']],
            'real_estate_tenant' => ['👥', $realEstate->tenants->pluck('name', 'id')->all(), ['tab' => 'rental']],
            'real_estate_repair' => ['🛠', $realEstate->repairs->pluck('title', 'id')->all(), ['tab' => 'costs', 'section' => 'repairs']],
            'real_estate_maintenance' => ['🔧', $realEstate->maintenances->pluck('title', 'id')->all(), ['tab' => 'costs', 'section' => 'maintenance']],
            'real_estate_cost' => ['💶', $realEstate->costs->pluck('label', 'id')->all(), ['tab' => 'costs']],
        ];
        $invoiceIds = $realEstate->invoices->pluck('id')->all();
        $links = ExternalLink::where('household_id', $realEstate->household_id)->where(function ($query) use ($places, $invoiceIds): void {
            $query->where(fn ($inner) => $inner->where('linkable_type', 'real_estate_invoice')->whereIn('linkable_id', $invoiceIds));

            foreach ($places as $type => [, $names]) {
                $query->orWhere(fn ($inner) => $inner->where('linkable_type', $type)->whereIn('linkable_id', array_keys($names)));
            }
        })->orderBy('id')->get();
        $base = ['estate_id' => $realEstate->id, 'estate' => $realEstate->name];
        $entries = [];

        foreach ($realEstate->invoices as $invoice) {
            $files = $invoice->receipt_path ? [['title' => $invoice->receipt_name ?: __('Receipt'), 'url' => route('real-estate.receipt', $invoice), 'api' => '/real-estate/'.$realEstate->id.'/invoices/'.$invoice->id.'/receipt', 'link_id' => null]] : [];
            $files = [...$files, ...$links->where('linkable_type', 'real_estate_invoice')->where('linkable_id', $invoice->id)->map(self::file(...))->filter()->values()->all()];
            $hint = implode(' · ', array_filter([$invoice->number, $invoice->budgetItem?->title, $invoice->notes !== $invoice->vendor ? $invoice->notes : null]));

            $entries[] = $base + [
                'type' => 'invoice', 'id' => $invoice->id, 'icon' => '🧾', 'title' => (string) $invoice->vendor, 'hint' => $hint, 'date' => $invoice->invoice_date->toDateString(), 'paid_on' => $invoice->paid_on?->toDateString(),
                'amount' => $invoice->amount, 'helper' => $invoice->helper_id !== null, 'files' => $files, 'url' => route('real-estate.show', ['realEstate' => $realEstate->id, 'tab' => 'invoices', 'invoice' => $invoice->id]),
                'text' => self::plain(implode(' ', [$invoice->vendor, $hint, $realEstate->name, RealEstateInvoice::taxTreatmentLabels()[$invoice->tax_treatment] ?? '', $invoice->amount < 0 ? __('Refund') : '', implode(' ', array_column($files, 'title')), self::amounts($invoice->amount), self::dates($invoice->invoice_date), $invoice->paid_on ? self::dates($invoice->paid_on) : ''])),
            ];
        }

        foreach ($places as $type => [$icon, $names, $query]) {
            foreach ($links->where('linkable_type', $type) as $link) {
                $file = self::file($link);

                if ($file) {
                    $entries[] = $base + [
                        'type' => 'document', 'id' => $link->id, 'icon' => $icon, 'title' => $file['title'], 'hint' => (string) ($names[$link->linkable_id] ?? ''), 'date' => (string) $link->created_at?->toDateString(), 'paid_on' => null,
                        'amount' => null, 'helper' => false, 'files' => [$file],
                        'url' => $type === 'real_estate_tenant' ? route('real-estate.tenant', $link->linkable_id) : route('real-estate.show', ['realEstate' => $realEstate->id] + $query),
                        'text' => self::plain($file['title'].' '.($names[$link->linkable_id] ?? '').' '.$realEstate->name.' '.($link->created_at ? self::dates($link->created_at) : '')),
                    ];
                }
            }
        }

        return $entries;
    }

    /**
     * @return array{title: string, url: string, api: ?string, link_id: int}|null
     */
    private static function file(ExternalLink $link): ?array
    {
        return match (true) {
            $link->kind === ExternalLink::FILE && $link->path !== null => ['title' => (string) $link->title, 'url' => route('external-links.file', $link), 'api' => '/document-links/'.$link->id.'/file', 'link_id' => $link->id],
            $link->kind === ExternalLink::PAPERLESS && $link->paperless_document_id !== null => ['title' => (string) $link->title, 'url' => route('paperless.document', [$link->paperless_instance_id, $link->paperless_document_id, 'preview']), 'api' => null, 'link_id' => $link->id],
            $link->kind === ExternalLink::MAIL && ExternalLinks::isMailUrl((string) $link->url) => ['title' => (string) ($link->title ?: __('E-mail')), 'url' => (string) $link->url, 'api' => null, 'link_id' => $link->id],
            default => null,
        };
    }

    // ── Words ────────────────────────────────────────────────────────────

    /**
     * @return list<string>
     */
    private static function words(string $term): array
    {
        return array_values(array_filter(explode(' ', self::plain(str_replace('€', ' ', $term)))));
    }

    private static function plain(string $text): string
    {
        return trim((string) preg_replace('/\s+/', ' ', mb_strtolower(Str::ascii($text, 'de'))));
    }

    private static function amounts(float $amount): string
    {
        return implode(' ', [number_format($amount, 2, ',', '.'), number_format($amount, 2, ',', ''), number_format($amount, 2, '.', '')]);
    }

    private static function dates(CarbonInterface $date): string
    {
        return $date->format('d.m.Y').' '.$date->format('j.n.Y').' '.$date->format('Y-m-d').' '.$date->translatedFormat('F');
    }

    /**
     * One letter wrong, two in long words.
     */
    private static function isAlike(string $word, string $text): bool
    {
        if (mb_strlen($word) < 4 || mb_strlen($word) > 60 || preg_match('/\d/', $word)) {
            return false;
        }

        $allowed = mb_strlen($word) >= 8 ? 2 : 1;

        foreach (preg_split('/[^a-z0-9]+/', $text) ?: [] as $other) {
            if (abs(strlen($other) - strlen($word)) <= $allowed && strlen($other) <= 60 && levenshtein($word, $other) <= $allowed) {
                return true;
            }
        }

        return false;
    }
}
