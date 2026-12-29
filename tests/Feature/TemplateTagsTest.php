<?php

namespace Tests\Feature;

use App\Models\Collection;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Livewire\Volt\Volt;
use Tests\Concerns\CreatesHouseholdMembers;
use Tests\TestCase;

/**
 * Livewire puts a comment around every condition of a partial. Inside a tag it would end the tag, and
 * the rest of its attributes stands on the page as text.
 */
class TemplateTagsTest extends TestCase
{
    use CreatesHouseholdMembers, RefreshDatabase;

    public function test_the_title_field_of_a_new_entry_is_whole_for_every_kind(): void
    {
        [$user, $household] = $this->memberWithHousehold();
        $this->actingAs($user);

        foreach (['text' => 'type="text"', 'number' => 'inputmode="decimal"', 'date' => 'type="date"', 'url' => 'inputmode="url"'] as $type => $attribute) {
            $collection = Collection::create(['household_id' => $household->id, 'name' => 'Gutscheine', 'created_by' => $user->id, 'title_options' => ['type' => $type]]);
            $html = Volt::test('collections.show', ['collection' => $collection->id])->call('newEntry')->html();

            $this->assertSame(1, preg_match('/<input id="form-title"[^>]*>/', $html, $field), $type);
            $this->assertStringContainsString($attribute, $field[0]);
            $this->assertStringContainsString('wire:model="form.title"', $field[0]);
        }
    }

    public function test_no_template_includes_a_partial_inside_a_tag(): void
    {
        $wrong = [];

        foreach (File::allFiles(resource_path('views')) as $file) {
            $source = (string) preg_replace(['/\{\{--.*?--\}\}/s', '/\{\{.*?\}\}|\{!!.*?!!\}/s'], '', $file->getContents());

            // A tag up to an include, with whole quoted values in between.
            if (preg_match('/<[a-z][\w:.-]*(?:\s+(?:[^<>"\'@]|"[^"]*"|\'[^\']*\')*)?\s@include\w*\(/', $source, $match)) {
                $wrong[] = $file->getRelativePathname().': '.$match[0];
            }
        }

        $this->assertSame([], $wrong);
    }
}
