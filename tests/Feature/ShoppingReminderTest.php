<?php

namespace Tests\Feature;

use App\Models\ApiToken;
use App\Models\Household;
use App\Models\Item;
use App\Models\ShoppingList;
use App\Models\User;
use App\Support\Shopping\ShoppingReminder;
use App\Support\Shopping\ShoppingTrip;
use App\Support\Today\Decisions;
use App\Support\Today\TaskHandover;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Volt\Volt;
use Tests\Concerns\CreatesHouseholdMembers;
use Tests\TestCase;

class ShoppingReminderTest extends TestCase
{
    use CreatesHouseholdMembers, RefreshDatabase;

    private User $user;

    private Household $household;

    private ShoppingList $list;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2027-01-05 16:01'); // a Tuesday
        [$this->user, $this->household] = $this->memberWithHousehold();
        $this->list = ShoppingList::defaultFor($this->household->id);

        foreach (range(1, 8) as $number) {
            $this->list->entries()->create(['household_id' => $this->household->id, 'label' => 'Artikel '.$number]);
        }
    }

    private function sent(): int
    {
        $this->artisan('shopping:remind')->assertSuccessful();

        return $this->user->notifications()->count();
    }

    public function test_a_full_list_is_asked_about_once_in_a_few_days(): void
    {
        $this->assertSame(1, $this->sent());
        $this->assertStringContainsString('8 Artikel', $this->user->notifications()->first()->data['body']);
        $this->assertSame(1, $this->sent(), 'Not twice in the same hour.');

        $this->travelTo('2027-01-06 16:01');
        $this->assertSame(1, $this->sent());
        $this->travelTo('2027-01-08 16:01');
        $this->assertSame(2, $this->sent());
    }

    public function test_there_is_nothing_to_ask_at_other_times_or_when_it_is_settled(): void
    {
        $this->travelTo('2027-01-05 15:01');
        $this->assertSame(0, $this->sent());
        $this->travelTo('2027-01-10 16:01');
        $this->assertSame(0, $this->sent(), 'Sunday');

        $this->travelTo('2027-01-11 16:01');
        ShoppingReminder::saveHour($this->user, 0);
        $this->assertSame(0, $this->sent());
        ShoppingReminder::saveHour($this->user, 16);

        Decisions::decide($this->user, $this->household->id, 'shopping:'.$this->list->id, 'later');
        $this->assertSame(0, $this->sent(), 'Put off on the overview.');

        $this->travelTo('2027-01-12 16:01');
        $this->actingAs($this->user);
        ShoppingTrip::plan($this->user, $this->list, '2027-01-13');
        $this->assertSame(0, $this->sent(), 'Already planned.');
    }

    public function test_a_button_plans_the_shopping_without_a_session_and_only_that_day(): void
    {
        $buttons = ShoppingReminder::buttons($this->user, $this->list);
        $this->assertSame(['today', 'tomorrow', 'saturday'], array_keys(TaskHandover::answers($buttons)));

        $this->postJson(str_replace('/tomorrow', '/today', $buttons[1]['url']))->assertForbidden();
        $this->postJson($buttons[1]['url'])->assertOk()->assertJsonPath('message', 'Einkaufen ist eingeplant: Morgen');
        $this->assertSame('2027-01-06', ShoppingTrip::for($this->list)?->dueDate());

        $this->postJson($buttons[2]['url'])->assertOk();
        $this->assertSame('2027-01-06', ShoppingTrip::for($this->list)?->dueDate(), 'What is planned stays.');
        $this->assertSame(1, Item::whereNotNull('shopping_list_id')->count());

        $this->travelTo('2027-01-06 08:00');
        $this->postJson($buttons[0]['url'])->assertForbidden();
    }

    public function test_the_list_of_another_household_is_out_of_reach(): void
    {
        [$stranger] = $this->memberWithHousehold();
        $this->postJson(ShoppingReminder::buttons($stranger, $this->list)[0]['url'])->assertOk()->assertJsonPath('message', 'Diesen Eintrag gibt es nicht mehr.');
        $this->assertNull(ShoppingTrip::for($this->list));
    }

    public function test_the_hour_is_chosen_on_the_list_and_in_the_app(): void
    {
        $this->actingAs($this->user);
        Volt::test('shopping-list.index')->call('remindAt', '17');
        $this->assertSame(17, ShoppingReminder::hour($this->user->refresh()));

        $this->withToken(ApiToken::issue($this->user, 'iPhone'));
        $this->getJson('/api/v1/shopping/lists')->assertOk()->assertJsonPath('data.ask.hour', 17);
        $this->putJson('/api/v1/shopping/ask', ['hour' => 14])->assertOk()->assertJsonPath('data', ['from' => 8, 'hour' => 14]);
        $this->putJson('/api/v1/shopping/ask', ['hour' => 3])->assertUnprocessable();
        $this->putJson('/api/v1/shopping/ask', [])->assertUnprocessable();
    }
}
