<?php

namespace Tests\Feature;

use App\Models\CollectionProperty;
use App\Models\User;
use App\Notifications\LifeReminder;
use App\Support\MealSuggestions;
use App\Support\Pantry;
use App\Support\WebPush;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Notification;
use Livewire\Volt\Volt;
use Tests\Concerns\CreatesHouseholdMembers;
use Tests\TestCase;

class CrisisStockTest extends TestCase
{
    use CreatesHouseholdMembers, RefreshDatabase;

    /**
     * @return array<string, string>
     */
    private function headersFor(User $user): array
    {
        $this->app['auth']->forgetGuards();
        $token = $this->postJson('/api/v1/auth/login', ['username' => $user->email, 'password' => 'password', 'device_name' => 'iPhone'])->json('data.token');

        return ['Authorization' => 'Bearer '.$token];
    }

    /**
     * @param  array<string, mixed>  $changes
     */
    private function stockUp(User $user, int $householdId, string $name, array $changes = []): int
    {
        return Pantry::add($user, $householdId, $changes + ['name' => $name, 'kind' => Pantry::KIND_FOOD, 'quantity' => 2.0, 'unit' => 'dose', 'minimum' => null, 'place' => '', 'best_before' => null, 'crisis' => true])->id;
    }

    public function test_the_same_thing_is_kept_apart_by_stock_type_and_use_by_date(): void
    {
        $this->travelTo(Carbon::parse('2027-01-10 12:00'));
        [$user, $household] = $this->memberWithHousehold();
        $normal = $this->stockUp($user, $household->id, 'Linsen', ['crisis' => false]);
        $first = $this->stockUp($user, $household->id, 'Linsen', ['best_before' => '2027-05-01', 'minimum' => 5.0]);
        $second = $this->stockUp($user, $household->id, 'Linsen', ['best_before' => '2028-05-01', 'minimum' => 5.0]);
        $this->assertSame($first, $this->stockUp($user, $household->id, 'Linsen', ['best_before' => '2027-05-01']));

        $rows = Pantry::inventory($user, $household->id)->keyBy(fn (array $row) => $row['item']->id);
        $this->assertCount(3, $rows);
        $this->assertSame([2.0, false], [$rows[$normal]['quantity'], $rows[$normal]['crisis']]);
        $this->assertSame([4.0, true], [$rows[$first]['quantity'], $rows[$first]['crisis']]);
        // Together they are above the minimum of five.
        $this->assertFalse($rows[$first]['low'] || $rows[$second]['low']);

        // Recipes and suggestions see only the normal stock, until something is to be used up.
        $this->assertSame([$normal], Pantry::stock($user, $household->id)->pluck('item.id')->all());
        Pantry::adjust($rows[$normal]['item'], -2);
        $this->assertNotContains('linsen', MealSuggestions::pantry($user, $household->id)['stock']);

        $this->actingAs($user);
        Volt::test('pantry.index')->set('stock', Pantry::RESERVE_CRISIS)->assertSeeInOrder(['Mai 2027', '01.05.2027', 'Mai 2028', '01.05.2028'])
            ->call('release', $first)->assertHasNoErrors();
        $this->assertSame($first, Pantry::match(Pantry::stock($user, $household->id), 'Linsen')['item']->id);
    }

    public function test_an_entry_is_edited_and_moved_to_the_crisis_stock_without_losing_other_fields(): void
    {
        [$user, $household] = $this->memberWithHousehold();
        $this->actingAs($user);
        $id = $this->stockUp($user, $household->id, 'Wasser', ['crisis' => false, 'unit' => 'l', 'quantity' => 1.5]);
        $item = Pantry::inventory($user, $household->id)->sole()['item'];
        $own = CollectionProperty::create(['collection_id' => $item->collection_id, 'name' => 'Marke', 'type' => CollectionProperty::TYPE_TEXT, 'position' => 99]);
        $item->setPropertyValue($own, 'Quelle');
        $item->save();

        Volt::test('pantry.index')->call('edit', $id)->assertSet('entry.quantity', '1,5')
            ->set('entry.crisis', true)->set('entry.best_before', '2029-01-01')->call('save')->assertHasNoErrors()->assertSet('stock', Pantry::RESERVE_CRISIS)->assertSee('Januar 2029');

        $row = Pantry::inventory($user, $household->id)->sole();
        $this->assertSame([$id, 1.5, 'l', true, 'Quelle'], [$row['item']->id, $row['quantity'], $row['unit'], $row['crisis'], $row['item']->propertyValue($own)]);

        [$stranger] = $this->memberWithHousehold();
        $this->actingAs($stranger);
        Volt::test('pantry.index')->call('edit', $id)->assertNotFound();
    }

    public function test_a_page_that_was_open_during_the_update_goes_on(): void
    {
        [$user] = $this->memberWithHousehold();
        $this->actingAs($user);

        foreach (['pantry.index' => ['entry', 'crisis', false], 'places.index' => ['place', 'hint', '']] as $page => [$form, $field, $default]) {
            $component = Volt::test($page)->call('create')->instance();
            $component->{$form} = array_diff_key(['name' => 'Reis'] + $component->{$form}, [$field => true]);
            $component->hydrateKeepsFormsComplete();
            $this->assertSame([$default, 'Reis'], [$component->{$form}[$field], $component->{$form}['name']]);
        }
    }

    public function test_half_a_year_before_the_date_a_reminder_comes_once_a_month(): void
    {
        Notification::fake();
        [$user, $household] = $this->memberWithHousehold();
        $user->forceFill(['reminder_emails' => true, 'notification_prefs' => ['topics' => ['mail' => 'bell']]])->save();
        $this->travelTo(Carbon::parse('2027-01-20 07:15'));
        $id = $this->stockUp($user, $household->id, 'Konserven', ['best_before' => '2027-08-15']);
        $this->stockUp($user, $household->id, 'Milch', ['crisis' => false, 'best_before' => '2027-02-01']);
        $sent = [];
        $this->mock(WebPush::class)->shouldReceive('send')->andReturnUsing(function (User $to, string $title, string $body) use (&$sent): int {
            $sent[] = $title.' '.$body;

            return 1;
        });

        $this->artisan('pantry:crisis-reminders')->assertSuccessful();
        $this->assertSame([], $sent);

        foreach (['2027-02-01', '2027-02-02', '2027-02-28', '2027-03-03', '2027-09-01'] as $day) {
            $this->travelTo(Carbon::parse($day.' 07:15'));
            $this->artisan('pantry:crisis-reminders')->assertSuccessful();
        }

        $this->assertCount(3, $sent);
        $this->assertStringContainsString('15.08.2027 Konserven', $sent[0]);
        $this->assertStringNotContainsString('Milch', implode($sent));
        $this->assertStringContainsString('⚠️', $sent[2]);
        Notification::assertSentToTimes($user, LifeReminder::class, 3);
        $this->assertSame(['mail' => 'bell'], $user->refresh()->notification_prefs['topics']);

        // Used up: nothing left to remind of.
        Pantry::adjust(Pantry::inventory($user, $household->id)->first(fn (array $row) => $row['item']->id === $id)['item'], -2);
        $this->travelTo(Carbon::parse('2027-10-01 07:15'));
        $this->artisan('pantry:crisis-reminders');
        $this->assertCount(3, $sent);
    }

    public function test_the_app_adds_changes_and_releases_crisis_stock(): void
    {
        [$user] = $this->memberWithHousehold();
        $headers = $this->headersFor($user);
        $this->getJson('/api/v1/pantry', $headers)->assertOk()->assertJsonPath('data.items', [])->assertJsonPath('data.has_crisis_stock', true);
        $body = ['name' => 'Kerzen', 'kind' => 'supplies', 'quantity' => 10, 'best_before' => '2030-01-01', 'crisis' => true];
        $id = $this->postJson('/api/v1/pantry', $body, $headers)->assertCreated()->assertJsonPath('data.crisis', true)->json('data.id');
        $this->putJson("/api/v1/pantry/{$id}", ['quantity' => 8] + $body, $headers)->assertOk()->assertJsonPath('data.quantity', 8)->assertJsonPath('data.kind', 'supplies');
        $this->postJson("/api/v1/pantry/{$id}/release", [], $headers)->assertOk()->assertJsonPath('data.crisis', false)->assertJsonPath('data.best_before', '2030-01-01');

        [$other] = $this->memberWithHousehold();
        $this->putJson("/api/v1/pantry/{$id}", $body, $this->headersFor($other))->assertNotFound();
    }
}
