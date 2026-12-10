<?php

namespace Tests\Feature;

use App\Support\SmartCapture;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Volt\Volt;
use Tests\Concerns\CreatesHouseholdMembers;
use Tests\TestCase;

class QuickCapturePreviewTest extends TestCase
{
    use CreatesHouseholdMembers, RefreshDatabase;

    public function test_the_capture_box_shows_a_live_preview_of_what_will_be_created(): void
    {
        [$user] = $this->memberWithHousehold();
        $this->actingAs($user);

        Volt::test('quick-capture')
            ->set('title', 'Einkauf: Milch')
            ->assertSee(__('Will be created as'))
            ->assertSee(SmartCapture::labels()['shopping']);
    }

    public function test_the_preview_is_empty_without_text(): void
    {
        [$user] = $this->memberWithHousehold();
        $this->actingAs($user);

        Volt::test('quick-capture')->assertDontSee(__('Will be created as'));
    }
}
