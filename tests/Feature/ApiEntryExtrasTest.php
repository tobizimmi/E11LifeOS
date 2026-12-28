<?php

namespace Tests\Feature;

use App\Models\Attachment;
use App\Models\Collection;
use App\Models\CollectionProperty;
use App\Models\Item;
use App\Models\User;
use App\Support\BrainAi;
use App\Support\EntryAi;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Mockery\MockInterface;
use Tests\Concerns\CreatesHouseholdMembers;
use Tests\TestCase;

/**
 * Mobile API: settings of the fields of a collection, and what an entry has besides plain fields.
 */
class ApiEntryExtrasTest extends TestCase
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
     * @return array{User, Collection, array<string, string>}
     */
    private function setUpCollection(): array
    {
        [$user, $household] = $this->memberWithHousehold();
        $collection = Collection::create(['household_id' => $household->id, 'name' => 'Verträge', 'icon' => '📄', 'visibility' => Item::VISIBILITY_SHARED, 'created_by' => $user->id]);

        return [$user, $collection, $this->headersFor($user)];
    }

    private function entry(Collection $collection, User $user, string $title): Item
    {
        return Item::create(['household_id' => $collection->household_id, 'collection_id' => $collection->id, 'type' => Item::TYPE_ENTRY, 'visibility' => Item::VISIBILITY_SHARED, 'title' => $title, 'created_by' => $user->id]);
    }

    private function field(Collection $collection, string $name, string $type): CollectionProperty
    {
        return $collection->properties()->create(['name' => $name, 'type' => $type, 'position' => 1]);
    }

    public function test_fields_are_set_up_completely(): void
    {
        [$user, $collection, $headers] = $this->setUpCollection();
        $path = "/api/v1/collections/{$collection->id}/properties";
        $price = $this->field($collection, 'Preis', 'number');
        $until = $this->field($collection, 'Ende', 'date');
        $who = $this->field($collection, 'Wer', 'person');
        $links = $this->field($collection, 'Gehört zu', 'relation');

        $this->putJson("{$path}/{$price->id}", ['help' => 'Pro Monat', 'default' => 9.5, 'summary' => 'avg'], $headers)->assertOk()
            ->assertJsonPath('data.properties.0.help', 'Pro Monat')->assertJsonPath('data.properties.0.default', 9.5)->assertJsonPath('data.properties.0.options.summary', 'avg');
        $this->putJson("{$path}/{$until->id}", ['default' => 'today+30', 'remind_days' => 14], $headers)->assertOk();
        $this->putJson("{$path}/{$until->id}", ['create_task' => true], $headers)->assertOk();
        // MySQL keeps JSON keys in its own order.
        $this->assertEquals(['remind_days' => 14, 'create_task' => true], $until->refresh()->options);
        $this->assertSame('today+30', $until->default_value);
        // Without a reminder there is no task either.
        $this->putJson("{$path}/{$until->id}", ['remind_days' => null], $headers)->assertOk();
        $this->assertNull($until->refresh()->options);

        $this->putJson("{$path}/{$who->id}", ['default' => 'me'], $headers)->assertOk();
        $this->assertSame('me', $who->refresh()->default_value);
        $this->putJson("{$path}/{$who->id}", ['default' => 999999], $headers)->assertOk();
        $this->assertNull($who->refresh()->default_value);

        $formula = $this->postJson($path, ['name' => 'Im Jahr', 'type' => 'formula'], $headers)->assertCreated()->json('data.properties.4.id');
        $this->putJson("{$path}/{$formula}", ['formula' => '{Preis} * 12'], $headers)->assertOk()->assertJsonPath('data.properties.4.options.formula', '{Preis} * 12');
        $rollup = $this->postJson($path, ['name' => 'Summe', 'type' => 'rollup'], $headers)->assertCreated()->json('data.properties.5.id');
        $this->putJson("{$path}/{$rollup}", ['relation' => $links->id, 'target' => 'Preis', 'aggregate' => 'max'], $headers)->assertOk();
        $this->assertSame(['relation' => $links->id, 'children' => false, 'target' => 'Preis', 'aggregate' => 'max'], CollectionProperty::findOrFail($rollup)->rollupConfig());

        // Settings of another kind of field and links to a field that is none are refused.
        $this->putJson("{$path}/{$price->id}", ['formula' => '1'], $headers)->assertStatus(422);
        $this->putJson("{$path}/{$rollup}", ['relation' => $price->id], $headers)->assertStatus(422);
        $this->putJson("{$path}/{$links->id}", ['default' => 'item:1'], $headers)->assertStatus(422);
        $this->putJson("{$path}/{$price->id}", ['summary' => 'kaputt'], $headers)->assertStatus(422);

        $status = $this->postJson($path, ['name' => 'Status', 'type' => 'select', 'options' => ['Neu', 'Alt']], $headers)->json('data.properties.6');
        $this->putJson("{$path}/{$status['id']}/options/{$status['options'][0]['id']}", ['name' => 'Offen'], $headers)->assertOk()
            ->assertJsonPath('data.properties.6.options.0.name', 'Offen')->assertJsonPath('data.properties.6.options.1.name', 'Alt')->assertJsonPath('data.properties.6.options.0.id', $status['options'][0]['id']);
        $this->putJson("{$path}/{$status['id']}/options/fehlt", ['name' => 'X'], $headers)->assertNotFound();
    }

    public function test_an_entry_has_tags_notes_links_and_files(): void
    {
        Storage::fake('local');
        Storage::fake('public');
        [$user, $collection, $headers] = $this->setUpCollection();
        $links = $this->field($collection, 'Gehört zu', 'relation');
        $photos = $this->field($collection, 'Fotos', 'image');
        $entry = $this->entry($collection, $user, 'Handyvertrag');
        $other = $this->entry($collection, $user, 'Tarif');
        $entry->setPropertyValue($links, ["item:{$other->id}", 'item:999999']);
        $entry->save();
        $path = "/api/v1/items/{$entry->id}";

        $this->putJson("{$path}/extras", ['tags' => ['Wichtig', 'Telefon'], 'body' => 'Kündigung per Brief'], $headers)->assertOk()
            ->assertJsonPath('data.tags', ['telefon', 'wichtig'])->assertJsonPath('data.known_tags', ['telefon', 'wichtig'])->assertJsonPath('data.body', 'Kündigung per Brief')
            ->assertJsonCount(1, "data.relations.{$links->id}")->assertJsonPath("data.relations.{$links->id}.0.title", 'Tarif');
        // What is left out stays.
        $this->putJson("{$path}/extras", ['tags' => ['Telefon']], $headers)->assertOk()->assertJsonPath('data.body', 'Kündigung per Brief')->assertJsonPath('data.tags', ['telefon']);

        $file = $this->post("{$path}/files/{$photos->id}", ['file' => UploadedFile::fake()->image('Karte.jpg')], $headers + ['Accept' => 'application/json'])->assertCreated()
            ->assertJsonPath("data.files.{$photos->id}.0.name", 'Karte.jpg')->assertJsonPath("data.files.{$photos->id}.0.is_image", true)->json("data.files.{$photos->id}.0.id");
        $this->post("{$path}/files/{$links->id}", ['file' => UploadedFile::fake()->image('x.jpg')], $headers + ['Accept' => 'application/json'])->assertStatus(422);
        // The files stay when the app sends the entry without them.
        $this->putJson($path, ['title' => 'Handyvertrag', 'properties' => [$photos->id => null], 'done' => false], $headers)->assertOk();
        $this->getJson("{$path}/extras", $headers)->assertOk()->assertJsonCount(1, "data.files.{$photos->id}");
        $this->deleteJson("/api/v1/items/{$other->id}/files/{$photos->id}/{$file}", [], $headers)->assertNotFound();
        $this->deleteJson("{$path}/files/{$photos->id}/{$file}", [], $headers)->assertOk()->assertJsonCount(0, "data.files.{$photos->id}");
        $this->assertNull(Attachment::find($file));

        $this->mock(BrainAi::class, fn (MockInterface $ai) => $ai->shouldReceive('suggestTags')->once()->andReturn(['telefon', 'vertrag']));
        $this->postJson("{$path}/suggest-tags", [], $headers)->assertOk()->assertJsonPath('data', ['vertrag']);

        $picture = $this->post("{$path}/attachments", ['file' => UploadedFile::fake()->image('Notiz.jpg')], $headers + ['Accept' => 'application/json'])->assertCreated()->json('data');
        $this->assertSame($entry->id, Attachment::findOrFail($picture['id'])->item_id);
        $this->get('/api/v1'.$picture['path'], $headers)->assertOk();

        [$stranger] = $this->memberWithHousehold();
        $strange = $this->headersFor($stranger);
        $this->post("{$path}/attachments", ['file' => UploadedFile::fake()->image('x.jpg')], $strange + ['Accept' => 'application/json'])->assertNotFound();
        $this->getJson("{$path}/extras", $strange)->assertNotFound();
        $this->putJson("{$path}/extras", ['body' => 'x'], $strange)->assertNotFound();
        $this->postJson("{$path}/suggest-tags", [], $strange)->assertNotFound();
        $this->post("{$path}/files/{$photos->id}", ['file' => UploadedFile::fake()->image('x.jpg')], $strange + ['Accept' => 'application/json'])->assertNotFound();
    }

    public function test_a_document_fills_the_fields_and_entries_become_a_report(): void
    {
        [$user, $collection, $headers] = $this->setUpCollection();
        $price = $this->field($collection, 'Preis', 'number');
        $first = $this->entry($collection, $user, 'Strom');
        $path = "/api/v1/collections/{$collection->id}";

        $this->mock(EntryAi::class, fn (MockInterface $ai) => $ai->shouldReceive('extract')->once()->andReturn(['title' => 'Handyvertrag', 'values' => [$price->id => 9.99], 'notes' => 'Läuft bis Mai']));
        $this->post("{$path}/read-document", ['file' => UploadedFile::fake()->image('vertrag.jpg')], $headers + ['Accept' => 'application/json'])->assertOk()
            ->assertJsonPath('data.title', 'Handyvertrag')->assertJsonPath("data.values.{$price->id}", 9.99)->assertJsonPath('data.notes', 'Läuft bis Mai');
        $this->post("{$path}/read-document", ['file' => UploadedFile::fake()->create('a.zip', 5, 'application/zip')], $headers + ['Accept' => 'application/json'])->assertStatus(422);
        $this->assertSame(1, Item::where('collection_id', $collection->id)->count());

        $pdf = $this->postJson("{$path}/report", ['ids' => [$first->id, 999999]], $headers)->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->assertStringStartsWith('%PDF', $pdf->getContent());
        $this->postJson("{$path}/report", [], $headers)->assertStatus(422);

        [$stranger] = $this->memberWithHousehold();
        $strange = $this->headersFor($stranger);
        $this->postJson("{$path}/report", ['ids' => [$first->id]], $strange)->assertNotFound();
        $this->post("{$path}/read-document", ['file' => UploadedFile::fake()->image('x.jpg')], $strange + ['Accept' => 'application/json'])->assertNotFound();
    }

    public function test_an_entry_is_kept_to_oneself_and_entries_become_a_table(): void
    {
        [$user, $collection, $headers] = $this->setUpCollection();
        $price = $this->field($collection, 'Preis', 'number');
        $entry = $this->entry($collection, $user, 'Müller');
        $entry->update(['properties' => [$price->id => 9.5]]);
        $partner = $this->addMemberTo($collection->household);
        $theirs = $this->headersFor($partner);

        // Only the author decides.
        $this->getJson("/api/v1/items/{$entry->id}/extras", $theirs)->assertOk()->assertJsonPath('data.private', null);
        $this->putJson("/api/v1/items/{$entry->id}/extras", ['private' => true], $theirs)->assertForbidden();
        $this->assertFalse($entry->fresh()->isPrivate());

        $this->app['auth']->forgetGuards();
        $this->putJson("/api/v1/items/{$entry->id}/extras", ['private' => true], $headers)->assertOk()->assertJsonPath('data.private', true);
        $csv = $this->postJson("/api/v1/collections/{$collection->id}/report", ['ids' => [$entry->id], 'format' => 'csv'], $headers)->assertOk()->assertHeader('Content-Type', 'text/csv; charset=UTF-8')->getContent();
        $this->assertStringContainsString('Müller', $csv);
        $this->assertStringContainsString('Preis', $csv);

        $this->app['auth']->forgetGuards();
        $this->getJson("/api/v1/items/{$entry->id}/extras", $theirs)->assertNotFound();
        $this->assertStringNotContainsString('Müller', (string) $this->postJson("/api/v1/collections/{$collection->id}/report", ['ids' => [$entry->id], 'format' => 'csv'], $theirs)->assertOk()->getContent());
    }
}
