<?php

namespace Tests\Feature;

use App\Models\Place;
use App\Models\PlaceCategory;
use App\Models\User;
use App\Support\Places\PlaceMap;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Livewire\Volt\Volt;
use Tests\Concerns\CreatesHouseholdMembers;
use Tests\TestCase;

class PlaceMapAndCategoriesTest extends TestCase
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

    public function test_own_categories_are_made_used_renamed_and_deleted_without_losing_places(): void
    {
        [$user, $household] = $this->memberWithHousehold();
        [$stranger] = $this->memberWithHousehold();
        $this->actingAs($user);

        $page = Volt::test('places.index')->call('create')->set('categoryName', 'Eisdiele')->set('categoryIcon', '🍦')->call('saveCategory')->assertHasNoErrors();
        $category = PlaceCategory::sole();
        $page->assertSet('place.category', $category->key())->set('place.name', 'Gelato Mio')->set('place.hint', 'Bestes Pistazieneis')->call('save')->assertHasNoErrors()
            ->assertSee('Bestes Pistazieneis')->assertSee('🍦 Gelato Mio')
            ->set('categoryName', 'eisdiele')->call('saveCategory')->assertHasErrors('name')
            ->set('categoryName', 'Restaurant')->call('saveCategory')->assertHasErrors('name')
            ->call('editCategory', $category->id)->set('categoryName', 'Eis')->call('saveCategory')->assertHasNoErrors()
            ->set('search', 'pistazie')->assertSee('Gelato Mio')->call('filterBy', 'category', $category->key())->assertSee('Gelato Mio');

        $this->actingAs($stranger);
        Volt::test('places.index')->call('deleteCategory', $category->id)->assertNotFound();
        Volt::test('places.index')->call('create')->set('place.name', 'X')->set('place.category', $category->key())->call('save')->assertHasErrors('place.category');

        $this->actingAs($user);
        Volt::test('places.index')->call('deleteCategory', $category->id)->assertHasNoErrors()->assertSee('Gelato Mio');
        $this->assertSame('other', Place::sole()->category);
        $this->assertNotNull($household);
    }

    public function test_places_are_looked_up_only_after_the_map_was_switched_on(): void
    {
        Http::fake(['nominatim.openstreetmap.org/*' => Http::response([['lat' => '48.1', 'lon' => '11.5', 'display_name' => 'Zur Linde, München', 'name' => 'Zur Linde']])]);
        [$user, $household] = $this->memberWithHousehold();
        $headers = $this->headersFor($user);
        $place = Place::factory()->create(['household_id' => $household->id, 'name' => 'Zur Linde', 'city' => 'München', 'notes' => 'Geheim', 'hint' => 'Gutes Schnitzel']);
        Place::factory()->create(['household_id' => $household->id, 'name' => 'Irgendwo', 'city' => null]);

        $this->getJson('/api/v1/places', $headers)->assertOk()->assertJsonPath('data.map_enabled', false);
        $this->getJson('/api/v1/places/map', $headers)->assertStatus(409);
        $this->actingAs($user);
        Volt::test('places.index')->set('view', 'map')->assertSee('Karte einschalten?')->call('locateNext')->assertStatus(409);
        Http::assertNothingSent();

        $this->putJson('/api/v1/places/map', ['enabled' => true], $headers)->assertOk();
        $this->getJson('/api/v1/places/map', $headers)->assertOk()->assertJsonPath('data.pins.0.id', $place->id)->assertJsonPath('data.waiting', 0)->assertJsonPath('data.without', 1);
        Http::assertSentCount(1);
        Http::assertSent(fn ($request) => ! str_contains(urldecode($request->url()), 'Geheim') && ! str_contains(urldecode($request->url()), 'Schnitzel'));
        Volt::test('places.index')->set('view', 'map')->assertSeeHtml('Gutes Schnitzel');

        // Another city is another point; a new hint is not.
        $place->refresh()->update(['hint' => 'Schön']);
        $this->assertNotNull($place->refresh()->latitude);
        $place->update(['city' => 'Berlin']);
        $this->assertNull($place->refresh()->latitude);
        $this->assertNull($place->located_at);
    }

    public function test_a_position_from_the_phone_needs_no_question_and_near_me_sorts_by_distance(): void
    {
        Http::fake();
        [$user, $household] = $this->memberWithHousehold();
        $headers = $this->headersFor($user);
        $this->postJson('/api/v1/places', ['name' => 'Aussicht', 'category' => 'nature', 'latitude' => 48.2, 'longitude' => 11.5], $headers)->assertCreated()->assertJsonPath('data.latitude', 48.2);
        $this->postJson('/api/v1/places', ['name' => 'Falsch', 'category' => 'nature', 'latitude' => 148.2, 'longitude' => 11.5], $headers)->assertStatus(422);
        Place::factory()->create(['household_id' => $household->id, 'name' => 'Ganz nah', 'visited' => true, 'latitude' => 48.1001, 'longitude' => 11.5]);

        $this->actingAs($user);
        Volt::test('places.index')->assertSeeInOrder(['Aussicht', 'Ganz nah'])->call('nearby', 48.1, 11.5)->assertSeeInOrder(['Ganz nah', '10 m', 'Aussicht', '11 km']);
        Http::assertNothingSent();
    }

    public function test_an_unreachable_map_service_is_not_remembered_as_not_found(): void
    {
        Http::fake(['*' => Http::response('', 503)]);
        [, $household] = $this->memberWithHousehold();
        $place = Place::factory()->create(['household_id' => $household->id, 'city' => 'München']);

        $this->assertFalse(PlaceMap::locateNext(Place::all()));
        $this->assertNull($place->refresh()->located_at);
        // One question a second, no matter how many look at the map.
        $this->assertTrue(PlaceMap::locateNext(Place::all()));
        Cache::forget('entry-map:turn');
        $this->assertFalse(PlaceMap::locateNext(Place::all()));
    }
}
