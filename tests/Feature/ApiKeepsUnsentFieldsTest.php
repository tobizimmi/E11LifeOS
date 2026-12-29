<?php

namespace Tests\Feature;

use App\Models\BusinessProfile;
use App\Models\CareerEntry;
use App\Models\Collection;
use App\Models\Contact;
use App\Models\EmergencyEntry;
use App\Models\Expense;
use App\Models\ExpenseGroup;
use App\Models\ExpenseMember;
use App\Models\Financing;
use App\Models\Habit;
use App\Models\Household;
use App\Models\Item;
use App\Models\Kid;
use App\Models\KidChore;
use App\Models\Learning;
use App\Models\LoyaltyCard;
use App\Models\Meter;
use App\Models\OdysseyPlan;
use App\Models\PageRevision;
use App\Models\Place;
use App\Models\Portfolio;
use App\Models\PortfolioPosition;
use App\Models\Product;
use App\Models\RealEstate;
use App\Models\RealEstateDraw;
use App\Models\RealEstateHandover;
use App\Models\RealEstateSubsidy;
use App\Models\RealEstateTenant;
use App\Models\SavingsGoal;
use App\Models\SavingsPlan;
use App\Models\Trip;
use App\Models\TripBooking;
use App\Models\User;
use App\Models\WishlistItem;
use App\Support\CardCode;
use Closure;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Livewire\Volt\Volt;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\CreatesHouseholdMembers;
use Tests\TestCase;

/**
 * Nothing may get lost silently between app and browser: a change over the API only touches the
 * fields that were sent, for every kind of record the app can edit.
 */
class ApiKeepsUnsentFieldsTest extends TestCase
{
    use CreatesHouseholdMembers, RefreshDatabase;

    /**
     * Per kind: creates a completely filled record and gives its address and the least the app has to send.
     *
     * @return array<string, array{Closure(User, Household): array{Model, string, array<string, mixed>}}>
     */
    public static function records(): array
    {
        $own = fn (User $user, Household $household): array => ['household_id' => $household->id, 'created_by' => $user->id];

        return [
            'person' => [fn ($u, $h) => [$m = Contact::factory()->create($own($u, $h) + ['name' => 'Oma', 'relation' => 'Familie', 'birthday' => '1950-05-01', 'birth_year_known' => false, 'anniversary' => '1975-06-07', 'anniversary_label' => 'Hochzeitstag', 'phone' => '1', 'email' => 'o@example.test', 'address' => 'Weg 1', 'notes' => 'N']), "people/{$m->id}", ['name' => 'Oma Anna']]],
            'place' => [fn ($u, $h) => [$m = Place::factory()->create($own($u, $h) + ['name' => 'Eis', 'category' => 'cafe', 'cuisine' => 'x', 'address' => 'A', 'city' => 'C', 'url' => 'https://example.test', 'phone' => '1', 'price_level' => 2, 'recommended_by' => 'B', 'notes' => 'N']), "places/{$m->id}", ['name' => 'Eisdiele', 'category' => 'cafe']]],
            'wish' => [fn ($u, $h) => [$m = WishlistItem::factory()->create($own($u, $h) + ['title' => 'Rad', 'price' => 500, 'priority' => 'want', 'category' => 'other', 'reason' => 'R', 'url' => 'https://example.test/rad', 'wanted_by' => '2030-01-01', 'tracked_price' => 480, 'lowest_price' => 450]), "wishlist/{$m->id}", ['title' => 'Fahrrad', 'priority' => 'want', 'category' => 'other']]],
            'loyalty card' => [fn ($u, $h) => [$m = LoyaltyCard::factory()->create($own($u, $h) + ['name' => 'Karte', 'code' => '123', 'code_format' => CardCode::FORMATS[0], 'color' => '#112233', 'notes' => 'N', 'link_url' => 'https://example.test', 'details' => [['label' => 'Nr', 'value' => '1']]]), "cards/{$m->id}", ['name' => 'Karte 2', 'code' => '123', 'code_format' => CardCode::FORMATS[0]]]],
            'learning' => [fn ($u, $h) => [$m = Learning::factory()->create($own($u, $h) + ['title' => 'T', 'body' => 'B', 'kind' => 'experience', 'area' => 'self', 'source' => 'S']), "learnings/{$m->id}", ['title' => 'T2', 'kind' => 'experience', 'area' => 'self']]],
            'habit' => [fn ($u, $h) => [$m = Habit::factory()->create(['user_id' => $u->id, 'name' => 'Wasser', 'icon' => '💧', 'type' => 'count', 'target' => 8, 'unit' => 'Gläser', 'schedule' => 'daily', 'reminder_at' => '08:30']), "habits/{$m->id}", ['name' => 'Wasser trinken', 'type' => 'count', 'target' => 8, 'schedule' => 'daily']]],
            'kid' => [fn ($u, $h) => [$m = Kid::factory()->create(['household_id' => $h->id, 'name' => 'Mia', 'emoji' => '🦊', 'birth_date' => '2018-03-04', 'weekly_allowance' => 3, 'allowance_day' => 5, 'auto_approve' => true, 'goal_title' => 'Lego', 'goal_amount' => 40]), "kids/{$m->id}", ['name' => 'Mia M.']]],
            'chore' => [function ($u, $h) {
                $kid = Kid::factory()->create(['household_id' => $h->id]);
                $m = KidChore::factory()->create(['household_id' => $h->id, 'kid_id' => $kid->id, 'title' => 'Müll', 'emoji' => '🗑️', 'reward' => 1, 'frequency' => 'weekly', 'active' => false]);

                return [$m, "kid-chores/{$m->id}", ['title' => 'Müll rausbringen', 'reward' => 1, 'frequency' => 'weekly']];
            }],
            'emergency entry' => [fn ($u, $h) => [$m = EmergencyEntry::create(['user_id' => $u->id, 'section' => 'documents', 'kind' => 'custom', 'title' => 'Pass', 'details' => 'D', 'location' => 'Safe', 'expires_on' => '2030-01-01', 'remind_days' => 90]), "emergency/entries/{$m->id}", ['title' => 'Reisepass']]],
            'meter' => [fn ($u, $h) => [$m = Meter::factory()->create($own($u, $h) + ['name' => 'Strom', 'kind' => 'electricity', 'number' => '42', 'price_per_unit' => 0.3, 'base_fee_monthly' => 9, 'monthly_advance' => 70]), "house/meters/{$m->id}", ['name' => 'Strom Haus', 'kind' => $m->kind]]],
            'savings goal' => [fn ($u, $h) => [$m = SavingsGoal::factory()->create(['user_id' => $u->id, 'name' => 'Urlaub', 'icon' => '🏖️', 'target_amount' => 1000, 'saved_amount' => 300, 'target_date' => '2030-01-01']), "net-worth/goals/{$m->id}", ['name' => 'Sommerurlaub', 'target_amount' => 1000]]],
            'portfolio' => [fn ($u, $h) => [$m = Portfolio::factory()->create(['user_id' => $u->id, 'name' => 'Depot', 'description' => 'D', 'broker' => 'Bank', 'color' => '#123456']), "portfolios/{$m->id}", ['name' => 'Mein Depot']]],
            'savings plan' => [fn ($u, $h) => [$m = SavingsPlan::create(['portfolio_id' => $p = Portfolio::factory()->create(['user_id' => $u->id])->id, 'symbol' => 'VWCE.DE', 'name' => 'Mein Weltfonds', 'amount' => 50, 'frequency' => 'monthly', 'day_of_month' => 1, 'next_date' => '2030-01-01']), "savings-plans/{$m->id}", ['portfolio_id' => $p, 'symbol' => 'VWCE.DE', 'amount' => 75, 'frequency' => 'monthly', 'day_of_month' => 1]]],
            'product' => [fn ($u, $h) => [BusinessProfile::factory()->create(['user_id' => $u->id, 'household_id' => $h->id]) ? $m = Product::factory()->create(['user_id' => $u->id, 'household_id' => $h->id, 'name' => 'Beratung', 'description' => 'D', 'unit' => 'h', 'unit_price' => 90, 'vat_rate' => 19]) : null, "business/products/{$m->id}", ['name' => 'Beratung vor Ort', 'unit_price' => 95, 'vat_rate' => 19]]],
            'career entry' => [fn ($u, $h) => [$m = CareerEntry::factory()->create(['user_id' => $u->id, 'household_id' => $h->id, 'type' => 'contract', 'title' => 'Job', 'organization' => 'O', 'location' => 'L', 'starts_on' => '2020-01-01', 'ends_on' => '2030-01-01', 'description' => 'D', 'details' => ['salary' => '1', 'notice_period' => '3 Monate']]), "career/{$m->id}", ['type' => 'contract', 'title' => 'Neuer Job']]],
            'financing' => [fn ($u, $h) => [$m = Financing::factory()->create(['user_id' => $u->id, 'household_id' => $h->id, 'kind' => 'consumer', 'name' => 'Küche', 'lender' => 'Bank', 'contract_number' => 'C1', 'amount' => 5000, 'down_payment' => 500, 'interest_rate' => 3.5, 'monthly_rate' => 100, 'final_payment' => 200, 'starts_on' => '2024-01-01', 'term_months' => 48, 'balance' => 3000, 'balance_on' => '2025-01-01', 'cancel_by' => '2030-01-01', 'remind_days' => 30, 'notes' => 'N']), "financing/{$m->id}", ['kind' => $m->kind, 'name' => 'Neue Küche', 'amount' => 5000, 'monthly_rate' => 100, 'starts_on' => '2024-01-01', 'remind_days' => 30]]],
            'draw' => [fn ($u, $h) => [$m = RealEstateDraw::create(['real_estate_id' => $e = self::estate($u, $h), 'source' => 'equity', 'label' => 'Rate', 'planned_amount' => 100, 'planned_on' => '2025-01-01', 'actual_amount' => 90, 'actual_on' => '2025-01-02', 'notes' => 'N']), "real-estate/{$e}/draws/{$m->id}", ['source' => 'equity', 'label' => 'Rate 1']]],
            'subsidy' => [fn ($u, $h) => [$m = RealEstateSubsidy::create(['real_estate_id' => $e = self::estate($u, $h), 'program' => 'KfW', 'title' => 'T', 'kind' => 'grant', 'amount' => 100, 'status' => 'applied', 'deadline_on' => '2030-01-01', 'applied_on' => '2025-01-01', 'approved_on' => '2025-02-01', 'paid_on' => '2025-03-01', 'notes' => 'N']), "real-estate/{$e}/subsidies/{$m->id}", ['program' => 'KfW', 'title' => 'T2', 'kind' => 'grant', 'status' => 'applied']]],
            'tenant' => [fn ($u, $h) => [$m = RealEstateTenant::factory()->create(['real_estate_id' => $e = self::estate($u, $h), 'unit' => 'EG', 'name' => 'Mieter', 'email' => 'm@example.test', 'phone' => '1', 'persons' => 3, 'area' => 70, 'move_in_on' => '2024-01-01', 'cold_rent' => 700, 'utilities_advance' => 150, 'deposit' => 1400, 'lease_end_on' => '2030-01-01', 'notice_months' => 6, 'rent_adjustment' => 'index', 'index_base' => 117.4, 'index_base_month' => '2024-01-01', 'due_day' => 5, 'notes' => 'N']), "real-estate/{$e}/tenants/{$m->id}", ['name' => 'Mieterin', 'move_in_on' => '2024-01-01', 'cold_rent' => 700]]],
            'handover' => [fn ($u, $h) => [$m = RealEstateHandover::create(['real_estate_id' => $e = self::estate($u, $h), 'created_by' => $u->id, 'kind' => 'move_in', 'handed_over_on' => '2025-01-01', 'notes' => 'N', 'meters' => [['label' => 'Strom', 'number' => '1', 'reading' => '2']], 'keys' => [['label' => 'Haus', 'count' => 2]], 'rooms' => [['label' => 'Bad', 'ok' => false, 'notes' => 'Riss']], 'photos' => []]), "real-estate/{$e}/handovers/{$m->id}", ['kind' => 'move_in', 'handed_over_on' => '2025-01-02', 'meters' => $m->meters, 'keys' => $m->keys, 'rooms' => $m->rooms]]],
            'trip booking' => [fn ($u, $h) => [$m = TripBooking::factory()->create(['trip_id' => $t = Trip::factory()->create($own($u, $h))->id, 'kind' => 'hotel', 'title' => 'Hotel', 'provider' => 'P', 'starts_at' => '2030-01-01 14:00', 'ends_at' => '2030-01-03 10:00', 'reference' => 'R', 'cost' => 120, 'notes' => 'N']), "trips/{$t}/booking-list/{$m->id}", ['kind' => 'hotel', 'title' => 'Hotel Meer', 'paid' => true, 'currency' => 'EUR']]],
            'odyssey plan' => [fn ($u, $h) => [OdysseyPlan::factory()->create(['user_id' => $u->id, 'household_id' => $h->id, 'variant' => $v = OdysseyPlan::VARIANTS[0], 'title' => 'T', 'summary' => 'S', 'years' => ['1', '2'], 'year_dates' => ['2030-01-01', ''], 'questions' => ['Q'], 'next_step' => 'N', 'weather' => 'W', 'gauges' => ['resources' => 3]]), "odyssey/{$v}", ['title' => 'T2']]],
        ];
    }

    private static function estate(User $user, Household $household): int
    {
        return RealEstate::factory()->create(['created_by' => $user->id, 'household_id' => $household->id])->id;
    }

    private function signIn(User $user): void
    {
        $this->withToken($this->postJson('/api/v1/auth/login', ['username' => $user->email, 'password' => 'password', 'device_name' => 'iPhone'])->json('data.token'));
        $this->postJson('/api/v1/auth/confirm-password', ['password' => 'password'])->assertOk();
    }

    /**
     * @param  Closure(User, Household): array{Model, string, array<string, mixed>}  $make
     */
    #[DataProvider('records')]
    public function test_a_change_leaves_the_other_fields_alone(Closure $make): void
    {
        [$user, $household] = $this->memberWithHousehold();
        foreach (['recipes', 'portfolio', 'smart_home'] as $addon) {
            $household->setAddon($addon, true);
        }
        [$record, $path, $sent] = $make($user, $household);
        $before = $record->fresh()?->attributesToArray() ?? [];

        $this->signIn($user);
        $this->putJson('/api/v1/'.$path, $sent)->assertSuccessful();

        $after = $record->fresh()?->attributesToArray() ?? [];
        $ignored = [...$sent, 'updated_at' => 1];
        $this->assertEquals(array_diff_key($before, $ignored), array_diff_key($after, $ignored));
        $this->assertNotEquals($before, [...$after, 'updated_at' => $before['updated_at'] ?? null], 'The change itself arrived.');
    }

    public function test_the_note_and_split_of_a_shared_expense_stay(): void
    {
        [$user, $household] = $this->memberWithHousehold();
        $group = ExpenseGroup::factory()->create(['household_id' => $household->id, 'created_by' => $user->id]);
        [$anna, $ben] = [ExpenseMember::create(['expense_group_id' => $group->id, 'name' => 'Anna']), ExpenseMember::create(['expense_group_id' => $group->id, 'name' => 'Ben'])];
        $expense = Expense::factory()->create(['expense_group_id' => $group->id, 'paid_by' => $anna->id, 'title' => 'Essen', 'amount' => 30, 'split_mode' => 'shares', 'category' => 'food', 'notes' => 'Pizza']);
        $expense->shares()->create(['expense_member_id' => $anna->id, 'value' => 2, 'amount' => 20]);
        $expense->shares()->create(['expense_member_id' => $ben->id, 'value' => 1, 'amount' => 10]);

        $this->signIn($user);
        $this->putJson("/api/v1/splits/{$group->id}/expenses/{$expense->id}", ['title' => 'Abendessen', 'amount' => 60, 'paid_by' => $anna->id, 'spent_on' => '2026-01-01'])->assertOk();

        $expense->refresh();
        $this->assertSame(['Abendessen', 'Pizza', 'shares'], [$expense->title, $expense->notes, $expense->split_mode]);
        $this->assertEquals([40, 20], $expense->shares()->orderBy('id')->pluck('amount')->all());
    }

    public function test_a_position_keeps_its_note_and_follows_its_bookings(): void
    {
        [$user, $household] = $this->memberWithHousehold();
        $household->setAddon('portfolio', true);
        $portfolio = Portfolio::factory()->create(['user_id' => $user->id, 'broker' => 'Bank']);
        $common = ['portfolio_id' => $portfolio->id, 'name' => 'Fonds', 'currency' => 'EUR', 'quantity' => 3, 'avg_buy_price' => 33.3333, 'notes' => 'Wichtig'];
        $manual = PortfolioPosition::create(['symbol' => 'AAA', 'manual' => true] + $common);
        $booked = PortfolioPosition::create(['symbol' => 'BBB', 'manual' => false] + $common);

        $this->signIn($user);
        // What apps up to build 90 send, whatever was changed.
        foreach ([$manual, $booked] as $position) {
            $this->putJson("/api/v1/positions/{$position->id}", ['symbol' => $position->symbol, 'name' => 'Weltfonds', 'quantity' => 3, 'avg_buy_price' => 33.3333, 'currency' => 'EUR', 'notes' => null])->assertOk();
            $this->assertSame('Wichtig', $position->refresh()->notes);
        }
        $this->assertNull($booked->cost_basis_override);
        $this->putJson("/api/v1/portfolios/{$portfolio->id}", ['name' => 'Depot', 'broker' => null])->assertOk();
        $this->assertSame('Bank', $portfolio->refresh()->broker);

        $this->putJson("/api/v1/positions/{$booked->id}", ['avg_buy_price' => 30])->assertOk();
        $this->assertEqualsWithDelta(30, (float) $booked->refresh()->cost_basis_override, 0.001);
    }

    public function test_the_text_of_an_entry_does_not_replace_its_other_contents(): void
    {
        [$user, $household] = $this->memberWithHousehold();
        $collection = Collection::factory()->create(['household_id' => $household->id, 'created_by' => $user->id]);
        $entry = Item::factory()->create(['household_id' => $household->id, 'created_by' => $user->id, 'collection_id' => $collection->id, 'type' => Item::TYPE_ENTRY, 'content' => ['body' => 'Alt', 'subtasks' => [['title' => 'Eins', 'done' => false]]]]);

        $this->signIn($user);
        $this->putJson("/api/v1/items/{$entry->id}", ['content' => ['body' => 'Neu']])->assertOk();

        $this->assertEquals(['body' => 'Neu', 'subtasks' => [['title' => 'Eins', 'done' => false]]], $entry->refresh()->content);
    }

    public function test_an_emptied_page_can_always_be_brought_back(): void
    {
        [$user, $household] = $this->memberWithHousehold();
        $page = Item::factory()->create(['household_id' => $household->id, 'created_by' => $user->id, 'type' => Item::TYPE_NOTE, 'title' => 'Seite', 'content' => ['body' => 'Anfang']]);

        $this->signIn($user);
        $this->putJson("/api/v1/pages/{$page->id}", ['body' => 'Viel neuer Text'])->assertOk();
        $this->putJson("/api/v1/pages/{$page->id}", ['body' => ''])->assertOk();

        $this->assertSame(['Anfang', 'Viel neuer Text'], PageRevision::where('item_id', $page->id)->orderBy('id')->pluck('body')->all());
    }

    public function test_ticking_a_box_keeps_the_look_of_the_page(): void
    {
        [$user, $household] = $this->memberWithHousehold();
        $page = Item::factory()->create(['household_id' => $household->id, 'created_by' => $user->id, 'type' => Item::TYPE_NOTE, 'title' => 'Seite', 'content' => ['body' => '- [ ] Eins', 'wide' => true]]);

        Auth::login($user);
        Volt::actingAs($user)->test('pages.index', ['item' => $page->id])->call('toggleTask', 0);

        $this->assertEquals(['body' => '- [x] Eins', 'wide' => true], $page->refresh()->content);
    }
}
