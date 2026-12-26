<?php

namespace Tests\Feature;

use App\Models\CalendarSubscription;
use App\Models\Collection;
use App\Models\Item;
use App\Models\ShoppingList;
use App\Models\ShoppingListEntry;
use App\Models\User;
use App\Support\InAppNotifications;
use App\Support\ShoppingLists;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\Concerns\CreatesHouseholdMembers;
use Tests\TestCase;

class LifeApiTest extends TestCase
{
    use CreatesHouseholdMembers, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(Carbon::parse('2026-09-29 09:00'));
    }

    private function tokenFor(User $user): string
    {
        return $this->postJson('/api/v1/auth/login', ['username' => $user->email, 'password' => 'password', 'device_name' => 'iPhone'])->json('data.token');
    }

    public function test_tasks_are_listed_added_and_ticked_off(): void
    {
        [$user, $household] = $this->memberWithHousehold();
        $headers = ['Authorization' => 'Bearer '.$this->tokenFor($user)];

        $this->postJson('/api/v1/tasks', ['text' => 'Müll rausbringen morgen'], $headers)->assertCreated()
            ->assertJsonPath('data.title', 'Müll rausbringen')->assertJsonPath('data.due', '2026-09-30');
        $this->postJson('/api/v1/tasks', ['text' => 'Steuer heute'], $headers)->assertCreated();

        $this->getJson('/api/v1/tasks?filter=today', $headers)->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.title', 'Steuer');
        $this->getJson('/api/v1/tasks?filter=upcoming', $headers)->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.title', 'Müll rausbringen');

        $task = Item::where('title', 'Steuer')->sole();
        $this->postJson("/api/v1/tasks/{$task->id}/toggle", [], $headers)->assertOk()->assertJsonPath('data.done', true);
        $this->getJson('/api/v1/tasks', $headers)->assertJsonCount(1, 'data');
        $this->getJson('/api/v1/calendar?from=2026-09-29&to=2026-10-05', $headers)->assertOk()->assertJsonPath('data.0.title', 'Müll rausbringen');
        $this->getJson('/api/v1/calendar?from=2026-01-01&to=2026-12-31', $headers)->assertStatus(422);

        // Tasks of another household stay out of reach.
        [, $otherHousehold] = $this->memberWithHousehold();
        $foreign = Item::factory()->todo()->create(['household_id' => $otherHousehold->id, 'collection_id' => Collection::tasksFor($otherHousehold->id)->id]);
        $this->postJson("/api/v1/tasks/{$foreign->id}/toggle", [], $headers)->assertNotFound();
        $this->assertFalse($foreign->fresh()->done);
    }

    public function test_tasks_can_be_edited_and_deleted(): void
    {
        [$user] = $this->memberWithHousehold();
        $headers = ['Authorization' => 'Bearer '.$this->tokenFor($user)];

        $id = $this->postJson('/api/v1/tasks', ['text' => 'Entwurf'], $headers)->assertCreated()->json('data.id');

        $this->putJson("/api/v1/tasks/{$id}", [
            'title' => 'Steuererklärung',
            'due' => '2026-10-15',
            'priority' => 'high',
        ], $headers)->assertOk()
            ->assertJsonPath('data.title', 'Steuererklärung')
            ->assertJsonPath('data.due', '2026-10-15')
            ->assertJsonPath('data.priority', 'high');

        // An invalid priority is rejected.
        $this->putJson("/api/v1/tasks/{$id}", ['priority' => 'urgent'], $headers)->assertStatus(422);

        // Clearing the due date works.
        $this->putJson("/api/v1/tasks/{$id}", ['due' => null], $headers)->assertOk()->assertJsonPath('data.due', null);

        // Deletion removes it from the list.
        $this->deleteJson("/api/v1/tasks/{$id}", [], $headers)->assertOk();
        $this->getJson('/api/v1/tasks', $headers)->assertJsonCount(0, 'data');

        // Another household's task cannot be edited or deleted.
        [, $otherHousehold] = $this->memberWithHousehold();
        $foreign = Item::factory()->todo()->create(['household_id' => $otherHousehold->id, 'collection_id' => Collection::tasksFor($otherHousehold->id)->id]);
        $this->putJson("/api/v1/tasks/{$foreign->id}", ['title' => 'Hack'], $headers)->assertNotFound();
        $this->deleteJson("/api/v1/tasks/{$foreign->id}", [], $headers)->assertNotFound();
    }

    public function test_quick_add_task_accepts_explicit_due_and_priority(): void
    {
        [$user] = $this->memberWithHousehold();
        $headers = ['Authorization' => 'Bearer '.$this->tokenFor($user)];

        $this->postJson('/api/v1/tasks', ['text' => 'Zahnarzt', 'due' => '2026-10-02', 'priority' => 'high'], $headers)->assertCreated()
            ->assertJsonPath('data.title', 'Zahnarzt')
            ->assertJsonPath('data.due', '2026-10-02')
            ->assertJsonPath('data.priority', 'high');
    }

    public function test_calendar_subscriptions_can_be_listed_added_and_removed(): void
    {
        [$user] = $this->memberWithHousehold();
        $headers = ['Authorization' => 'Bearer '.$this->tokenFor($user)];

        $this->getJson('/api/v1/calendar/subscriptions', $headers)->assertOk()->assertJsonCount(0, 'data');

        $id = $this->postJson('/api/v1/calendar/subscriptions', ['name' => 'Feiertage', 'url' => 'https://example.com/feed.ics'], $headers)
            ->assertCreated()->assertJsonPath('data.name', 'Feiertage')->json('data.id');

        // A malformed URL is rejected.
        foreach (['not-a-url', 'http://127.0.0.1:3012/admin', 'http://[::1]/x.ics', 'webcal://localhost/x.ics', 'http://169.254.169.254/latest'] as $address) {
            $this->postJson('/api/v1/calendar/subscriptions', ['name' => 'X', 'url' => $address], $headers)->assertStatus(422);
        }

        $this->getJson('/api/v1/calendar/subscriptions', $headers)->assertOk()->assertJsonCount(1, 'data');

        $this->deleteJson("/api/v1/calendar/subscriptions/{$id}", [], $headers)->assertOk();
        $this->getJson('/api/v1/calendar/subscriptions', $headers)->assertOk()->assertJsonCount(0, 'data');

        // Another member's private feed is neither visible nor removable.
        [$other, $otherHousehold] = $this->memberWithHousehold();
        $foreign = CalendarSubscription::create(['user_id' => $other->id, 'household_id' => $otherHousehold->id, 'name' => 'Fremd', 'url' => 'https://x.test/y.ics', 'visibility' => 'private']);
        $this->deleteJson("/api/v1/calendar/subscriptions/{$foreign->id}", [], $headers)->assertNotFound();
    }

    public function test_shopping_list_notifications_and_net_worth(): void
    {
        [$user, $household] = $this->memberWithHousehold();
        [$other, $otherHousehold] = $this->memberWithHousehold();
        $foreignEntry = ShoppingLists::add(ShoppingList::defaultFor($otherHousehold->id), 'Fremd', null, $other->id);
        InAppNotifications::record($user, 'Rechnung fällig', 'Strom', '/finance');
        $headers = ['Authorization' => 'Bearer '.$this->tokenFor($user)];

        $id = $this->postJson('/api/v1/shopping', ['label' => 'Milch', 'quantity' => '2 l'], $headers)->assertCreated()->json('data.id');
        $this->postJson("/api/v1/shopping/{$id}/toggle", [], $headers)->assertOk()->assertJsonPath('data.checked', true);
        $this->getJson('/api/v1/shopping', $headers)->assertOk()->assertJsonPath('data.items.0.label', 'Milch')->assertJsonCount(1, 'data.items');
        $this->postJson("/api/v1/shopping/{$foreignEntry->id}/toggle", [], $headers)->assertNotFound();
        $this->assertFalse((bool) ShoppingListEntry::find($foreignEntry->id)->checked);

        $this->getJson('/api/v1/notifications', $headers)->assertOk()->assertJsonPath('data.unread', 1)->assertJsonPath('data.items.0.title', 'Rechnung fällig');
        $this->postJson('/api/v1/notifications/read', [], $headers)->assertOk();
        $this->assertSame(0, InAppNotifications::unreadCount($user));

        $this->getJson('/api/v1/net-worth', $headers)->assertOk()->assertJsonPath('data.net', 0);
        $this->getJson('/api/v1/tasks')->assertUnauthorized();
    }

    public function test_a_dictated_line_adds_several_items_to_the_shopping_list(): void
    {
        [$user] = $this->memberWithHousehold();
        $headers = ['Authorization' => 'Bearer '.$this->tokenFor($user)];

        $this->postJson('/api/v1/shopping/quick', ['text' => '2 Liter Milch, Butter und 6 Eier'], $headers)
            ->assertCreated()
            ->assertJsonPath('data.added', 3);

        $items = collect($this->getJson('/api/v1/shopping', $headers)->assertOk()->json('data.items'));
        $this->assertEqualsCanonicalizing(['Milch', 'Butter', 'Eier'], $items->pluck('label')->all());
        $this->assertSame('2 Liter', $items->firstWhere('label', 'Milch')['quantity']);

        // The same item again combines instead of adding a duplicate.
        $this->postJson('/api/v1/shopping/quick', ['text' => 'Butter'], $headers)->assertCreated();
        $this->getJson('/api/v1/shopping', $headers)->assertJsonCount(3, 'data.items');

        $this->postJson('/api/v1/shopping/quick', ['text' => ''], $headers)->assertStatus(422);
    }

    public function test_the_token_in_url_quick_add_works_for_shopping_task_and_inbox(): void
    {
        [$user] = $this->memberWithHousehold();
        $token = $this->tokenFor($user);

        // Shopping: a dictated line adds the items.
        $this->getJson('/api/v1/quick/shopping?token='.$token.'&text='.urlencode('2 Liter Milch und Butter'))
            ->assertCreated()->assertJsonPath('data.added', 2);
        $this->assertSame(2, ShoppingListEntry::count());

        // Task: natural language becomes a to-do.
        $this->getJson('/api/v1/quick/task?token='.$token.'&text='.urlencode('Müll rausbringen'))
            ->assertCreated()->assertJsonPath('data.message', __('Task added: :title', ['title' => 'Müll rausbringen']));

        // Inbox: the universal capture returns a message.
        $this->getJson('/api/v1/quick/inbox?token='.$token.'&text='.urlencode('Idee notieren'))->assertCreated();

        // A wrong token is rejected and an unknown type is a 404.
        $this->getJson('/api/v1/quick/shopping?token=nope&text=Brot')->assertUnauthorized();
        $this->getJson('/api/v1/quick/calendar?token='.$token.'&text=Brot')->assertNotFound();
    }

    public function test_the_quick_add_creates_notes_and_routes_by_keyword(): void
    {
        [$user] = $this->memberWithHousehold();
        $token = $this->tokenFor($user);

        // A note keeps the first line as the title.
        $this->getJson('/api/v1/quick/note?token='.$token.'&text='.urlencode("Idee für den Urlaub\nSizilien im Mai"))
            ->assertCreated()->assertJsonPath('data.message', __('Note added: :title', ['title' => 'Idee für den Urlaub']));
        $this->assertSame(1, Item::where('type', Item::TYPE_NOTE)->where('title', 'Idee für den Urlaub')->count());

        // Auto: a leading keyword picks the target and is stripped from the text.
        $this->getJson('/api/v1/quick/auto?token='.$token.'&text='.urlencode('Aufgabe Müll rausbringen'))
            ->assertCreated()->assertJsonPath('data.message', __('Task added: :title', ['title' => 'Müll rausbringen']));
        $this->getJson('/api/v1/quick/auto?token='.$token.'&text='.urlencode('Notiz Rückruf Steuerberater'))
            ->assertCreated()->assertJsonPath('data.message', __('Note added: :title', ['title' => 'Rückruf Steuerberater']));

        // Auto without a keyword goes to the shopping list and still splits several items.
        $this->getJson('/api/v1/quick/auto?token='.$token.'&text='.urlencode('2 Liter Milch und Butter'))
            ->assertCreated()->assertJsonPath('data.added', 2);
        $this->assertSame(2, ShoppingListEntry::count());
    }
}
