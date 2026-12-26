<?php

namespace Tests\Feature;

use App\Models\Household;
use App\Models\HouseholdMember;
use App\Models\User;
use App\Support\Addons;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\CreatesHouseholdMembers;
use Tests\TestCase;

class RequestMemoTest extends TestCase
{
    use CreatesHouseholdMembers, RefreshDatabase;

    public function test_the_household_of_a_member_is_looked_up_once_and_again_after_a_change(): void
    {
        $user = User::factory()->create();
        $this->assertNull($user->currentHousehold());

        $household = Household::factory()->create(['name' => 'Alt']);
        $membership = HouseholdMember::create(['household_id' => $household->id, 'user_id' => $user->id, 'role' => 'member', 'joined_at' => now()]);
        $this->assertTrue($household->is($user->currentHousehold()));

        DB::enableQueryLog();
        $user->currentHousehold()->name = 'Nur hier geändert';
        $this->assertSame(['Alt', true], [$user->currentHousehold()->name, Addons::allowed($user, Addons::PORTFOLIO)]);
        DB::flushQueryLog();
        Addons::allowed($user, Addons::PORTFOLIO);
        $this->assertSame([], DB::getQueryLog());

        $household->update(['name' => 'Neu']);
        $this->assertSame('Neu', $user->currentHousehold()->name);

        // A module switched off for the member counts at once, also when written without the model.
        HouseholdMember::query()->whereKey($membership->id)->update(['permissions' => [Addons::PORTFOLIO => false]]);
        $this->assertFalse(Addons::allowed($user, Addons::PORTFOLIO));

        $membership->delete();
        $this->assertNull($user->currentHousehold());
    }

    public function test_a_page_does_not_ask_for_the_household_for_every_entry_of_the_menu(): void
    {
        [$user] = $this->memberWithHousehold();
        $this->actingAs($user);
        $households = 0;
        DB::listen(function ($query) use (&$households): void {
            $households += str_contains($query->sql, 'household_members') ? 1 : 0;
        });

        $this->get(route('notes.index'))->assertOk();

        $this->assertLessThan(15, $households);
    }
}
