<?php

namespace Tests\Feature;

use App\Models\Contact;
use App\Models\ContactNote;
use App\Models\GiftIdea;
use App\Models\Household;
use App\Models\Item;
use App\Models\MailAccount;
use App\Models\MailMessage;
use App\Models\TrashEntry;
use App\Models\User;
use App\Support\Life\LifeDates;
use App\Support\Mail\MailSorter;
use App\Support\People\CallerHints;
use App\Support\People\PersonOverview;
use App\Support\People\PhoneNumber;
use App\Support\Security\Vault;
use App\Support\Trash;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Livewire\Volt\Volt;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\CreatesHouseholdMembers;
use Tests\TestCase;

class PersonNotesTest extends TestCase
{
    use CreatesHouseholdMembers, RefreshDatabase;

    private User $user;

    private Household $household;

    private Contact $anna;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(Carbon::parse('2026-12-30 10:00'));
        [$this->user, $this->household] = $this->memberWithHousehold();
        $this->anna = $this->person(['name' => 'Anna Berg', 'phone' => '0171 / 123 45 67', 'email' => 'anna@example.test', 'birthday' => '1990-01-05']);
        $this->actingAs($this->user);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function person(array $attributes): Contact
    {
        return Contact::factory()->create($attributes + ['household_id' => $this->household->id, 'created_by' => $this->user->id, 'birthday' => null]);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function note(array $attributes = []): ContactNote
    {
        return ContactNote::factory()->create($attributes + ['contact_id' => $this->anna->id, 'created_by' => $this->user->id]);
    }

    /**
     * @return array{Authorization: string}
     */
    private function headersFor(User $user): array
    {
        $this->app['auth']->forgetGuards();

        return ['Authorization' => 'Bearer '.$this->postJson('/api/v1/auth/login', ['username' => $user->email, 'password' => 'password', 'device_name' => 'iPhone'])->json('data.token')];
    }

    #[DataProvider('numbers')]
    public function test_numbers_are_recognised_however_they_are_written(string $written, ?string $digits): void
    {
        $this->assertSame($digits, PhoneNumber::digits($written));
    }

    /**
     * @return array<string, array{string, ?string}>
     */
    public static function numbers(): array
    {
        return [
            'national' => ['0171 / 123 45 67', '491711234567'],
            'international' => ['+49 171 1234567', '491711234567'],
            'zero in brackets' => ['+49 (0)171 1234567', '491711234567'],
            'with 00' => ['0043 1 234567', '431234567'],
            'without area code' => ['1234567', null],
            'too short' => ['0110', null],
            'empty' => ['', null],
        ];
    }

    public function test_the_call_screen_shows_name_near_birthday_and_chosen_points_only(): void
    {
        $this->anna->update(['more_phones' => [['label' => 'Arbeit', 'value' => '+43 1 234567']]]);
        $this->note(['body' => 'nach dem Umzug fragen', 'on_call' => true, 'pinned' => true]);
        $this->note(['body' => 'nur für mich']);
        $this->note(['body' => 'geheim', 'on_call' => true, 'confidential' => true]);
        $this->note(['body' => 'erledigt', 'on_call' => true, 'done_at' => now()]);
        $this->person(['name' => 'Ohne Hinweis', 'phone' => '0151 1234567', 'call_hint' => false]);
        $this->person(['name' => 'Ohne Vorwahl', 'phone' => '12345']);

        $rows = CallerHints::for($this->user, $this->household->id);
        // Ascending as numbers: iOS refuses the whole list otherwise.
        $this->assertSame(['431234567', '491711234567'], array_column($rows, 'number'));
        $this->assertSame('Anna Berg · Geburtstag 05.01. · nach dem Umzug fragen', $rows[0]['label']);

        // Another member of the household knows the person, not what I noted.
        $partner = $this->addMemberTo($this->household);
        $this->assertSame('Anna Berg · Geburtstag 05.01.', CallerHints::for($partner, $this->household->id)[0]['label']);

        $this->withHeaders($this->headersFor($this->user));
        $this->getJson('/api/v1/people/callers')->assertOk()->assertJsonPath('data.entries.1.number', '491711234567')->assertJsonPath('data.unreadable', ['Ohne Vorwahl']);
    }

    public function test_notes_are_encrypted_private_and_count_as_contact(): void
    {
        $page = Volt::test('people.notes', ['contactId' => $this->anna->id])
            ->call('write', 'call')->set('note.body', 'Zieht im März um')->set('note.pinned', true)->call('save')
            ->assertHasNoErrors()->assertSee('Zieht im März um');

        $note = ContactNote::sole();
        $this->assertSame(['call', 'in', 'private'], [$note->kind, $note->direction, $note->visibility]);
        $this->assertStringNotContainsString('März', (string) DB::table('contact_notes')->value('body'));
        $this->assertSame('2026-12-30', $this->anna->fresh()->last_contact_on->toDateString());

        $partner = $this->addMemberTo($this->household);
        $this->actingAs($partner);
        Volt::test('people.notes', ['contactId' => $this->anna->id])->assertDontSee('Zieht im März um');
        $note->update(['visibility' => Item::VISIBILITY_SHARED]);
        Volt::test('people.notes', ['contactId' => $this->anna->id])->assertSee('Zieht im März um')->call('delete', $note->id)->assertForbidden();

        $this->actingAs($this->user);
        $page->call('toggleDone', $note->id);
        $this->assertNotNull($note->fresh()->done_at);
        $page->call('turn', $note->id)->set('turnTitle', 'Umzugskarton leihen')->set('turnDue', '2027-01-10')->call('turnNow')->assertHasNoErrors()->assertSee('Umzugskarton leihen');
        $page->call('turn', $note->id)->set('turnInto', 'gift')->set('turnTitle', 'Gutschein')->call('turnNow')->assertHasNoErrors();
        $this->assertSame(['Umzugskarton leihen', 'private', 'Gutschein'], [Item::where('type', Item::TYPE_TODO)->sole()->title, Item::where('type', Item::TYPE_TODO)->sole()->visibility, GiftIdea::sole()->title]);

        // An empty note says nothing, a call without a text does.
        $page->call('write', 'note')->call('save')->assertHasErrors('note.body');
        $page->call('write', 'call')->set('note.direction', 'missed')->call('save')->assertHasNoErrors();
    }

    public function test_a_done_point_shows_again_when_it_is_wanted_on_the_call_screen(): void
    {
        $this->anna->update(['birthday' => null]);
        $note = $this->note(['body' => 'Umzug', 'pinned' => true, 'done_at' => now()]);
        $hint = fn (): string => CallerHints::for($this->user, $this->household->id)[0]['hint'];

        // As the app sends it, without a word about "done".
        $this->withHeaders($this->headersFor($this->user))->putJson("/api/v1/people/notes/{$note->id}", ['body' => 'Umzug', 'pinned' => true, 'on_call' => true])->assertOk();
        $this->assertSame('Umzug', $hint());
        $this->putJson("/api/v1/people/notes/{$note->id}", ['done' => true])->assertOk();
        $this->assertSame('', $hint());
        // Correcting a typo does not open it again.
        $this->putJson("/api/v1/people/notes/{$note->id}", ['body' => 'Umzüge', 'pinned' => true, 'on_call' => true])->assertOk();
        $this->assertSame('', $hint());

        $this->actingAs($this->user);
        $page = Volt::test('people.notes', ['contactId' => $this->anna->id])->call('edit', $note->id)->assertSet('note.done', true)->set('note.done', false)->call('save')->assertHasNoErrors();
        $this->assertSame('Umzüge', $hint());
        $page->call('toggleOnCall', $note->id);
        $this->assertSame('', $hint());
    }

    public function test_confidential_notes_need_the_protected_areas(): void
    {
        $note = $this->note(['body' => 'Diagnose', 'confidential' => true]);
        $open = fn (bool $open): array => (new PersonOverview($this->anna, $this->user, $this->household->id, $open))->all()['timeline'];
        $this->assertSame(['Vertrauliche Notiz', 'Diagnose'], [$open(false)[0]['title'], $open(true)[0]['title']]);

        // The copy on the phone never holds the text, whether the areas are open or not.
        $this->withHeaders($this->headersFor($this->user));
        $this->getJson("/api/v1/people/{$this->anna->id}/overview")->assertOk()->assertJsonPath('data.timeline.0.title', 'Vertrauliche Notiz')->assertDontSee('Diagnose');

        // Confidential excludes the call screen and sharing.
        $this->postJson("/api/v1/people/{$this->anna->id}/notes", ['kind' => 'note', 'body' => 'Kündigung', 'confidential' => true, 'on_call' => true, 'shared' => true])->assertCreated();
        $new = ContactNote::latest('id')->first();
        $this->assertSame([false, 'private'], [$new->on_call, $new->visibility]);

        Trash::delete($this->user, $note);
        $this->assertSame(Vault::HEALTH, TrashEntry::latest('id')->first()->area);
    }

    public function test_the_history_holds_own_mails_from_and_to_the_person(): void
    {
        $account = MailAccount::factory()->create(['user_id' => $this->user->id, 'household_id' => $this->household->id]);
        $mail = fn (array $attributes) => MailMessage::factory()->create($attributes + ['mail_account_id' => $account->id, 'folder' => 'INBOX', 'date' => now()->subDay()]);
        $mail(['subject' => 'Von Anna', 'from_address' => 'Anna@example.test', 'sender_hash' => MailSorter::senderHash('anna@example.test')]);
        $mail(['subject' => 'An Anna', 'folder' => 'Sent', 'to_addresses' => 'Anna <anna@example.test>, b@example.test']);
        $mail(['subject' => 'An Joanna', 'folder' => 'Sent', 'to_addresses' => 'joanna@example.test']);
        $mail(['subject' => 'Von Ben', 'from_address' => 'ben@example.test', 'sender_hash' => MailSorter::senderHash('ben@example.test')]);

        $titles = fn (User $user): array => array_column((new PersonOverview($this->anna, $user, $this->household->id, true))->all()['timeline'], 'title');
        $this->assertEqualsCanonicalizing(['Von Anna', 'An Anna'], $titles($this->user));
        $this->assertSame([], $titles($this->addMemberTo($this->household)));
    }

    public function test_reminders_come_on_the_day(): void
    {
        $this->anna->update(['birthday' => null, 'keep_in_touch_days' => 30, 'last_contact_on' => '2026-11-30']);
        $this->note(['body' => 'nach dem Umzug fragen', 'remind_on' => '2026-12-30']);
        $this->note(['body' => 'geheim', 'confidential' => true, 'remind_on' => '2026-12-30']);
        $this->note(['body' => 'morgen', 'remind_on' => '2026-12-31']);

        $this->assertEqualsCanonicalizing(['👋 Melde dich mal wieder bei Anna Berg', '💬 Anna Berg: nach dem Umzug fragen', '💬 Anna Berg: Vertrauliche Notiz'], array_column(LifeDates::dueForReminder($this->user), 'title'));
        Volt::test('people.index')->assertSee('Melde dich mal wieder');
    }

    public function test_people_from_the_phone_complete_but_never_overwrite(): void
    {
        $this->withHeaders($this->headersFor($this->user));
        $result = $this->postJson('/api/v1/people/import', ['people' => [
            ['name' => 'Anna Berg', 'phones' => [['label' => 'Mobil', 'value' => '+49 171 1234567'], ['label' => 'Arbeit', 'value' => '030 1234567']], 'emails' => [['value' => 'anna@arbeit.test']], 'birthday' => '1991-01-05', 'address' => 'Hauptstr. 1'],
            ['name' => 'Ben', 'phones' => [['label' => '', 'value' => '0151 7654321']]],
        ]])->assertOk()->json('data');

        $this->assertSame([['Ben'], ['Anna Berg']], [$result['created'], $result['completed']]);
        $this->assertSame('birthday', $result['different'][0]['field']);
        $anna = $this->anna->fresh();
        $this->assertSame(['0171 / 123 45 67', '1990-01-05', 'Hauptstr. 1'], [$anna->phone, $anna->birthday->toDateString(), $anna->address]);
        $this->assertSame([['label' => 'Arbeit', 'value' => '030 1234567']], $anna->more_phones);
        $this->assertSame('private', Contact::where('name', 'Ben')->sole()->visibility);

        // A second time changes nothing.
        $this->postJson('/api/v1/people/import', ['people' => [['name' => 'Ben', 'phones' => [['value' => '+49 151 7654321']]]]])->assertJsonPath('data.unchanged', ['Ben']);
        $this->assertSame(2, Contact::count());
    }

    public function test_a_deleted_person_comes_back_with_notes_and_gift_ideas(): void
    {
        $this->withHeaders($this->headersFor($this->user));
        $this->note(['body' => 'mag Tee']);
        $this->anna->giftIdeas()->create(['title' => 'Tasse', 'created_by' => $this->user->id, 'status' => 'idea']);

        $this->deleteJson("/api/v1/people/{$this->anna->id}")->assertOk();
        $this->assertSame([0, 0, 0], [Contact::count(), ContactNote::count(), GiftIdea::count()]);
        $this->assertTrue(Trash::restore(TrashEntry::sole()));
        $this->assertSame(['mag Tee', 'Tasse'], [ContactNote::sole()->body, GiftIdea::sole()->title]);
    }

    public function test_strangers_reach_nothing(): void
    {
        $note = $this->note(['body' => 'mag Tee']);
        [$stranger] = $this->memberWithHousehold();
        $this->withHeaders($this->headersFor($stranger));

        $this->getJson("/api/v1/people/{$this->anna->id}/overview")->assertNotFound();
        $this->getJson("/api/v1/people/notes/{$note->id}")->assertNotFound();
        $this->putJson("/api/v1/people/notes/{$note->id}", ['body' => 'x'])->assertNotFound();
        $this->deleteJson("/api/v1/people/notes/{$note->id}")->assertNotFound();
        $this->postJson("/api/v1/people/notes/{$note->id}/gift", ['title' => 'x'])->assertNotFound();
        $this->getJson('/api/v1/people/callers')->assertOk()->assertJsonPath('data.entries', []);
    }
}
