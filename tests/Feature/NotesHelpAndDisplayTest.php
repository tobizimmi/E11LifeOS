<?php

namespace Tests\Feature;

use App\Models\Attachment;
use App\Models\Item;
use App\Models\Link;
use App\Models\Space;
use App\Models\User;
use App\Support\Links;
use App\Support\Notes\NoteHelper;
use App\Support\Notes\NoteTidy;
use App\Support\ViewLevel;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Blade;
use Livewire\Volt\Volt;
use Tests\Concerns\CreatesHouseholdMembers;
use Tests\TestCase;

class NotesHelpAndDisplayTest extends TestCase
{
    use CreatesHouseholdMembers, RefreshDatabase;

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function page(User $user, int $householdId, string $title, string $body = '', array $attributes = []): Item
    {
        return Item::create($attributes + ['household_id' => $householdId, 'type' => Item::TYPE_NOTE, 'title' => $title, 'content' => ['body' => $body], 'visibility' => Item::VISIBILITY_SHARED, 'created_by' => $user->id]);
    }

    public function test_a_note_is_filed_tagged_and_linked_with_one_tap_and_filing_can_be_undone(): void
    {
        [$user, $household] = $this->memberWithHousehold();
        $inbox = Space::notesInboxFor($household->id);
        $garden = $this->page($user, $household->id, 'Garten', 'Alles rund ums Beet');
        $this->page($user, $household->id, 'Steuer', 'Belege sammeln');
        $supplier = $this->page($user, $household->id, 'Gärtnerei Grün', 'Telefon');
        $supplier->syncTagNames(['pflanzen']);
        $note = $this->page($user, $household->id, 'Rosen im Garten schneiden', 'Im März, Schere bei Gärtnerei Grün schleifen lassen. Neue Pflanzen holen.', ['space_id' => $inbox->id]);
        $this->actingAs($user);

        $helper = new NoteHelper($note->load('tags'), $user);
        $this->assertSame('Garten', $helper->parents()->first()?->title);
        $this->assertSame(['pflanzen'], $helper->tags());
        $this->assertContains('Gärtnerei Grün', $helper->links()->pluck('title')->all());

        $component = Volt::test('notes.suggestions', ['noteId' => $note->id])->assertSee('Unter „Garten“ ablegen')->call('addTag', 'pflanzen')->call('link', $supplier->id);
        $this->assertTrue(Link::where(['from_id' => $note->id, 'to_id' => $supplier->id])->exists());
        $component->call('addTag', 'erfunden')->assertStatus(422);

        Volt::test('notes.suggestions', ['noteId' => $note->id])->call('file', $garden->id)->assertDispatched('note-filed');
        $this->assertSame([$garden->id, null], [$note->fresh()->parent_id, $note->fresh()->space_id]);
        Volt::test('notes.index')->call('unfile', $note->id, $inbox->id);
        $this->assertSame([null, $inbox->id], [$note->fresh()->parent_id, $note->fresh()->space_id]);
    }

    public function test_related_leaves_out_what_the_member_may_not_see(): void
    {
        [$user, $household] = $this->memberWithHousehold();
        $other = $this->addMemberTo($household);
        $page = $this->page($user, $household->id, 'Wärmepumpe Wartung', 'Firma Heizprofi');
        $this->page($user, $household->id, 'Wärmepumpe Angebot', 'Von Heizprofi');
        $this->page($other, $household->id, 'Wärmepumpe geheim', '', ['visibility' => Item::VISIBILITY_PRIVATE]);
        $this->actingAs($user);

        Volt::test('notes.related', ['noteId' => $page->id])->assertSee('Wärmepumpe Angebot')->assertDontSee('Wärmepumpe geheim');
        [$stranger] = $this->memberWithHousehold();
        $this->actingAs($stranger);
        Volt::test('notes.related', ['noteId' => $page->id])->assertStatus(404);
    }

    public function test_tidying_finds_empty_and_double_pages_and_merging_loses_nothing(): void
    {
        [$user, $household] = $this->memberWithHousehold();
        $other = $this->addMemberTo($household);
        $old = $this->page($user, $household->id, 'WLAN & Technik', 'Passwort im Tresor');
        $new = $this->page($user, $household->id, 'wlan  technik', 'Router: Keller');
        $child = $this->page($user, $household->id, 'Router', 'Handbuch', ['parent_id' => $new->id]);
        $new->syncTagNames(['netz']);
        $file = Attachment::create(['household_id' => $household->id, 'item_id' => $new->id, 'path' => 'x.txt', 'original_name' => 'x.txt', 'mime_type' => 'text/plain', 'size' => 1]);
        $linked = $this->page($user, $household->id, 'Haus', 'Siehe [Technik](/items/'.$new->id.')');
        Links::addManual(Links::ITEM, $new->id, Links::ITEM, $linked->id, $household->id, $user->id);
        $this->page($other, $household->id, 'WLAN & Technik', 'privat', ['visibility' => Item::VISIBILITY_PRIVATE]);
        $empty = $this->page($user, $household->id, 'Leer');
        $parent = $this->page($user, $household->id, 'Ordner');
        $this->page($user, $household->id, 'Darin', 'Text', ['parent_id' => $parent->id]);
        $this->travel(2)->days();
        $this->actingAs($user);

        $tidy = new NoteTidy($user, $household->id);
        $this->assertSame(['Leer'], $tidy->empty()->pluck('title')->all());
        $this->assertCount(1, $tidy->duplicates());
        $this->assertNull($tidy->find($linked->id)); // Only what is offered.

        Volt::test('notes.cleanup')->assertSee('Leer')->call('merge', $old->id)->call('delete', $empty->id)->assertSee('Alles aufgeräumt');
        $this->assertNull($new->fresh());
        $this->assertSame("Passwort im Tresor\n\n---\n\nRouter: Keller", $old->fresh()->body());
        $this->assertSame([$old->id, $old->id, ['netz']], [$child->fresh()->parent_id, $file->fresh()->item_id, $old->tags()->pluck('name')->all()]);
        $this->assertStringContainsString('/items/'.$old->id, $linked->fresh()->body());
        $this->assertTrue(Link::where(['from_id' => $old->id, 'to_id' => $linked->id, 'source' => Link::SOURCE_MANUAL])->exists());
    }

    public function test_all_empty_pages_go_at_once(): void
    {
        [$user, $household] = $this->memberWithHousehold();
        $pages = [$this->page($user, $household->id, 'Leer'), $this->page($user, $household->id, 'Auch leer')];
        $full = $this->page($user, $household->id, 'WLAN', 'Router: Keller');
        $this->travel(2)->days();

        Volt::actingAs($user)->test('notes.cleanup')->call('deleteEmpty')->assertSee('Alles aufgeräumt');
        $this->assertSame([null, null, $full->id], [$pages[0]->fresh(), $pages[1]->fresh(), $full->fresh()?->id]);
    }

    public function test_the_level_leaves_sections_out_but_keeps_the_open_one(): void
    {
        [$user] = $this->memberWithHousehold();
        $this->actingAs($user);
        $nav = fn (string $active): string => Blade::render('<x-section-nav area="house" label="Zuhause" :active="$active" :groups="$groups" />', ['active' => $active, 'groups' => ['' => ['maintenance' => ['🔧', 'Wartung'], 'warranties' => ['🧾', 'Garantien']]]]);

        $this->assertStringContainsString('Garantien', $nav('maintenance')); // Members so far keep everything.

        $this->from(route('house.index'))->post(route('view-level'), ['level' => 'simple', 'area' => 'house'])->assertRedirect(route('house.index'));
        $this->assertSame(['simple', 'all'], [ViewLevel::of($user->fresh(), 'house'), ViewLevel::of($user->fresh(), 'finance')]);
        $this->assertStringNotContainsString('Garantien', $nav('maintenance'));
        $this->assertStringContainsString('1 weiterer Bereich', $nav('maintenance'));
        $this->assertStringContainsString('Garantien', $nav('warranties'));

        ViewLevel::set($user, 'normal');
        $this->assertSame('normal', ViewLevel::of($user, 'house')); // The whole tool ends the exceptions.
        $this->post(route('view-level'), ['level' => 'nonsense', 'area' => 'house'])->assertStatus(422);
        $this->get(route('house.index'))->assertOk()->assertSee('data-view-level="normal"', false)->assertSee('Umfang der Ansicht');
    }

    public function test_text_size_and_contrast_apply_to_every_page(): void
    {
        [$user] = $this->memberWithHousehold();
        $this->actingAs($user);

        Volt::test('profile.display-form')->call('setText', 'larger')->set('contrast', true)->call('setLevel', 'simple');

        $this->get(route('dashboard'))->assertOk()->assertSee('data-text="larger" data-contrast="more"', false);
        $this->assertSame('simple', ViewLevel::of($user->fresh(), 'finance'));
        $this->get(route('profile'))->assertOk()->assertSee('Schriftgröße');
    }
}
