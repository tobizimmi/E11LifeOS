<?php

namespace Tests\Feature;

use App\Models\Household;
use App\Models\Kid;
use App\Models\TaxReturn;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\Concerns\CreatesHouseholdMembers;
use Tests\TestCase;

/**
 * Tax return and "Retirement & wealth" for the mobile app.
 */
class ApiTaxReturnTest extends TestCase
{
    use CreatesHouseholdMembers, RefreshDatabase;

    private User $user;

    private Household $household;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(Carbon::parse('2026-06-15 10:00'));
        [$this->user, $this->household] = $this->memberWithHousehold();
        $this->loginAs($this->user);
    }

    private function loginAs(User $user): void
    {
        $this->app['auth']->forgetGuards();
        $token = $this->postJson('/api/v1/auth/login', ['username' => $user->email, 'password' => 'password', 'device_name' => 'iPhone'])->json('data.token');
        $this->withHeaders(['Authorization' => 'Bearer '.$token]);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function value(array $data, string $key): mixed
    {
        return collect($data['sections'])->flatMap(fn (array $section): array => $section['fields'])->firstWhere('key', $key)['value'] ?? null;
    }

    public function test_figures_are_entered_estimated_and_cleared(): void
    {
        $this->getJson('/api/v1/tax-return')->assertOk()->assertJsonPath('data.year', 2025)->assertJsonPath('data.years', [2026, 2025, 2024])
            ->assertJsonPath('data.result.complete', false)->assertJsonPath('data.sections.0.key', 'n')->assertJsonPath('data.person.religion', 'VD');

        $this->putJson('/api/v1/tax-return/2025/entries', ['key' => 'n.gross', 'value' => '48.000,50 €'])->assertOk();
        $data = $this->putJson('/api/v1/tax-return/2025/entries', ['key' => 'n.wage_tax', 'value' => '12000'])->assertOk()->assertJsonPath('data.result.complete', true)->json('data');
        $this->assertEquals(48000.5, $this->value($data, 'n.gross'));
        $this->assertGreaterThan(0, $data['result']['refund']);

        $data = $this->putJson('/api/v1/tax-return/2025/entries', ['key' => 'n.gross', 'value' => ''])->assertOk()->json('data');
        $this->assertEquals(0, $this->value($data, 'n.gross'));

        $this->putJson('/api/v1/tax-return/2025/entries', ['key' => 'n.gross', 'value' => '-5'])->assertUnprocessable();
        $this->putJson('/api/v1/tax-return/2025/entries', ['key' => 'n.gross', 'value' => 'viel'])->assertUnprocessable();
        $this->putJson('/api/v1/tax-return/2025/entries', ['key' => 'x.y', 'value' => '1'])->assertNotFound();
        $this->putJson('/api/v1/tax-return/1999/entries', ['key' => 'n.gross', 'value' => '1'])->assertNotFound();
    }

    public function test_personal_data_and_children(): void
    {
        Kid::factory()->create(['household_id' => $this->household->id, 'name' => 'Mia', 'birth_date' => '2018-05-04']);
        Kid::factory()->create(['household_id' => $this->household->id, 'name' => 'Ben', 'birth_date' => '2020-05-04']);

        $this->putJson('/api/v1/tax-return/2025/person', ['person' => ['name' => 'Muster', 'city' => 'Köln', 'joint' => false]])->assertOk()->assertJsonPath('data.person.city', 'Köln')->assertJsonPath('data.kids_available', true);
        $this->putJson('/api/v1/tax-return/2025/person', ['person' => ['tax_id' => 'abc']])->assertUnprocessable();
        // What is not sent stays.
        $this->putJson('/api/v1/tax-return/2025/person', ['person' => ['kap' => true]])->assertOk()->assertJsonPath('data.person.city', 'Köln')->assertJsonPath('data.person.kap', true);

        $this->postJson('/api/v1/tax-return/2025/children/import')->assertOk()->assertJsonPath('data.person.children.0.first', 'Mia')->assertJsonPath('data.person.children.0.birth', '2018-05-04')->assertJsonPath('data.kids_available', false);
        $this->putJson('/api/v1/tax-return/2025/entries', ['key' => 'kind.2.care', 'value' => '1200'])->assertOk();
        $data = $this->deleteJson('/api/v1/tax-return/2025/children/0')->assertOk()->assertJsonCount(1, 'data.person.children')->json('data');
        $this->assertEquals(1200, $this->value($data, 'kind.1.care'));
        $this->deleteJson('/api/v1/tax-return/2025/children/5')->assertNotFound();
    }

    public function test_filed_pdf_and_privacy(): void
    {
        $this->putJson('/api/v1/tax-return/2025/filed', ['filed' => true])->assertOk()->assertJsonPath('data.filed_on', '2026-06-15');
        $this->assertStringStartsWith('%PDF', (string) $this->get('/api/v1/tax-return/2025/pdf/overview')->assertOk()->getContent());
        $this->get('/api/v1/tax-return/2025/pdf/business')->assertNotFound();
        $this->putJson('/api/v1/tax-return/2025/filed', ['filed' => false])->assertOk()->assertJsonPath('data.filed_on', null);
        TaxReturn::firstOrFail()->update(['entries' => ['n.gross' => 50000.0]]);

        // Another member of the same household has an own, empty return.
        $partner = User::factory()->create();
        $this->household->users()->attach($partner, ['role' => 'member']);
        $this->loginAs($partner);
        $data = $this->getJson('/api/v1/tax-return?year=2025')->assertOk()->json('data');
        $this->assertEquals(0, $this->value($data, 'n.gross'));
    }

    public function test_retirement_compares_and_keeps_the_figures(): void
    {
        $inputs = $this->getJson('/api/v1/retirement')->assertOk()->assertJsonCount(4, 'data.compare.options')->assertJsonCount(5, 'data.subsidies')
            ->assertJsonStructure(['data' => ['inputs', 'info' => ['how', 'steps', 'costs', 'access', 'wealth', 'sources'], 'property' => ['net_property', 'fund', 'better']]])->json('data.inputs');

        $this->putJson('/api/v1/retirement', ['monthly' => 222] + $inputs)->assertOk()->assertJsonPath('data.inputs.monthly', 222);
        $this->putJson('/api/v1/retirement', ['retire' => 20] + $inputs)->assertUnprocessable();
        $this->assertEquals(222, $this->user->refresh()->pension_plan['monthly']);
        $this->deleteJson('/api/v1/retirement')->assertOk()->assertJsonPath('data.inputs.monthly', 150);
    }
}
