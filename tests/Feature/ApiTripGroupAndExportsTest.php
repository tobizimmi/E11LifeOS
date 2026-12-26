<?php

namespace Tests\Feature;

use App\Models\HealthProfile;
use App\Models\InboundMail;
use App\Models\Item;
use App\Models\RealEstate;
use App\Models\Recipe;
use App\Models\Trip;
use App\Models\TripBooking;
use App\Models\TripParticipant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\Concerns\CreatesHouseholdMembers;
use Tests\TestCase;

/**
 * Group trips, trip folder, cover, bookings from mails and the exports for the mobile app.
 */
class ApiTripGroupAndExportsTest extends TestCase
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
     * @return array{0: User, 1: Trip, 2: array<string, string>}
     */
    private function trip(array $attributes = []): array
    {
        Queue::fake();
        [$user, $household] = $this->memberWithHousehold();
        $trip = Trip::factory()->create(['household_id' => $household->id, 'created_by' => $user->id, 'visibility' => Item::VISIBILITY_SHARED, 'title' => 'Ostsee', 'travelers' => 'Anna, Ben', ...$attributes]);

        return [$user, $trip, $this->headersFor($user)];
    }

    public function test_participants_are_added_edited_and_removed(): void
    {
        [, $trip, $headers] = $this->trip();
        $url = "/api/v1/trips/{$trip->id}";

        $this->getJson("{$url}/group", $headers)->assertOk()->assertJsonPath('data.travelers', 'Anna, Ben')->assertJsonPath('data.folder.url', null);
        $this->postJson("{$url}/participants", [], $headers)->assertUnprocessable();
        $this->postJson("{$url}/participants", ['travelers' => true], $headers)->assertOk()->assertJsonCount(2, 'data.participants');
        $response = $this->postJson("{$url}/participants", ['names' => 'anna; Carla'], $headers)->assertOk()->assertJsonCount(3, 'data.participants')->assertJsonPath('data.travelers', null);
        $first = $response->json('data.participants.0');
        $this->assertStringContainsString($first['url'], $first['message']);

        $this->putJson("/api/v1/trip-participants/{$first['id']}", ['name' => 'Anna', 'status' => 'confirmed', 'phone' => '0171 1234567', 'personal_info' => 'Zimmer 12'], $headers)
            ->assertOk()->assertJsonPath('data.participants.0.status', 'confirmed');
        $this->assertStringStartsWith('https://wa.me/491711234567', $this->getJson("{$url}/group", $headers)->json('data.participants.0.whatsapp'));

        $renewed = $this->postJson("/api/v1/trip-participants/{$first['id']}/renew", [], $headers)->assertOk()->json('data.participants.0.url');
        $this->assertNotSame($first['url'], $renewed);
        $this->deleteJson("/api/v1/trip-participants/{$first['id']}", [], $headers)->assertOk()->assertJsonCount(2, 'data.participants');
    }

    public function test_the_trip_folder_is_filled_shared_and_turned_off(): void
    {
        [$user, $trip, $headers] = $this->trip();
        $url = "/api/v1/trips/{$trip->id}/folder";
        $page = Item::factory()->create(['household_id' => $trip->household_id, 'created_by' => $user->id, 'type' => Item::TYPE_NOTE, 'title' => 'Anreise', 'visibility' => Item::VISIBILITY_SHARED]);
        $private = Item::factory()->create(['household_id' => $trip->household_id, 'created_by' => $user->id, 'type' => Item::TYPE_NOTE, 'title' => 'Geheim', 'visibility' => Item::VISIBILITY_PRIVATE]);

        $this->putJson($url, ['meeting_point' => 'Bahnhof', 'group_info' => 'Bitte pünktlich'], $headers)->assertOk()->assertJsonPath('data.folder.meeting_point', 'Bahnhof');
        // Only what is sent changes.
        $this->putJson($url, ['notes' => true], $headers)->assertOk()->assertJsonPath('data.folder.notes', true)->assertJsonPath('data.folder.plan', true)->assertJsonPath('data.folder.meeting_point', 'Bahnhof');

        $this->getJson("{$url}/pages?q=anr", $headers)->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $page->id);
        $this->getJson("{$url}/pages?q=geheim", $headers)->assertOk()->assertJsonCount(0, 'data');
        $this->postJson("{$url}/pages", ['page' => $private->id], $headers)->assertNotFound();
        $this->postJson("{$url}/pages", ['page' => $page->id], $headers)->assertOk()->assertJsonCount(1, 'data.folder.pages');
        $this->deleteJson("{$url}/pages/{$page->id}", [], $headers)->assertOk()->assertJsonCount(0, 'data.folder.pages');

        $this->postJson("{$url}/links", ['url' => 'javascript:alert(1)'], $headers)->assertUnprocessable();
        $this->postJson("{$url}/links", ['url' => 'https://hotel.example/a'], $headers)->assertOk()->assertJsonPath('data.folder.links.0.title', 'hotel.example');
        $this->deleteJson("{$url}/links/0", [], $headers)->assertOk()->assertJsonCount(0, 'data.folder.links');

        $this->putJson("{$url}/share", ['days' => 7], $headers)->assertUnprocessable();
        $this->postJson("{$url}/share", ['password' => 'kurz'], $headers)->assertUnprocessable();
        $link = $this->postJson("{$url}/share", ['password' => 'strandkorb'], $headers)->assertOk()->json('data.folder.url');
        $this->assertNotNull($link);
        // A new password keeps the link.
        $this->postJson("{$url}/share", ['password' => 'leuchtturm'], $headers)->assertOk()->assertJsonPath('data.folder.url', $link);
        $this->assertTrue(Hash::check('leuchtturm', (string) $trip->refresh()->share_password));
        $this->assertNotNull($this->putJson("{$url}/share", ['days' => 7], $headers)->assertOk()->json('data.folder.expires_at'));
        $this->deleteJson("{$url}/share", [], $headers)->assertOk()->assertJsonPath('data.folder.url', null);
        $this->assertNull($trip->refresh()->share_password);
    }

    public function test_colour_cover_and_details(): void
    {
        Storage::fake('local');
        [, $trip, $headers] = $this->trip(['budget' => 500]);
        $url = "/api/v1/trips/{$trip->id}";

        $this->getJson("{$url}/details", $headers)->assertOk()->assertJsonPath('data.travelers', 'Anna, Ben')->assertJsonPath('data.cover', null)->assertJsonPath('data.own', true);
        $this->putJson("{$url}/color", ['color' => 'pink'], $headers)->assertUnprocessable();
        $this->putJson("{$url}/color", ['color' => 'forest'], $headers)->assertOk()->assertJsonPath('data.color_from', '#10b981');

        $this->postJson("{$url}/cover", ['file' => UploadedFile::fake()->create('a.pdf', 10, 'application/pdf')], $headers)->assertUnprocessable();
        $cover = $this->postJson("{$url}/cover", ['file' => UploadedFile::fake()->image('a.jpg', 1200, 800)], $headers)->assertOk()->json('data.cover');
        $this->assertNotNull($cover);
        $this->getJson('/api/v1/trips', $headers)->assertOk()->assertJsonPath('data.0.cover', $cover);
        $this->get("{$url}/cover", $headers)->assertOk();
        $path = $trip->refresh()->cover_path;
        $this->deleteJson("{$url}/cover", [], $headers)->assertOk()->assertJsonPath('data.cover', null);
        Storage::disk('local')->assertMissing($path);

        $body = ['title' => 'Ostsee', 'starts_on' => $trip->starts_on->toDateString(), 'ends_on' => $trip->ends_on->toDateString(), 'destination' => $trip->destination];
        $this->putJson($url, $body + ['currency' => 'DKK'], $headers)->assertOk();
        $this->assertSame('DKK', $trip->refresh()->currency);
        // An older app does not send the currency; it stays.
        $this->putJson($url, $body, $headers)->assertOk();
        $this->assertSame('DKK', $trip->refresh()->currency);
    }

    public function test_bookings_with_costs_and_from_mails(): void
    {
        Cache::put('fx:ecb', ['EUR' => 1.0, 'DKK' => 7.5], 600);
        [, $trip, $headers] = $this->trip();
        $url = "/api/v1/trips/{$trip->id}";
        $booking = ['kind' => 'hotel', 'title' => 'Strandhotel', 'starts_at' => '2027-05-12T15:00', 'ends_at' => '2027-05-15T10:00', 'amount' => 750, 'currency' => 'DKK', 'paid' => false];

        $this->postJson("{$url}/booking-list", ['ends_at' => '2027-05-01T10:00'] + $booking, $headers)->assertUnprocessable();
        $id = $this->postJson("{$url}/booking-list", $booking, $headers)->assertOk()
            ->assertJsonPath('data.bookings.0.cost', 100)->assertJsonPath('data.bookings.0.amount', 750)->assertJsonPath('data.bookings.0.starts_at', '2027-05-12T15:00')->json('data.bookings.0.id');
        $this->putJson("{$url}/booking-list/{$id}", ['amount' => 80, 'currency' => 'EUR', 'paid' => true] + $booking, $headers)->assertOk()->assertJsonPath('data.total', 80)->assertJsonPath('data.open', 0);
        $this->putJson("{$url}/booking-list/{$id}", ['currency' => 'USD'] + $booking, $headers)->assertUnprocessable()->assertJsonValidationErrors('amount');

        $this->postJson("{$url}/booking-mail", [], $headers)->assertUnprocessable();
        $mail = "Ihre Buchung im Hotel Seeblick\nBuchungsnummer: ABC12345\nAnreise 12.05.2027 15:00\nAbreise 15.05.2027 10:00\nGesamtpreis: 1.234,50 €";
        $this->postJson("{$url}/booking-mail", ['text' => $mail], $headers)->assertOk()->assertJsonPath('data.0.kind', 'hotel')->assertJsonPath('data.0.reference', 'ABC12345')->assertJsonPath('data.0.cost', 1234.5);
        $this->postJson("{$url}/booking-mail", ['file' => UploadedFile::fake()->createWithContent('mail.txt', $mail)], $headers)->assertOk()->assertJsonCount(1, 'data');
        $this->assertSame(1, TripBooking::count());

        $draft = ['kind' => 'train', 'title' => 'ICE 1 Berlin', 'provider' => 'Bahn', 'starts_at' => '2027-05-12T08:00', 'ends_at' => '', 'reference' => 'XYZ', 'amount' => '39,90', 'currency' => 'EUR'];
        $inbound = InboundMail::factory()->create(['household_id' => $trip->household_id, 'trip_id' => $trip->id, 'status' => 'booking', 'drafts' => [$draft, ['title' => 'Zweite'] + $draft]]);
        $this->getJson("{$url}/booking-list", $headers)->assertOk()->assertJsonCount(2, 'data.inbound.0.drafts');
        $this->postJson("{$url}/inbound/{$inbound->id}/0", [], $headers)->assertOk()->assertJsonCount(1, 'data.inbound.0.drafts')->assertJsonCount(2, 'data.bookings');
        $this->assertDatabaseHas('trip_bookings', ['title' => 'ICE 1 Berlin', 'cost' => 39.9]);
        $this->deleteJson("{$url}/inbound/{$inbound->id}/0", [], $headers)->assertOk()->assertJsonCount(0, 'data.inbound');
        $this->postJson("{$url}/inbound/{$inbound->id}/0", [], $headers)->assertNotFound();
    }

    public function test_exports_open_for_members(): void
    {
        [$user, $trip, $headers] = $this->trip();
        $recipe = Recipe::factory()->create(['household_id' => $trip->household_id, 'title' => 'Linsensuppe']);
        $estate = RealEstate::factory()->create(['household_id' => $trip->household_id]);

        $this->get("/api/v1/trips/{$trip->id}/itinerary?format=pdf", $headers)->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->assertStringContainsString('BEGIN:VCALENDAR', (string) $this->get("/api/v1/trips/{$trip->id}/calendar", $headers)->assertOk()->getContent());
        $this->get("/api/v1/recipes/{$recipe->id}/pdf?servings=2", $headers)->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->assertStringContainsString('Linsensuppe', (string) $this->get("/api/v1/recipes/{$recipe->id}/export?format=md", $headers)->assertOk()->getContent());
        $this->get('/api/v1/recipes/zip', $headers)->assertOk()->assertHeader('Content-Type', 'application/zip');
        $this->get('/api/v1/meal-plan/pdf?week=2026-12-21', $headers)->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->get("/api/v1/real-estate/{$estate->id}/times/csv", $headers)->assertOk();

        // Sensitive areas first ask for the password again.
        $profile = HealthProfile::factory()->create(['user_id' => $user->id]);
        $this->getJson("/api/v1/health/profiles/{$profile->id}/vaccinations", $headers)->assertStatus(423);
        $this->getJson('/api/v1/emergency/pdf', $headers)->assertStatus(423);
        $this->postJson('/api/v1/auth/confirm-password', ['password' => 'password'], $headers)->assertOk();
        $this->get("/api/v1/health/profiles/{$profile->id}/vaccinations", $headers)->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->get('/api/v1/emergency/pdf', $headers)->assertOk()->assertHeader('Content-Type', 'application/pdf');
    }

    public function test_strangers_see_nothing(): void
    {
        [$user, $trip] = $this->trip();
        $participant = TripParticipant::factory()->create(['trip_id' => $trip->id]);
        $recipe = Recipe::factory()->create(['household_id' => $trip->household_id]);
        $estate = RealEstate::factory()->create(['household_id' => $trip->household_id]);
        $profile = HealthProfile::factory()->create(['user_id' => $user->id]);
        [$stranger] = $this->memberWithHousehold();
        $headers = $this->headersFor($stranger);
        $this->postJson('/api/v1/auth/confirm-password', ['password' => 'password'], $headers)->assertOk();

        foreach (['group', 'details', 'booking-list', 'cover', 'itinerary?format=pdf', 'calendar', 'folder/pages'] as $path) {
            $this->getJson("/api/v1/trips/{$trip->id}/{$path}", $headers)->assertNotFound();
        }

        foreach (["recipes/{$recipe->id}/pdf", "recipes/{$recipe->id}/export", 'recipes/zip', "real-estate/{$estate->id}/times/csv", "health/profiles/{$profile->id}/vaccinations"] as $path) {
            $this->getJson("/api/v1/{$path}", $headers)->assertNotFound();
        }

        $this->deleteJson("/api/v1/trip-participants/{$participant->id}", [], $headers)->assertNotFound();
        $this->postJson("/api/v1/trip-participants/{$participant->id}/renew", [], $headers)->assertNotFound();
        $this->postJson("/api/v1/trips/{$trip->id}/folder/share", ['password' => 'strandkorb'], $headers)->assertNotFound();
        $this->postJson("/api/v1/trips/{$trip->id}/booking-mail", ['text' => 'Hotel'], $headers)->assertNotFound();
        $this->assertNull($trip->refresh()->share_token);
    }
}
