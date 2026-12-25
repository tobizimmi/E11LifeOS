<?php

namespace Tests\Feature;

use App\Enums\MailCategory;
use App\Models\HouseholdArea;
use App\Models\Item;
use App\Models\MailAccount;
use App\Models\MailMessage;
use App\Models\MealPlan;
use App\Models\Recipe;
use App\Models\User;
use App\Support\Mail\MailDates;
use App\Support\MealRules;
use App\Support\MealSuggestions;
use App\Support\Today\TaskHandover;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Livewire\Volt\Volt;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\CreatesHouseholdMembers;
use Tests\TestCase;

class MailDatesAndMealRulesTest extends TestCase
{
    use CreatesHouseholdMembers, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(Carbon::parse('2026-12-23 12:00')); // a Wednesday
    }

    private function mail(User $user, string $subject, string $body, array $attributes = []): MailMessage
    {
        $account = MailAccount::where('user_id', $user->id)->first() ?? MailAccount::factory()->create(['user_id' => $user->id, 'household_id' => $user->currentHousehold()->id]);

        return MailMessage::factory()->create($attributes + ['mail_account_id' => $account->id, 'folder' => 'INBOX', 'subject' => $subject, 'body_text' => $body, 'date' => now()->subHour(), 'category' => MailCategory::Personal]);
    }

    /**
     * @return array<string, array{string, string, list<array{string, string, ?string, ?int}>}>
     */
    public static function mails(): array
    {
        return [
            'appointment and reply' => ['Einladung zum Elternabend', "Liebe Eltern,\n\nder Elternabend findet am Mittwoch, 14. Januar um 19 Uhr in der Aula statt. Bitte geben Sie die Rückmeldung bis zum 9.1. ab.", [['Frist: Einladung zum Elternabend', '2027-01-09', null, null], ['Elternabend', '2027-01-14', '19:00', null]]],
            'a range is one event' => ['Klassenfahrt 4b', "Die Klassenfahrt geht vom 12.5. bis 14.5.2027.\n- Geld bis spätestens 1. März überweisen", [['Frist: Klassenfahrt 4b', '2027-03-01', null, null], ['Klassenfahrt (bis 14.5.)', '2027-05-12', null, null]]],
            'invoice' => ['Ihre Rechnung', "Rechnungsdatum: 20.12.2026\nBetrag 12.50 Euro, zahlbar bis 08.01.2027.", [['Frist: Ihre Rechnung', '2027-01-08', null, null]]],
            'quoted mails do not count' => ['Re: Kaffee', "Passt es am 3.1. von 15 bis 17 Uhr?\n\nAm 20.12.2026 um 10:00 schrieb Alex:\n> am 5.1. um 9 Uhr", [['Kaffee', '2027-01-03', '15:00', 120]]],
            'numbers that are no dates' => ['Version 1.2.3', 'Update 1.2.3 kostet 1.299 Euro, IP 10.1.2.4, Tel. 0911 12.34.56, erschienen am 2.10.2025.', []],
        ];
    }

    /**
     * @param  list<array{string, string, ?string, ?int}>  $expected
     */
    #[DataProvider('mails')]
    public function test_dates_and_deadlines_are_found_in_a_mail(string $subject, string $body, array $expected): void
    {
        [$user, $household] = $this->memberWithHousehold();

        $this->assertSame($expected, array_map(fn (array $row): array => [$row['title'], $row['date'], $row['time'], $row['minutes']], MailDates::in($this->mail($user, $subject, $body), $household->id)));
    }

    public function test_a_date_goes_into_the_calendar_of_whoever_looks_after_it_and_can_be_undone(): void
    {
        [$user, $household] = $this->memberWithHousehold();
        $other = $this->addMemberTo($household);
        HouseholdArea::create(['household_id' => $household->id, 'user_id' => $other->id, 'name' => 'Schule', 'icon' => '🎒', 'words' => ['eltern', 'schule']]);
        $mail = $this->mail($user, 'Einladung', 'Der Elternabend ist am 14.1. von 19 bis 20:30 Uhr.', ['message_id' => 'abc@schule']);
        $this->actingAs($user);
        $key = MailDates::in($mail, $household->id)[0]['key'];

        $component = Volt::test('mail.index')->call('open', $mail->id)->assertSee('Termine in dieser Mail')->call('takeDate', $mail->id, $key)->assertSee('Im Kalender');
        $task = Item::where('type', Item::TYPE_TODO)->sole();
        $this->assertSame(['Elternabend', '2027-01-14', '19:00', 90], [$task->title, $task->dueDate(), $task->due_time, $task->estimate_minutes]);
        $this->assertSame($other->id, (int) $task->propertyValue(TaskHandover::assigneeProperty($task)));
        $this->assertStringContainsString('abc%40schule', $task->body());

        $component->call('takeDate', $mail->id, $key); // Not twice.
        $this->assertSame(1, Item::where('type', Item::TYPE_TODO)->count());
        $component->call('undoDate', $task->id);
        $this->assertNull($task->fresh());

        $component->call('takeDate', $mail->id, $key, true);
        $this->assertTrue(Item::where('type', Item::TYPE_TODO)->sole()->isPrivate());

        $newsletter = $this->mail($user, 'Angebote', 'Nur bis 14.1. alles billiger', ['category' => MailCategory::Newsletter]);
        $this->assertSame([], MailDates::in($newsletter, $household->id));
        $this->actingAs($other);
        Volt::test('mail.index')->call('takeDate', $mail->id, $key);
        $this->assertSame(1, Item::where('type', Item::TYPE_TODO)->count());
    }

    private function recipe(int $householdId, User $user, string $title, string $ingredient): Recipe
    {
        return Recipe::factory()->create(['household_id' => $householdId, 'created_by' => $user->id, 'title' => $title, 'ingredients' => [['name' => $ingredient, 'amount' => 1, 'unit' => 'Stück']], 'meal_types' => ['dinner']]);
    }

    public function test_suggestions_keep_to_the_fixed_patterns(): void
    {
        [$user, $household] = $this->memberWithHousehold();
        foreach (range(1, 12) as $number) {
            $this->recipe($household->id, $user, 'Schnitzel '.$number, 'Schweinefleisch')->ratings()->create(['user_id' => $user->id, 'rating' => 5]);
        }
        $pizza = $this->recipe($household->id, $user, 'Pizza Funghi', 'Champignons');
        $veggie = [$this->recipe($household->id, $user, 'Linsensuppe', 'Linsen')->id, $this->recipe($household->id, $user, 'Gemüsepfanne', 'Zucchini')->id];
        $this->actingAs($user);

        Volt::test('recipes.rules')->set('open', true)->set('days.5', 'Pizza')->set('veggie', 3)->call('save')->assertSee('Freitag: Pizza · 3-mal pro Woche vegetarisch');

        // Monday to Sunday of the next week; one of the three vegetarian dinners is the pizza.
        $dates = array_map(fn (int $day): string => Carbon::parse('2026-12-28')->addDays($day)->toDateString(), range(0, 6));
        $suggested = array_map(fn (array $row): int => $row['recipe']->id, MealSuggestions::forDates($user, $household->id, $dates, mealType: 'dinner'));
        $this->assertSame($pizza->id, $suggested['2027-01-01']);
        $this->assertEmpty(array_diff($veggie, $suggested));

        // What is planned already counts.
        MealPlan::factory()->create(['household_id' => $household->id, 'created_by' => $user->id, 'recipe_id' => $veggie[0], 'date' => '2026-12-28', 'meal_type' => 'dinner']);
        $this->assertCount(1, MealSuggestions::forDates($user, $household->id, ['2027-01-01'], mealType: 'dinner'));
        $this->assertStringContainsString('Tag 5: Pizza', (string) MealRules::of($household->id)->prompt());

        Volt::test('recipes.rules')->set('days.5', '')->set('veggie', 0)->call('save');
        $this->assertTrue(MealRules::of($household->id)->isEmpty());
        $this->assertNull($household->fresh()->meal_rules);
    }
}
