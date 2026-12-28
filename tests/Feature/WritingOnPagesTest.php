<?php

namespace Tests\Feature;

use App\Models\Household;
use App\Models\Item;
use App\Models\User;
use App\Support\PageLook;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Volt\Volt;
use Tests\Concerns\CreatesHouseholdMembers;
use Tests\TestCase;

/**
 * Writing right on a page: everything saves itself, a new page starts to exist with its first words.
 */
class WritingOnPagesTest extends TestCase
{
    use CreatesHouseholdMembers, RefreshDatabase;

    private User $user;

    private Household $household;

    protected function setUp(): void
    {
        parent::setUp();
        [$this->user, $this->household] = $this->memberWithHousehold();
        $this->actingAs($this->user);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function page(string $title, array $attributes = []): Item
    {
        return Item::factory()->for($this->household)->create($attributes + ['type' => Item::TYPE_NOTE, 'title' => $title, 'created_by' => $this->user->id, 'content' => ['body' => 'Alt', 'look' => ['wide' => '1']]]);
    }

    public function test_tapping_into_the_text_writes_and_saves_without_a_form(): void
    {
        $page = $this->page('Garten');

        Volt::test('pages.index', ['item' => $page->id])->assertSee('Alt')->call('write')->assertSet('writing', true)->assertSet('body', 'Alt')
            ->call('autosave', 'Garten 2027', 'Neu')
            ->call('finishWriting', 'Garten 2027', 'Neu und mehr')->assertSet('writing', false)->assertSee('Neu und mehr');

        $this->assertSame(['Garten 2027', 'Neu und mehr'], [$page->fresh()->title, $page->fresh()->body()]);
        // What else belongs to the page stays, also after saving in the form.
        $this->assertTrue(PageLook::isWide($page->fresh()));
        Volt::test('pages.index', ['item' => $page->id])->call('edit', $page->id)->set('body', 'Im Formular')->call('save');
        $this->assertTrue(PageLook::isWide($page->fresh()));
    }

    public function test_a_new_page_exists_with_its_first_words(): void
    {
        $parent = $this->page('Haus', ['visibility' => Item::VISIBILITY_PRIVATE]);
        $this->get(route('pages.index', ['create' => 1, 'parent' => $parent->id]))->assertOk();
        $this->assertSame(1, Item::where('type', Item::TYPE_NOTE)->count());

        $page = Volt::test('pages.index')->call('compose')->call('autosave', '', '');
        $this->assertSame(1, Item::where('type', Item::TYPE_NOTE)->count());

        $page->set('parentId', $parent->id)->set('isPrivate', true)->call('autosave', '', 'Erste Worte');
        $new = Item::where('title', 'Ohne Titel')->firstOrFail();
        $this->assertSame([$parent->id, 'Erste Worte', true], [$new->parent_id, $new->body(), $new->isPrivate()]);

        $page->call('autosave', 'Keller', 'Erste Worte und mehr');
        $this->assertSame('Keller', $new->fresh()->title);
        $this->assertSame(2, Item::where('type', Item::TYPE_NOTE)->count());
    }

    public function test_a_page_below_is_made_while_writing(): void
    {
        $page = $this->page('Haus', ['visibility' => Item::VISIBILITY_PRIVATE]);
        $this->page('Keller');
        $writing = Volt::test('pages.index', ['item' => $page->id])->call('write')->call('addSubpage', 'Keller', "- Regal\n")->assertReturned(['title' => 'Keller 2']);

        $below = Item::where('title', 'Keller 2')->firstOrFail();
        $this->assertSame([$page->id, "- Regal\n", true], [$below->parent_id, $below->body(), $below->isPrivate()]);
        $writing->call('addSubpage', '  ')->assertReturned(null);
    }

    public function test_only_known_looks_are_accepted(): void
    {
        $page = $this->page('Haus');
        Volt::test('pages.index', ['item' => $page->id])->call('setLook', 'cover', 'ocean')->call('setLook', 'wide', '')->assertHasNoErrors();
        $this->assertSame(['cover' => 'ocean'], PageLook::of($page->fresh()));
        $this->assertSame('Alt', $page->fresh()->body());
        Volt::test('pages.index', ['item' => $page->id])->call('setLook', 'cover', 'x" onclick="')->assertStatus(422);
    }

    public function test_a_page_of_somebody_else_stays_closed(): void
    {
        $partner = $this->addMemberTo($this->household);
        $page = $this->page('Geheim', ['visibility' => Item::VISIBILITY_PRIVATE, 'created_by' => $partner->id]);

        try {
            Volt::test('pages.index')->set('writing', true)->set('editingId', $page->id)->call('autosave', 'X', 'Y');
            $this->fail('The page was written.');
        } catch (ModelNotFoundException) {
            $this->assertSame('Geheim', $page->fresh()->title);
        }
    }
}
