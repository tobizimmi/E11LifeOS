<?php

namespace Tests\Feature;

use App\Models\Attachment;
use App\Models\Comment;
use App\Models\Item;
use App\Models\Link;
use App\Models\User;
use App\Support\Links;
use App\Support\UndoDelete;
use App\Support\ViewLevel;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Volt\Volt;
use Tests\Concerns\CreatesHouseholdMembers;
use Tests\TestCase;

class DeleteWithUndoTest extends TestCase
{
    use CreatesHouseholdMembers, RefreshDatabase;

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function page(User $user, int $householdId, string $title, array $attributes = []): Item
    {
        return Item::create($attributes + ['household_id' => $householdId, 'type' => Item::TYPE_NOTE, 'title' => $title, 'content' => ['body' => 'Text'], 'visibility' => Item::VISIBILITY_SHARED, 'created_by' => $user->id]);
    }

    public function test_a_deleted_record_comes_back_with_everything_attached_to_it(): void
    {
        [$user, $household] = $this->memberWithHousehold();
        $this->actingAs($user);
        $page = $this->page($user, $household->id, 'Garten');
        $child = $this->page($user, $household->id, 'Rosen', ['parent_id' => $page->id]);
        $other = $this->page($user, $household->id, 'Gärtnerei');
        $page->syncTagNames(['pflanzen']);
        $comment = Comment::create(['item_id' => $page->id, 'user_id' => $user->id, 'body' => 'Schön!']);
        $link = Link::create(['household_id' => $household->id, 'from_type' => Links::ITEM, 'from_id' => $page->id, 'to_type' => Links::ITEM, 'to_id' => $other->id, 'source' => Link::SOURCE_MANUAL, 'created_by' => $user->id]);

        $token = (string) UndoDelete::delete($user, $page);
        $this->assertModelMissing($page);
        $this->assertNull($child->fresh()?->parent_id);
        $this->assertModelMissing($comment);

        Volt::test('layout.undo')->dispatch('undo-delete', token: $token)->assertDispatched('toast', message: 'Ist wieder da.');
        $back = Item::findOrFail($page->id);
        $this->assertSame(['Garten', 'Text', ['pflanzen']], [$back->title, $back->body(), $back->tags()->pluck('name')->all()]);
        $this->assertSame($page->id, $child->fresh()?->parent_id);
        $this->assertModelExists($comment);
        $this->assertNotNull($link->fresh());

        Volt::test('layout.undo')->dispatch('undo-delete', token: $token)->assertDispatched('toast', message: 'Das lässt sich nicht mehr zurückholen.');
    }

    public function test_only_the_member_who_deleted_can_take_it_back_and_only_for_ten_minutes(): void
    {
        [$user, $household] = $this->memberWithHousehold();
        $page = $this->page($user, $household->id, 'Garten');
        $token = (string) UndoDelete::delete($user, $page);
        $this->assertFalse(UndoDelete::restore(User::factory()->create(), $token));
        $this->assertTrue(UndoDelete::restore($user, $token));

        $late = (string) UndoDelete::delete($user, Item::findOrFail($page->id));
        $this->travel(11)->minutes();
        $this->assertFalse(UndoDelete::restore($user, $late));
        $this->assertModelMissing($page);
    }

    public function test_records_with_files_ask_first_and_do_not_offer_undo(): void
    {
        [$user, $household] = $this->memberWithHousehold();
        $this->actingAs($user);
        $page = $this->page($user, $household->id, 'Vertrag');
        $this->assertNull(UndoDelete::question($page, 'Sicher?'));

        Attachment::create(['household_id' => $household->id, 'item_id' => $page->id, 'created_by' => $user->id, 'path' => 'x/vertrag.pdf', 'original_name' => 'vertrag.pdf', 'mime_type' => 'application/pdf', 'size' => 1]);
        $this->assertSame('Sicher? Die Dateien dazu sind dann endgültig weg.', UndoDelete::question($page, 'Sicher?'));
        $this->assertSame([$page->id], UndoDelete::withFiles([$page, $this->page($user, $household->id, 'Ohne')]));
        $this->assertNull(UndoDelete::delete($user, $page));
        $this->assertModelMissing($page);
    }

    public function test_deleting_a_page_offers_undo_on_the_next_page(): void
    {
        [$user, $household] = $this->memberWithHousehold();
        $this->actingAs($user);
        $page = $this->page($user, $household->id, 'Garten');

        Volt::test('pages.index')->call('delete', $page->id);
        $this->assertModelMissing($page);
        $this->assertSame(['Gelöscht: Garten', 'undo-delete'], [session('toast.message'), session('toast.action.event')]);
        $this->assertTrue(UndoDelete::restore($user, session('toast.action.params.token')));
        $this->assertModelExists($page);
    }

    public function test_everyday_areas_have_levels(): void
    {
        [$user] = $this->memberWithHousehold();
        $this->actingAs($user);
        ViewLevel::set($user, 'simple');

        foreach (['tasks.index', 'calendar.index', 'recipes.index', 'recipes.plan', 'shopping-list.index'] as $route) {
            $this->get(route($route))->assertOk()->assertSee('data-view-level="simple"', false)->assertSee('Umfang der Ansicht')->assertSee('data-level="normal"', false);
        }
    }
}
