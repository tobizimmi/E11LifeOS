<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Livewire\Volt\Volt;
use Tests\Concerns\CreatesHouseholdMembers;
use Tests\TestCase;

class SpeechToTextTest extends TestCase
{
    use CreatesHouseholdMembers, RefreshDatabase;

    private function recording(): UploadedFile
    {
        return UploadedFile::fake()->createWithContent('speech.mp4', str_repeat('a', 2000));
    }

    public function test_a_recording_is_written_down_by_the_own_server(): void
    {
        config(['services.speech.url' => 'https://whisper.example.com/', 'services.speech.key' => 'secret', 'services.speech.model' => 'small']);
        Http::fake(['whisper.example.com/*' => Http::response(['text' => " Zwei Liter Milch,\n Brot und Eier. "])]);
        [$user] = $this->memberWithHousehold();
        $this->actingAs($user);

        $this->postJson(route('speech.transcribe'), ['audio' => $this->recording()])->assertOk()->assertExactJson(['text' => 'Zwei Liter Milch, Brot und Eier.']);
        Http::assertSent(fn (Request $request): bool => $request->url() === 'https://whisper.example.com/v1/audio/transcriptions'
            && $request->hasHeader('Authorization', 'Bearer secret') && $request->hasFile('file', null, 'speech.mp4'));
        $this->get(route('kiosk.index'))->assertSee('name="e11-speech"', false);
    }

    public function test_what_whisper_makes_up_in_silence_does_not_count(): void
    {
        config(['services.speech.url' => 'https://whisper.example.com/v1']);
        Http::fake(['whisper.example.com/*' => Http::sequence()->push(['text' => 'Untertitel der Amara.org-Community'])->push(['text' => 'Vielen Dank.'])->push(['text' => 'Brot'])]);
        [$user] = $this->memberWithHousehold();
        $this->actingAs($user);

        foreach (['', '', 'Brot'] as $expected) {
            $this->postJson(route('speech.transcribe'), ['audio' => $this->recording()])->assertOk()->assertExactJson(['text' => $expected]);
        }
    }

    public function test_without_a_server_nothing_changes_and_a_silent_server_is_reported(): void
    {
        config(['services.speech.url' => '']);
        $this->postJson(route('speech.transcribe'))->assertUnauthorized();
        [$user] = $this->memberWithHousehold();
        $this->actingAs($user);
        $this->postJson(route('speech.transcribe'), ['audio' => $this->recording()])->assertNotFound();
        $this->get(route('kiosk.index'))->assertDontSee('name="e11-speech"', false);

        config(['services.speech.url' => 'https://whisper.example.com']);
        Http::fake(['whisper.example.com/*' => Http::response('', 500)]);
        $this->postJson(route('speech.transcribe'), ['audio' => $this->recording()])->assertStatus(503);
        $this->postJson(route('speech.transcribe'))->assertUnprocessable();
    }

    public function test_recordings_travel_unencrypted_only_through_the_vpn(): void
    {
        $admin = User::factory()->create();
        $admin->forceFill(['is_admin' => true])->save();
        $this->actingAs($admin);

        Volt::test('admin.settings')->set('form.speech_url', 'http://whisper.example.com')->call('save')->assertHasErrors('form.speech_url')
            ->set('form.speech_url', 'http://127.0.0.1:8000')->call('save')->assertHasNoErrors();
        $this->assertSame('http://127.0.0.1:8000', config('services.speech.url'));
    }
}
