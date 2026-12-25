<?php

namespace Tests\Feature;

use App\Models\Contact;
use App\Models\Household;
use App\Models\Item;
use App\Models\MailAccount;
use App\Models\MailMessage;
use App\Models\Recipe;
use App\Models\User;
use App\Support\Search\DocumentSearch;
use App\Support\Search\EntrySearch;
use App\Support\Search\SearchFilter;
use App\Support\Search\SearchTerm;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Volt\Volt;
use Tests\Concerns\CreatesHouseholdMembers;
use Tests\TestCase;

class SearchPageTest extends TestCase
{
    use CreatesHouseholdMembers, RefreshDatabase;

    private User $user;

    private Household $household;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-12-10 10:00:00');
        [$this->user, $this->household] = $this->memberWithHousehold();
        $this->actingAs($this->user);
    }

    private function page(string $title, string $body = '', string $updated = '2026-12-01'): Item
    {
        $item = Item::factory()->note()->for($this->household)->create(['title' => $title, 'content' => ['body' => $body]]);
        Item::withoutTimestamps(fn () => $item->forceFill(['updated_at' => $updated])->save());

        return $item;
    }

    /**
     * @return list<string>
     */
    private function found(string $term, SearchFilter $filter = new SearchFilter): array
    {
        return array_column((new EntrySearch($this->user, $this->household->id, SearchTerm::parse($term), $filter))->area('pages', 50), 'label');
    }

    public function test_words_phrases_and_exclusions(): void
    {
        $this->page('Heizung warten', 'Der alte Kessel im Keller');
        $this->page('Keller streichen', 'alte Farbe, neuer Kessel');
        $this->page('100% Baumwolle');

        $this->assertEqualsCanonicalizing(['Heizung warten', 'Keller streichen'], $this->found('kessel alte'));
        $this->assertSame(['Heizung warten'], $this->found('"alte kessel"'));
        $this->assertSame(['Heizung warten'], $this->found('„alte Kessel“'));
        $this->assertSame(['Heizung warten'], $this->found('kessel -farbe'));
        $this->assertSame(['100% Baumwolle'], $this->found('0% b'));
        $this->assertSame([], $this->found('1_0'));
        // Only an exclusion is no search.
        $this->assertTrue(SearchTerm::parse('-farbe')->tooShort());
        // Entries without a text are not lost when something is left out.
        $this->assertSame(['100% Baumwolle'], $this->found('baumwolle -kessel'));
    }

    public function test_period_order_and_titles_narrow_the_hits(): void
    {
        $this->page('Notiz', 'Urlaub geplant', '2026-12-08');
        $this->page('Urlaub Ostsee', '', '2026-11-20');
        $this->page('Urlaub Harz', '', '2024-05-01');

        $this->assertSame(['Urlaub Ostsee', 'Urlaub Harz', 'Notiz'], $this->found('urlaub'));
        $this->assertSame(['Notiz', 'Urlaub Ostsee', 'Urlaub Harz'], $this->found('urlaub', SearchFilter::make(order: 'newest')));
        $this->assertSame(['Urlaub Harz', 'Urlaub Ostsee'], $this->found('urlaub', SearchFilter::make(order: 'oldest', titleOnly: true)));
        $this->assertSame(['Notiz'], $this->found('urlaub', SearchFilter::make('week')));
        $this->assertSame(['Urlaub Harz'], $this->found('urlaub', SearchFilter::make('custom', '2024-01-01', '2024-05-01')));
        $this->assertCount(3, $this->found('urlaub', SearchFilter::make('custom', 'gestern', '')));
    }

    public function test_the_page_shows_all_areas_and_filters_them(): void
    {
        foreach (range(1, 7) as $number) {
            $this->page('Garten '.$number);
        }
        Recipe::factory()->for($this->household)->create(['title' => 'Gartensalat']);
        Item::factory()->note()->for($this->household)->privateTo($this->addMemberTo($this->household))->create(['title' => 'Garten geheim']);
        Contact::create(['household_id' => $this->household->id, 'created_by' => $this->user->id, 'name' => 'Frau <b>Gartenmann</b>']);

        $this->get(route('search.index', ['q' => 'garten']))->assertOk()
            // The found word is marked, everything else is escaped.
            ->assertSee('Garten</mark>salat', false)->assertDontSee('geheim')->assertDontSee('<b>', false)->assertSee('&lt;b&gt;', false);

        Volt::test('search.index', ['q' => 'garten'])
            ->set('q', 'garten')->assertSeeHtml('salat')->assertViewHas('found', fn (array $found): bool => count($found['pages']) === 6)
            ->call('choose', 'pages')->assertDontSeeHtml('salat')->assertViewHas('found', fn (array $found): bool => count($found['pages']) === 7)
            ->call('resetFilters')->assertSet('area', '')->assertSeeHtml('salat')
            ->set('q', 'gibtesnicht')->assertSee(__('Nothing found in your entries.'))
            ->set('q', 'g')->assertSee('mindestens zwei Zeichen');
    }

    public function test_the_palette_tells_which_word_its_hits_belong_to(): void
    {
        $this->page('Zahnarzt');

        Volt::test('search-palette')->set('query', 'zahn')->assertSet('served', 'zahn')->assertSee('Zahnarzt')
            ->set('query', 'auto ')->assertSet('served', 'auto')->assertDontSee('Zahnarzt');
    }

    public function test_mails_follow_the_filters(): void
    {
        $account = MailAccount::factory()->create(['user_id' => $this->user->id, 'household_id' => $this->household->id]);
        foreach (['Rechnung alt' => '2024-03-01', 'Rechnung neu' => '2026-12-09', 'Rechnung storniert' => '2026-12-08'] as $subject => $date) {
            MailMessage::factory()->for($account, 'account')->create(['subject' => $subject, 'body_text' => 'Text', 'date' => $date]);
        }

        $find = fn (string $term, SearchFilter $filter): array => array_column(DocumentSearch::search($this->user, 'mail', $term, 10, $filter), 'label');
        $this->assertSame(['Rechnung neu', 'Rechnung storniert', 'Rechnung alt'], $find('rechnung', new SearchFilter));
        $this->assertSame(['Rechnung neu'], $find('rechnung -storniert', SearchFilter::make('month')));
        $this->get(route('search.source', ['source' => 'mail', 'q' => 'rechnung', 'page' => 1, 'period' => 'custom', 'to' => '2025-01-01']))->assertOk()
            ->assertSee('data-count="1"', false)->assertSee('alt')->assertDontSee('neu');
    }

    public function test_the_app_searches_the_same_way(): void
    {
        $this->page('Steuer 2025');
        $headers = ['Authorization' => 'Bearer '.$this->postJson('/api/v1/auth/login', ['username' => $this->user->email, 'password' => 'password', 'device_name' => 'iPhone'])->json('data.token')];

        $this->getJson('/api/v1/find?q=steuer', $headers)->assertOk()->assertJsonPath('data.areas.0.key', 'pages')->assertJsonPath('data.areas.0.hits.0.label', 'Steuer 2025');
        $this->getJson('/api/v1/find?q=steuer&area=pages&period=week', $headers)->assertOk()->assertJsonPath('data.areas', []);
        $this->getJson('/api/v1/find?q=steuer&area=nix', $headers)->assertUnprocessable();
        $this->getJson('/api/v1/find/source/paperless?q=steuer', $headers)->assertNotFound();
    }
}
