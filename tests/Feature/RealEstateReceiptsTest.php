<?php

namespace Tests\Feature;

use App\Models\ExternalLink;
use App\Models\Household;
use App\Models\RealEstate;
use App\Models\RealEstateInvoice;
use App\Models\RealEstateRentPayment;
use App\Models\RealEstateTenant;
use App\Models\User;
use App\Support\RealEstate\EstateLedger;
use App\Support\RealEstate\EstateReceipts;
use App\Support\RealEstate\EstateReport;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Livewire\Volt\Volt;
use Tests\Concerns\CreatesHouseholdMembers;
use Tests\TestCase;
use ZipArchive;

class RealEstateReceiptsTest extends TestCase
{
    use CreatesHouseholdMembers, RefreshDatabase;

    private User $user;

    private Household $household;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('secure');
        $this->travelTo(Carbon::parse('2026-06-15 12:00'));
        [$this->user, $this->household] = $this->memberWithHousehold();
    }

    /**
     * @param  array<string, mixed>  $with
     */
    private function house(array $with = []): RealEstate
    {
        return RealEstate::factory()->create($with + [
            'household_id' => $this->household->id, 'created_by' => $this->user->id, 'name' => 'Lindenhof', 'usage' => 'rental', 'status' => 'done', 'purchase_price' => 200000, 'purchase_date' => '2025-02-10', 'equity' => 0,
            'transfer_tax_rate' => 5, 'notary_rate' => 0, 'land_registry_rate' => 0, 'broker_rate' => 0, 'land_share' => 25, 'construction_year' => 1980, 'monthly_rent' => 900, 'monthly_costs' => 100, 'tax_rate' => 40,
        ]);
    }

    /**
     * @param  array<string, mixed>  $with
     */
    private function invoice(RealEstate $house, string $vendor, float $amount, string $date, array $with = []): RealEstateInvoice
    {
        return $house->invoices()->create($with + ['vendor' => $vendor, 'invoice_date' => $date, 'paid_on' => $date, 'amount' => $amount, 'labor_amount' => 0]);
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return list<string>
     */
    private function titles(array $filters): array
    {
        return array_column(EstateReceipts::search($this->user, $this->household->id, $filters)['entries'], 'title');
    }

    public function test_receipts_are_found_by_words_amount_date_and_similar_spelling(): void
    {
        $house = $this->house();
        $other = $this->house(['name' => 'Seeblick']);
        $this->invoice($house, 'Maler Müller', 1234.5, '2025-03-07', ['number' => 'R-77', 'notes' => 'Flur']);
        $this->invoice($other, 'Dachdecker Huber', 800, '2026-01-20');
        $this->invoice($other, 'Baumarkt', -49.9, '2026-02-01');
        ExternalLink::create(['household_id' => $this->household->id, 'created_by' => $this->user->id, 'linkable_type' => 'real_estate', 'linkable_id' => $house->id, 'kind' => 'file', 'title' => 'Grundbuchauszug.pdf', 'path' => 'x/g.pdf', 'mime_type' => 'application/pdf']);

        foreach (['mueller flur', '1.234,50 €', '1234,50', '07.03.2025', 'r-77 lindenhof', 'Müller märz'] as $term) {
            $this->assertSame(['Maler Müller'], $this->titles(['term' => $term]), $term);
        }

        $this->assertSame([], $this->titles(['term' => 'müller seeblick']));
        $this->assertSame(['Grundbuchauszug.pdf'], $this->titles(['term' => 'grundbuch']));
        $similar = EstateReceipts::search($this->user, $this->household->id, ['term' => 'dachdeker']);
        $this->assertSame([true, 'Dachdecker Huber'], [$similar['similar'], $similar['entries'][0]['title']]);

        $this->assertSame(['Baumarkt'], $this->titles(['filter' => 'refunds']));
        $this->assertSame(['Grundbuchauszug.pdf'], $this->titles(['filter' => 'documents']));
        $this->assertSame(['Baumarkt', 'Dachdecker Huber'], $this->titles(['filter' => 'missing', 'year' => 2026]));
        $this->assertSame(['Baumarkt', 'Dachdecker Huber'], $this->titles(['estate' => $other->id]));

        [$stranger, $household] = $this->memberWithHousehold();
        $this->assertSame([], EstateReceipts::search($stranger, $household->id)['entries']);
    }

    public function test_the_account_lists_every_movement_and_compares_with_the_plan(): void
    {
        $house = $this->house();
        $tenant = RealEstateTenant::factory()->create(['real_estate_id' => $house->id, 'name' => 'Anna Alt', 'move_in_on' => '2026-01-01', 'cold_rent' => 1000, 'utilities_advance' => 200, 'deposit' => 0]);
        RealEstateRentPayment::create(['tenant_id' => $tenant->id, 'month' => '2026-05-01', 'amount' => 1200, 'paid_on' => '2026-05-04']);
        $house->costs()->create(['type' => 'management', 'label' => 'Verwaltung', 'amount' => 30, 'frequency' => 'monthly', 'starts_on' => '2026-01-05']);
        $house->loans()->create(['lender' => 'Volksbank', 'amount' => 100000, 'interest_rate' => 3, 'repayment_rate' => 3, 'fixed_years' => 10, 'start_on' => '2026-03-01']);
        $this->invoice($house, 'Klempner', 250, '2026-04-02', ['upkeep' => 'repair']);
        $this->invoice($house, '=Böse Formel', 100, '2026-04-03');
        $this->invoice($house, 'Unbezahlt', 999, '2026-04-02', ['paid_on' => null]);

        $ledger = EstateLedger::for($house->fresh(), 2026);
        // Rent, six months of costs, three instalments until May, the repair; the loan and the purchase of tools aside.
        $this->assertSame([101200.0, 1200.0 - 180 - 1500 - 250], [$ledger['income'], $ledger['operating']]);
        $this->assertSame(-1500.0, round(array_sum(array_column(array_filter($ledger['rows'], fn ($row) => $row['kind'] === 'loan'), 'amount')), 2));
        $this->assertSame([-210000.0, 2], [EstateLedger::for($house->fresh(), 2025)['balance'], count(EstateLedger::for($house->fresh(), 2025)['rows'])]);

        $planned = EstateLedger::planned($house->fresh(), 2026);
        $this->assertSame([6, 5400.0, 1000.0, -600.0, -430.0], [$planned['months'], $planned['rows'][0]['plan'], $planned['rows'][0]['actual'], $planned['rows'][1]['plan'], $planned['rows'][1]['actual']]);
        $this->assertSame([-1500.0, 0.0], [$planned['rows'][2]['plan'], $planned['rows'][2]['difference']]);

        $csv = EstateLedger::csv($house->fresh(), 2026);
        $this->assertStringContainsString("'=Böse Formel", $csv);
        $this->assertStringContainsString('04.05.2026;Miete;"Anna Alt, Mai 2026";1200,00;Zahlung', $csv);

        $this->actingAs($this->user)->get(route('real-estate.show', ['realEstate' => $house->id, 'tab' => 'account']))->assertOk()->assertSee('Objektkonto')->assertSee('Plan und Wirklichkeit')->assertSee('Klempner');
        $this->assertStringStartsWith('%PDF', $this->get(route('real-estate.year-report', ['realEstate' => $house->id, 'year' => 2026]))->assertOk()->getContent());
        $this->get(route('real-estate.ledger-csv', ['realEstate' => $house->id, 'year' => 2026]))->assertOk();
    }

    public function test_the_year_report_counts_empty_days(): void
    {
        $house = $this->house();
        RealEstateTenant::factory()->create(['real_estate_id' => $house->id, 'unit' => 'EG', 'move_in_on' => '2025-06-01', 'move_out_on' => '2026-01-31']);
        RealEstateTenant::factory()->create(['real_estate_id' => $house->id, 'unit' => 'EG', 'move_in_on' => '2026-03-01', 'move_out_on' => null]);

        $this->assertSame([['unit' => 'EG', 'days' => 28]], EstateReport::vacancy($house, 2026));
        $this->assertSame([], EstateReport::vacancy($house, 2024));
    }

    public function test_all_receipts_of_a_year_come_as_a_zip(): void
    {
        $house = $this->house();
        Storage::disk('secure')->put('a/1.pdf', 'erster');
        Storage::disk('secure')->put('a/2.jpg', 'zweiter');
        $first = $this->invoice($house, 'Maler Müller', 500, '2026-03-07', ['receipt_path' => 'a/1.pdf', 'receipt_name' => 'Rechnung.pdf', 'receipt_mime' => 'application/pdf']);
        ExternalLink::create(['household_id' => $this->household->id, 'created_by' => $this->user->id, 'linkable_type' => 'real_estate_invoice', 'linkable_id' => $first->id, 'kind' => 'file', 'title' => 'Foto', 'path' => 'a/2.jpg', 'mime_type' => 'image/jpeg']);
        $this->invoice($house, 'Verloren', 20, '2026-03-08', ['receipt_path' => 'a/weg.pdf', 'receipt_name' => 'weg.pdf']);
        $this->invoice($house, 'Vorjahr', 20, '2025-03-08');

        $path = EstateReport::archive($house, 2026, $this->user);
        $zip = new ZipArchive;
        $zip->open($path);
        $names = array_map(fn (int $index): string => (string) $zip->getNameIndex($index), range(0, $zip->numFiles - 1));
        $this->assertSame(['2026-03-07 maler-mueller.pdf', '2026-03-07 maler-mueller.jpg', 'Rechnungen 2026.csv'], $names);
        $this->assertSame('zweiter', $zip->getFromName($names[1]));
        $this->assertStringContainsString('weg.pdf (nicht abrufbar)', (string) $zip->getFromName($names[2]));
        $this->assertStringNotContainsString('Vorjahr', (string) $zip->getFromName($names[2]));
        $zip->close();
        unlink($path);

        $this->actingAs($this->user)->get(route('real-estate.receipts-zip', ['realEstate' => $house->id, 'year' => 2026]))->assertOk()->assertHeader('Content-Type', 'application/zip');
        [$stranger] = $this->memberWithHousehold();
        $this->actingAs($stranger)->get(route('real-estate.receipts-zip', ['realEstate' => $house->id, 'year' => 2026]))->assertNotFound();
        $this->get(route('real-estate.year-report', ['realEstate' => $house->id, 'year' => 2026]))->assertNotFound();
    }

    public function test_the_pages_search_and_lead_to_the_invoice(): void
    {
        $house = $this->house();
        $invoice = $this->invoice($house, 'Maler Müller', 500, '2026-03-07');
        $this->invoice($house, 'Klempner', 100, '2026-03-07');
        $this->actingAs($this->user);

        $this->get(route('real-estate.receipts'))->assertOk()->assertSee('Belege und Dokumente');
        Volt::test('real-estate.receipt-list')->assertSee('Klempner')->set('term', 'maler')->assertSee('Maler Müller')->assertDontSee('Klempner')->assertSee('Noch kein Beleg');
        $this->get(route('real-estate.show', ['realEstate' => $house->id, 'tab' => 'documents']))->assertOk()->assertSee('Klempner');
        $this->get(route('real-estate.show', ['realEstate' => $house->id, 'tab' => 'invoices', 'invoice' => $invoice->id]))->assertOk()->assertSee('Rechnung bearbeiten');
    }

    public function test_the_app_gets_receipts_and_the_account(): void
    {
        $house = $this->house();
        Storage::disk('secure')->put('a/1.pdf', 'erster');
        $invoice = $this->invoice($house, 'Maler Müller', 500, '2026-03-07', ['receipt_path' => 'a/1.pdf', 'receipt_name' => 'Rechnung.pdf', 'receipt_mime' => 'application/pdf']);
        $token = $this->postJson('/api/v1/auth/login', ['username' => $this->user->email, 'password' => 'password', 'device_name' => 'iPhone'])->json('data.token');
        $this->withHeaders(['Authorization' => 'Bearer '.$token]);

        $api = $this->getJson('/api/v1/real-estate/receipts?q=maler')->assertOk()->assertJsonPath('data.count', 1)->json('data.entries.0.files.0.api');
        $this->assertSame('/real-estate/'.$house->id.'/invoices/'.$invoice->id.'/receipt', $api);
        $this->assertSame('erster', $this->get('/api/v1'.$api)->assertOk()->streamedContent());
        $this->getJson('/api/v1/real-estate/'.$house->id.'/account?year=2026')->assertOk()->assertJsonPath('data.expenses', -1100)->assertJsonPath('data.planned.months', 6);
        $this->get('/api/v1/real-estate/'.$house->id.'/report/2026')->assertOk()->assertHeader('Content-Type', 'application/pdf');

        $foreign = RealEstate::factory()->create();
        $this->getJson('/api/v1/real-estate/'.$foreign->id.'/account')->assertNotFound();
        $this->get('/api/v1/real-estate/'.$foreign->id.'/receipts/2026')->assertNotFound();
    }
}
