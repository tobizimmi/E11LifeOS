<?php

namespace App\Support\RealEstate;

use App\Models\RealEstate;
use App\Models\RealEstateLeaseText;
use App\Models\RealEstateRentChange;
use App\Models\RealEstateTenant;
use App\Support\Editing\OverwriteGuard;
use Illuminate\Support\Facades\DB;

/**
 * The clauses of the lease and its annexes. Without own texts the built-in ones are used. Words in
 * curly brackets are filled in from the tenant. Whoever has already moved in keeps the texts that
 * applied then, so a signed lease never changes afterwards.
 */
class LeaseTexts
{
    /**
     * @return list<array{title: string, body: string}>
     */
    public static function defaultClauses(): array
    {
        return [
            ['title' => 'Mietsache', 'body' => 'Vermietet wird die Wohnung {wohnung} im Objekt {adresse}{flaeche}. Die Wohnfläche dient nicht zur Festlegung des Mietgegenstands. Die Wohnung wird zu Wohnzwecken für {personen} vermietet.'],
            ['title' => 'Mietzeit', 'body' => '{mietzeit}'],
            ['title' => 'Miete und Nebenkosten', 'body' => "{miettabelle}\nDie Miete ist monatlich im Voraus, spätestens bis zum {faelligkeit}. Werktag des Monats, kostenfrei auf {konto} zu zahlen. Maßgeblich ist der Eingang des Geldes."],
            ['title' => 'Mietanpassung', 'body' => '{mietanpassung}'],
            ['title' => 'Betriebskosten', 'body' => 'Der Mieter trägt die Betriebskosten im Sinne des § 2 der Betriebskostenverordnung (BetrKV), insbesondere Grundsteuer, Wasser und Abwasser, Heizung und Warmwasser, Straßenreinigung und Müllbeseitigung, Gebäudereinigung, Gartenpflege, Beleuchtung, Schornsteinreinigung, Sach- und Haftpflichtversicherung, Hauswart sowie Kabel/Antenne. Über die Vorauszahlungen wird jährlich abgerechnet (§ 556 Abs. 3 BGB). Umlageschlüssel ist die Wohnfläche, soweit nicht verbrauchs- oder personenabhängig abgerechnet wird; Heiz- und Warmwasserkosten werden nach der Heizkostenverordnung verteilt.'],
            ['title' => 'Mietsicherheit', 'body' => '{kaution}'],
            ['title' => 'Kündigung', 'body' => 'Es gelten die gesetzlichen Kündigungsfristen (§ 573c BGB). Der Mieter kann spätestens am dritten Werktag eines Kalendermonats zum Ablauf des übernächsten Monats kündigen{kuendigungsfrist}. Die Kündigung bedarf der Schriftform (§ 568 BGB).'],
            ['title' => 'Nutzung, Tierhaltung, Untervermietung', 'body' => 'Die Haltung von Kleintieren ist erlaubt. Für andere Tiere und für eine Untervermietung ist die vorherige Zustimmung des Vermieters erforderlich, die nur aus wichtigem Grund versagt werden darf.'],
            ['title' => 'Übergabe', 'body' => 'Über den Zustand der Wohnung und die übergebenen Schlüssel wird bei der Übergabe ein Protokoll erstellt, das Bestandteil dieses Vertrags ist.'],
            ['title' => 'Besondere Vereinbarungen', 'body' => '{besondere_vereinbarungen}'],
            ['title' => 'Schlussbestimmungen', 'body' => 'Änderungen und Ergänzungen dieses Vertrags bedürfen der Textform. Sollte eine Bestimmung unwirksam sein, bleibt die Wirksamkeit der übrigen Bestimmungen unberührt.'],
        ];
    }

    /**
     * Annexes to start from; none belongs to the lease until it is added.
     *
     * @return array<string, array{title: string, body: string}>
     */
    public static function annexTemplates(): array
    {
        return [
            'house_rules' => ['title' => 'Hausordnung', 'body' => "Ruhezeiten: Von 22 bis 6 Uhr sowie an Sonn- und Feiertagen gilt Zimmerlautstärke.\n\nTreppenhaus und Flure bleiben frei, sie sind Fluchtwege. Kinderwagen, Rollatoren und Rollstühle dürfen dort stehen, wenn genug Platz zum Vorbeigehen bleibt.\n\nDie Haustür ist geschlossen, aber nicht abgeschlossen, damit sie im Notfall als Fluchtweg dient.\n\nMüll wird getrennt und in die vorgesehenen Tonnen geworfen. Sperrmüll wird erst zum Abholtermin herausgestellt.\n\nDie Wohnung wird mehrmals täglich kurz mit weit geöffneten Fenstern gelüftet und in der kalten Jahreszeit ausreichend geheizt.\n\nSchäden am Haus oder in der Wohnung werden dem Vermieter bitte gleich gemeldet."],
            'privacy' => ['title' => 'Hinweise zum Datenschutz', 'body' => "Verantwortlich ist der Vermieter: {vermieter}.\n\nVerarbeitet werden Name, Anschrift, Kontaktdaten, Bankverbindung, Personenzahl, Zählerstände und Zahlungen. Sie werden gebraucht, um den Mietvertrag zu erfüllen und die Betriebskosten abzurechnen (Art. 6 Abs. 1 Buchst. b und c DSGVO).\n\nWeitergegeben werden Daten nur, soweit es nötig ist, zum Beispiel an Abrechnungsdienste, Handwerker, die Steuerberatung oder Behörden.\n\nNach dem Ende des Mietverhältnisses werden die Daten gelöscht, sobald keine gesetzlichen Aufbewahrungsfristen und keine offenen Ansprüche mehr bestehen.\n\nEs besteht ein Recht auf Auskunft, Berichtigung, Löschung, Einschränkung der Verarbeitung, Widerspruch und Übertragbarkeit der Daten sowie auf Beschwerde bei einer Datenschutzaufsichtsbehörde."],
            'utilities' => ['title' => 'Aufstellung der Betriebskosten', 'body' => "Umgelegt werden die Betriebskosten nach § 2 BetrKV:\n\n1. laufende öffentliche Lasten des Grundstücks, vor allem die Grundsteuer\n2. Wasserversorgung\n3. Entwässerung\n4. Heizung\n5. Warmwasser\n6. verbundene Heizungs- und Warmwasseranlagen\n7. Aufzug\n8. Straßenreinigung und Müllbeseitigung\n9. Gebäudereinigung und Ungezieferbekämpfung\n10. Gartenpflege\n11. Beleuchtung\n12. Schornsteinreinigung\n13. Sach- und Haftpflichtversicherung\n14. Hauswart\n15. Gemeinschaftsantenne oder Verteilanlage, soweit gesetzlich umlegbar\n16. Einrichtungen für die Wäschepflege\n17. sonstige Betriebskosten: ____________________"],
            'keys' => ['title' => 'Schlüssel und Geräte', 'body' => "Übergeben werden:\n\nHaustürschlüssel: ____\nWohnungsschlüssel: ____\nBriefkastenschlüssel: ____\nKellerschlüssel: ____\n\nMitvermietete Einrichtung und Geräte:\n\n________________________________________"],
        ];
    }

    /**
     * What can be used in the texts, with a short description.
     *
     * @return array<string, string>
     */
    public static function placeholders(): array
    {
        return [
            'wohnung' => __('Name of the flat'), 'adresse' => __('Address of the property'), 'flaeche' => __('Living area, if known'), 'personen' => __('Number of persons'),
            'mieter' => __('Name of the tenant'), 'vermieter' => __('Names of the landlords'), 'beginn' => __('Move-in'),
            'mietzeit' => __('Sentence about the start and a fixed term'), 'miettabelle' => __('Table with the rent'), 'miete' => __('Cold rent'), 'gesamtmiete' => __('Total rent'), 'faelligkeit' => __('Day the rent is due'), 'konto' => __('Your account'),
            'mietanpassung' => __('Sentence about index or graduated rent'), 'kaution' => __('Sentence about the deposit'), 'kuendigungsfrist' => __('Agreed notice period'), 'besondere_vereinbarungen' => __('Special agreements of the tenant'),
        ];
    }

    /**
     * The texts of a property, own ones or the built-in ones.
     *
     * @return array{clauses: list<array{title: string, body: string}>, annexes: list<array{title: string, body: string}>}
     */
    public static function for(RealEstate $realEstate): array
    {
        $own = $realEstate->leaseTexts()->get();
        $pick = fn (string $kind) => array_values($own->where('kind', $kind)->map(fn (RealEstateLeaseText $text) => ['title' => $text->title, 'body' => $text->body])->all());

        return ['clauses' => $pick(RealEstateLeaseText::CLAUSE) ?: self::defaultClauses(), 'annexes' => $pick(RealEstateLeaseText::ANNEX)];
    }

    public static function isCustomised(RealEstate $realEstate): bool
    {
        return $realEstate->leaseTexts()->exists();
    }

    /**
     * The texts that belong to the lease of a tenant.
     *
     * @return array{clauses: list<array{title: string, body: string}>, annexes: list<array{title: string, body: string}>}
     */
    public static function forTenant(RealEstateTenant $tenant): array
    {
        return $tenant->lease_texts ?? self::for($tenant->realEstate);
    }

    /**
     * @return array<string, list<mixed>>
     */
    public static function rules(string $prefix = ''): array
    {
        return [
            $prefix.'clauses' => ['required', 'array', 'min:1', 'max:60'],
            $prefix.'clauses.*.title' => ['required', 'string', 'max:255'],
            $prefix.'clauses.*.body' => ['required', 'string', 'max:20000'],
            $prefix.'annexes' => ['array', 'max:20'],
            $prefix.'annexes.*.title' => ['required', 'string', 'max:255'],
            $prefix.'annexes.*.body' => ['required', 'string', 'max:20000'],
        ];
    }

    /**
     * Saves own texts for leases from now on.
     *
     * @param  array{clauses: list<array{title: string, body: string}>, annexes?: list<array{title: string, body: string}>}  $texts
     */
    public static function save(RealEstate $realEstate, array $texts): void
    {
        if (OverwriteGuard::rows($realEstate, 'lease_texts', self::rows($texts), self::rows(self::for($realEstate))) === null) {
            return;
        }

        DB::transaction(function () use ($realEstate, $texts): void {
            self::keepForTenants($realEstate);
            $realEstate->leaseTexts()->delete();

            foreach ([RealEstateLeaseText::CLAUSE => $texts['clauses'], RealEstateLeaseText::ANNEX => $texts['annexes'] ?? []] as $kind => $rows) {
                // The built-in clauses stay built in, so that they keep up with changes of the law.
                if ($kind === RealEstateLeaseText::CLAUSE && self::normalised($rows) === self::normalised(self::defaultClauses())) {
                    continue;
                }

                foreach ($rows as $position => $row) {
                    RealEstateLeaseText::create(['real_estate_id' => $realEstate->id, 'kind' => $kind, 'title' => trim($row['title']), 'body' => trim($row['body']), 'position' => $position]);
                }
            }
        });
    }

    /**
     * Clauses and annexes one after another, to compare them.
     *
     * @param  array{clauses: list<array{title: string, body: string}>, annexes?: list<array{title: string, body: string}>}  $texts
     * @return list<array{kind: string, title: string, body: string}>
     */
    public static function rows(array $texts): array
    {
        $rows = fn (string $kind, array $list): array => array_map(fn (array $row): array => ['kind' => $kind, 'title' => trim((string) $row['title']), 'body' => trim((string) $row['body'])], array_values($list));

        return [...$rows(RealEstateLeaseText::CLAUSE, $texts['clauses']), ...$rows(RealEstateLeaseText::ANNEX, $texts['annexes'] ?? [])];
    }

    public static function reset(RealEstate $realEstate): void
    {
        DB::transaction(function () use ($realEstate): void {
            self::keepForTenants($realEstate);
            $realEstate->leaseTexts()->delete();
        });
    }

    private static function keepForTenants(RealEstate $realEstate): void
    {
        $texts = self::for($realEstate);
        $realEstate->tenants()->whereDate('move_in_on', '<=', today())->whereNull('lease_texts')->get()->each(fn (RealEstateTenant $tenant) => $tenant->update(['lease_texts' => $texts]));
    }

    /**
     * @param  array<int, array<string, string>>  $rows
     * @return list<array{string, string}>
     */
    private static function normalised(array $rows): array
    {
        $clean = fn (string $text) => trim(str_replace("\r\n", "\n", $text));

        return array_values(array_map(fn (array $row) => [$clean($row['title']), $clean($row['body'])], $rows));
    }

    /**
     * A text as HTML: escaped, with paragraphs and the words in curly brackets filled in.
     */
    public static function html(string $body, RealEstateTenant $tenant): string
    {
        $values = self::values($tenant);
        $html = '';

        foreach (preg_split('/\R{2,}/', trim($body)) ?: [] as $paragraph) {
            // The table cannot stand inside a paragraph.
            foreach (preg_split('/(\{miettabelle\})\R?/', $paragraph, -1, PREG_SPLIT_DELIM_CAPTURE | PREG_SPLIT_NO_EMPTY) ?: [] as $part) {
                $html .= $part === '{miettabelle}'
                    ? self::rentTable($tenant)
                    : '<p>'.nl2br(preg_replace_callback('/\{([a-z_]+)\}/', fn (array $match) => array_key_exists($match[1], $values) ? e($values[$match[1]]) : $match[0], e(trim($part))) ?? '', false).'</p>';
            }
        }

        return $html;
    }

    private static function rentTable(RealEstateTenant $tenant): string
    {
        $rent = $tenant->rentOn($tenant->move_in_on);

        return '<table class="grid" style="width: 70%; margin-bottom: 6pt;">'
            .'<tr><td>Nettokaltmiete monatlich</td><td class="num">'.self::euro($rent['cold']).'</td></tr>'
            .'<tr><td>Vorauszahlung auf die Betriebskosten (inkl. Heizung/Warmwasser)</td><td class="num">'.self::euro($rent['advance']).'</td></tr>'
            .'<tr class="total"><td>Gesamtmiete monatlich</td><td class="num">'.self::euro($rent['cold'] + $rent['advance']).'</td></tr></table>';
    }

    /**
     * @return array<string, string>
     */
    private static function values(RealEstateTenant $tenant): array
    {
        $realEstate = $tenant->realEstate;
        $rent = $tenant->rentOn($tenant->move_in_on);
        $start = $tenant->move_in_on->format('d.m.Y');
        $steps = $tenant->rentChanges->where('kind', RealEstateRentChange::GRADUATED)->where('status', RealEstateRentChange::ACCEPTED);

        return [
            'wohnung' => $tenant->unit ? '„'.$tenant->unit.'“' : '',
            'adresse' => $realEstate->address() ?: $realEstate->name,
            'flaeche' => $tenant->area ? ' mit einer Wohnfläche von ca. '.number_format($tenant->area, 2, ',', '.').' m²' : '',
            'personen' => $tenant->persons.' '.($tenant->persons === 1 ? 'Person' : 'Personen'),
            'mieter' => $tenant->name,
            'vermieter' => trim(($realEstate->landlordNames() ?: '____________________').($realEstate->landlord_address ? ', '.$realEstate->landlord_address : '')),
            'beginn' => $start,
            'mietzeit' => $tenant->lease_end_on
                ? "Das Mietverhältnis beginnt am {$start} und endet am {$tenant->lease_end_on->format('d.m.Y')}. Die Befristung erfolgt aus folgendem Grund (§ 575 BGB): ____________________________________________."
                : "Das Mietverhältnis beginnt am {$start} und läuft auf unbestimmte Zeit.",
            'miete' => self::euro($rent['cold']),
            'gesamtmiete' => self::euro($rent['cold'] + $rent['advance']),
            'faelligkeit' => (string) $tenant->due_day,
            'konto' => $realEstate->landlord_iban ? 'das Konto IBAN '.trim(chunk_split($realEstate->landlord_iban, 4, ' ')) : 'ein vom Vermieter benanntes Konto',
            'mietanpassung' => match ($tenant->rent_adjustment) {
                'index' => 'Die Nettokaltmiete wird durch den vom Statistischen Bundesamt ermittelten Verbraucherpreisindex für Deutschland bestimmt (Indexmiete, § 557b BGB). Ändert sich der Index, kann jede Partei durch Erklärung in Textform eine entsprechende Anpassung verlangen, frühestens ein Jahr nach der letzten Änderung.',
                'graduated' => 'Die Nettokaltmiete erhöht sich jeweils nach Ablauf von mindestens einem Jahr wie folgt (Staffelmiete, § 557a BGB): '.($steps->isEmpty()
                    ? 'ab __________ auf __________ € · ab __________ auf __________ € · ab __________ auf __________ €'
                    : $steps->map(fn (RealEstateRentChange $change) => 'ab '.$change->effective_on->format('d.m.Y').' auf '.self::euro($change->new_cold_rent))->implode(' · ').'.'),
                default => 'Für Mieterhöhungen gelten die gesetzlichen Vorschriften (§§ 558 ff. BGB).',
            },
            'kaution' => $tenant->deposit > 0
                ? 'Der Mieter leistet eine Kaution von '.self::euro($tenant->deposit).' (höchstens drei Nettokaltmieten, § 551 BGB). Er ist berechtigt, sie in drei gleichen monatlichen Teilzahlungen zu erbringen, die erste zu Beginn des Mietverhältnisses. Der Vermieter legt die Kaution getrennt von seinem Vermögen bei einem Kreditinstitut zum üblichen Zinssatz an.'
                : 'Eine Mietsicherheit wird nicht vereinbart.',
            'kuendigungsfrist' => $tenant->notice_months === 3 ? '' : ' (vereinbarte Frist für den Mieter: '.$tenant->notice_months.' '.($tenant->notice_months === 1 ? 'Monat' : 'Monate').'; eine längere Frist als die gesetzliche ist unwirksam)',
            'besondere_vereinbarungen' => $tenant->special_terms ?: 'Keine.',
        ];
    }

    private static function euro(float $value): string
    {
        return number_format($value, 2, ',', '.').' €';
    }
}
