<?php

namespace Tests\Feature;

use App\Models\Household;
use App\Models\RealEstate;
use App\Models\RealEstatePhoto;
use App\Models\User;
use App\Support\RealEstate\EstatePhotos;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Livewire\Volt\Volt;
use Tests\Concerns\CreatesHouseholdMembers;
use Tests\TestCase;
use ZipArchive;

class RealEstatePhotosTest extends TestCase
{
    use CreatesHouseholdMembers, RefreshDatabase;

    private User $user;

    private Household $household;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('secure');
        $this->travelTo(Carbon::parse('2026-06-15 12:00'));
        [$this->user, $this->household] = $this->memberWithHousehold();
    }

    private function house(): RealEstate
    {
        return RealEstate::factory()->create(['household_id' => $this->household->id, 'created_by' => $this->user->id, 'name' => 'Lindenhof']);
    }

    /**
     * @param  array<string, mixed>  $with
     */
    private function photo(RealEstate $house, string $section, string $room, array $with = []): RealEstatePhoto
    {
        $photo = EstatePhotos::store($house, UploadedFile::fake()->image('bild.jpg', 60, 40), ['section' => $section, 'room' => $room], $this->user);
        $photo->update($with);

        return $photo;
    }

    /**
     * A JPEG with the day the camera noted.
     */
    private function cameraFile(string $day): UploadedFile
    {
        $value = str_replace('-', ':', $day)." 10:00:00\0";
        $tiff = "II*\0".pack('V', 8).pack('v', 1).pack('vvVV', 0x0132, 2, strlen($value), 26).pack('V', 0).$value;
        $exif = "\xFF\xE1".pack('n', strlen($tiff) + 8)."Exif\0\0".$tiff;
        $image = UploadedFile::fake()->image('x.jpg', 3000, 1500);
        $plain = (string) $image->getContent();

        return UploadedFile::fake()->createWithContent('kamera.jpg', substr($plain, 0, 2).$exif.substr($plain, 2));
    }

    public function test_pictures_are_stored_smaller_with_their_day_and_without_camera_data(): void
    {
        $photo = EstatePhotos::store($this->house(), $this->cameraFile('2025-11-03'), ['section' => 'pipes', 'room' => '  Bad ', 'note' => ''], $this->user);

        $this->assertSame(['2025-11-03', 'Bad', null, 'pipes'], [$photo->taken_on->toDateString(), $photo->room, $photo->note, $photo->section]);
        [$large, $small] = [Storage::disk('secure')->get($photo->path), Storage::disk('secure')->get($photo->thumb_path)];
        $this->assertSame([[2000, 1000], [480, 240]], array_map(fn (string $image): array => array_slice(getimagesizefromstring($image), 0, 2), [$large, $small]));
        $this->assertStringNotContainsString('Exif', $large);

        $photo->delete();
        $this->assertSame([], Storage::disk('secure')->allFiles());
    }

    public function test_pictures_are_added_changed_and_removed(): void
    {
        $house = $this->house();
        $unit = $house->units()->create(['name' => 'Erdgeschoss']);
        $this->actingAs($this->user);

        $page = Volt::test('real-estate.photos', ['realEstateId' => $house->id])->assertSee('bevor die Wand zugeht')
            ->call('startAdding')->set('target.section', 'pipes')->set('target.unit_id', (string) $unit->id)->set('target.room', 'Küche');

        foreach (['a.jpg', 'b.jpg'] as $name) {
            $page->set('upload', UploadedFile::fake()->image($name, 50, 50))->call('store')->assertHasNoErrors();
        }

        $page->set('upload', UploadedFile::fake()->create('boese.php', 5))->call('store')->assertHasErrors('upload')
            ->set('target.unit_id', '999999')->set('upload', UploadedFile::fake()->image('c.jpg', 50, 50))->call('store')->assertHasErrors('target.unit_id');
        [$first, $second] = $house->photos()->orderBy('id')->get()->all();
        $this->assertSame(['Erdgeschoss · Küche', 2], [$first->place(), $house->photos()->count()]);

        $page->set('view', 'pipes')->assertSee('Erdgeschoss · Küche')
            ->call('open', $first->id)->set('details.note', 'Rohr 40 cm')->set('details.taken_on', '2030-01-01')->call('save')->assertHasErrors('details.taken_on')
            ->set('details.taken_on', '2026-05-01')->call('save')->assertHasNoErrors()->assertSee('Rohr 40 cm')
            ->call('toggleCover', $first->id)->call('toggleCover', $second->id);
        $this->assertSame([$second->id], $house->photos()->where('is_cover', true)->pluck('id')->all());
        $this->get(route('real-estate.index'))->assertSee(route('real-estate.photo', [$house->id, $second->id]), false);

        // Only what is filled in changes for several pictures.
        $page->call('toggleChoosing')->call('changeChosen')->assertHasErrors('chosen')
            ->set('chosen', [(string) $first->id, (string) $second->id])->set('change.section', 'after')->call('changeChosen')->assertHasNoErrors();
        $this->assertSame(['after', 'Küche', $unit->id], [$first->refresh()->section, $first->room, $first->unit_id]);

        $page->call('toggleChoosing')->set('chosen', [$first->id])->call('deleteChosen')->call('delete', $second->id);
        $this->assertSame(0, $house->photos()->count());
    }

    public function test_before_and_after_stand_side_by_side_and_starred_ones_come_as_zip(): void
    {
        $house = $this->house();
        $this->photo($house, 'before', 'Bad');
        $after = $this->photo($house, 'after', 'bad', ['starred' => true]);
        $this->photo($house, 'before', 'Flur');
        $this->photo($house, 'after', '');

        $pairs = EstatePhotos::comparisons($house->fresh());
        $this->assertSame([1, $after->id], [count($pairs), $pairs[0]['after'][0]->id]);
        $this->assertSame(['bad', 'Ohne Raum'], array_column(EstatePhotos::groups($house->fresh(), 'after'), 'title'));

        $response = $this->actingAs($this->user)->get(route('real-estate.photos-zip', ['realEstate' => $house->id]))->assertOk();
        $zip = new ZipArchive;
        $zip->open($response->baseResponse->getFile()->getPathname());
        $this->assertSame([1, '01-bad.jpg'], [$zip->numFiles, $zip->getNameIndex(0)]);
        $this->get(route('real-estate.show', ['realEstate' => $house->id, 'tab' => 'photos', 'pictures' => 'compare']))->assertOk()->assertSee('Vorher und nachher');
    }

    public function test_the_app_manages_pictures_and_strangers_see_nothing(): void
    {
        $house = $this->house();
        $base = '/api/v1/real-estate/'.$house->id.'/photos';
        $headers = ['Accept' => 'application/json', 'Authorization' => 'Bearer '.$this->postJson('/api/v1/auth/login', ['username' => $this->user->email, 'password' => 'password', 'device_name' => 'iPhone'])->json('data.token')];

        $id = $this->post($base, ['section' => 'site', 'room' => 'Dach', 'photo' => UploadedFile::fake()->image('a.jpg', 40, 40)], $headers)->assertCreated()->assertJsonPath('data.photos.0.room', 'Dach')->json('data.id');
        $this->putJson("$base/$id", ['starred' => true, 'cover' => true], $headers)->assertOk()->assertJsonPath('data.photos.0.cover', true)->assertJsonPath('data.photos.0.room', 'Dach');
        $this->putJson("$base/$id", ['section' => 'after', 'room' => 'Dachstuhl'], $headers)->assertOk()->assertJsonPath('data.photos.0.section', 'after')->assertJsonPath('data.photos.0.starred', true);
        $this->get("$base/$id?small=1", $headers)->assertOk()->assertHeader('Content-Type', 'image/jpeg');
        $this->get("$base/zip", $headers)->assertOk();

        [$stranger] = $this->memberWithHousehold();
        $this->app['auth']->forgetGuards();
        $this->actingAs($stranger)->get(route('real-estate.photo', [$house->id, $id]))->assertNotFound();
        $this->get(route('real-estate.photos-zip', $house->id))->assertNotFound();

        $this->app['auth']->forgetGuards();
        $this->deleteJson("$base/$id", [], $headers)->assertOk()->assertJsonPath('data.photos', []);
    }

    public function test_deleting_the_property_removes_its_pictures(): void
    {
        $house = $this->house();
        $this->photo($house, 'site', 'Bad');
        $house->delete();

        $this->assertSame([[], 0], [Storage::disk('secure')->allFiles(), RealEstatePhoto::count()]);
    }
}
