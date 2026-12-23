<?php

namespace Tests\Feature;

use App\Models\BankAccount;
use App\Models\Transaction;
use App\Models\User;
use App\Support\Finance\FinanceCoach;
use App\Support\Finance\FinanceScope;
use App\Support\Finance\TaxSuggestions;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Livewire\Volt\Volt;
use Tests\Concerns\CreatesHouseholdMembers;
use Tests\TestCase;

class FinanceCoachTest extends TestCase
{
    use CreatesHouseholdMembers, RefreshDatabase;

    private User $user;

    private BankAccount $account;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(Carbon::parse('2026-07-15 10:00'));
        [$this->user, $household] = $this->memberWithHousehold();
        $this->account = BankAccount::factory()->create(['user_id' => $this->user->id, 'household_id' => $household->id, 'balance' => 5000, 'balance_on' => '2026-07-14']);
    }

    private function book(string $day, float $amount, string $category, string $payee): Transaction
    {
        return Transaction::factory()->create(['user_id' => $this->user->id, 'household_id' => $this->account->household_id, 'bank_account_id' => $this->account->id, 'booked_on' => $day, 'amount' => $amount, 'category' => $category, 'counterparty' => $payee, 'purpose' => '']);
    }

    private function usualMonths(): void
    {
        foreach (['2026-04', '2026-05', '2026-06'] as $month) {
            $this->book($month.'-01', 3000, 'salary', 'Arbeitgeber');
            $this->book($month.'-02', -900, 'housing', 'Vermieter');
            $this->book($month.'-10', -200, 'groceries', 'Rewe');
            $this->book($month.'-20', -300, 'insurance', 'Allianz');
        }
    }

    public function test_the_month_shows_what_is_left_to_spend(): void
    {
        $this->usualMonths();
        $this->book('2026-07-01', 3000, 'salary', 'Arbeitgeber');
        $this->book('2026-07-02', -900, 'housing', 'Vermieter');
        $this->book('2026-07-08', -100, 'groceries', 'Rewe');

        $month = FinanceCoach::month($this->user, new FinanceScope);

        // 3,000 − 1,000 spent − 300 insurance on the 20th, for 17 days including today.
        $this->assertSame([1000.0, 300.0, 1700.0, 100.0, 17], [$month['spent'], $month['fixed_left'], $month['free'], $month['per_day'], $month['days_left']]);
        $this->assertSame([1100.0, 1400.0], [$month['usual_until_today'], $month['usual']]);
        $this->assertSame('housing', $month['categories'][0]['key']);
    }

    public function test_unusual_spending_is_pointed_out_and_can_be_hidden(): void
    {
        $this->usualMonths();
        $this->book('2026-07-02', -900, 'housing', 'Vermieter');
        $this->book('2026-07-08', -650, 'groceries', 'Feinkost Neu');

        $hints = collect(FinanceCoach::hints($this->user, new FinanceScope));

        $this->assertStringContainsString(':pace', $hints->first(fn (array $hint) => str_contains($hint['key'], 'pace'))['key']);
        $category = $hints->first(fn (array $hint) => str_contains($hint['key'], 'category-groceries'));
        $this->assertSame(FinanceCoach::WARN, $category['level']);

        Volt::actingAs($this->user)->test('finance-overview.index')->assertSee($category['title'])->call('hideHint', $category['key'])->assertDontSee($category['title']);
        // Left out on a dashboard means it is no topic there.
        $this->assertNull(collect(FinanceCoach::hints($this->user, new FinanceScope(excludedCategories: ['groceries'])))->first(fn (array $hint) => str_contains($hint['key'], 'groceries')));
    }

    public function test_the_evening_check_tells_each_warning_once_and_marks_known_tax_payees(): void
    {
        $this->usualMonths();
        $this->book('2026-07-08', -1900, 'leisure', 'Bootsverleih');
        $this->book('2026-03-01', -80, 'other', 'Firma Mustermann')->update(['tax_category' => 'craftsman']);
        $new = $this->book('2026-07-03', -90, 'other', 'Firma Mustermann');

        $this->artisan('finance:coach')->assertSuccessful();
        $this->assertNull($new->fresh()->tax_category);
        $told = $this->user->notifications()->count();
        $this->assertGreaterThan(0, $told);

        $this->user->update(['tax_auto_mark' => true]);
        $this->artisan('finance:coach')->assertSuccessful();
        $this->assertSame('craftsman', $new->fresh()->tax_category);
        $this->assertSame($told, $this->user->notifications()->count());
    }

    public function test_tax_bookings_are_recognised_learned_and_turned_down(): void
    {
        $this->book('2026-02-01', -500, 'housing', 'Dachdecker Meier');
        $unknown = $this->book('2026-03-01', -70, 'other', 'Firma Mustermann');
        $suggestions = fn () => collect(TaxSuggestions::between($this->user, $this->account->household_id, now()->startOfYear(), now()));
        $this->assertSame(['craftsman'], $suggestions()->pluck('category')->all());

        $page = Volt::actingAs($this->user)->test('finance.index', ['tab' => 'transactions'])->assertSee('Sieht steuerrelevant aus')->call('setTaxCategory', $unknown->id, 'work');
        $later = $this->book('2026-04-01', -75, 'other', 'Firma Mustermann');
        $row = $suggestions()->first(fn (array $row) => $row['transaction']->is($later));
        $this->assertSame(['work', true], [$row['category'], $row['learned']]);

        $page->call('ignoreTax', $later->id);
        $this->assertTrue($later->fresh()->tax_ignored);
        $this->assertSame(['Dachdecker Meier'], $suggestions()->map(fn (array $row) => $row['transaction']->counterparty)->all());
    }
}
