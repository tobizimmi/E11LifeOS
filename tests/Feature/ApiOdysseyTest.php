<?php

namespace Tests\Feature;

use App\Models\OdysseyPlan;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\CreatesHouseholdMembers;
use Tests\TestCase;

/**
 * Mobile API: Odyssey plan.
 */
class ApiOdysseyTest extends TestCase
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

    public function test_index_update_clear_and_task(): void
    {
        [$user, $household] = $this->memberWithHousehold();
        $headers = $this->headersFor($user);

        $this->getJson('/api/v1/odyssey', $headers)->assertOk()->assertJsonCount(3, 'data.plans');

        $this->putJson('/api/v1/odyssey/wildcard', [
            'title' => 'Studio am See',
            'summary' => 'Selbstständig.',
            'years' => ['Werkstatt mieten'],
            'year_dates' => ['2027-01-01'],
            'questions' => ['Wovon lebe ich?'],
            'next_step' => 'Werkstatt anschauen',
            'weather' => 'Spannend',
            'gauges' => ['liking' => 9, 'confidence' => 3],
        ], $headers)->assertOk()->assertJsonPath('data.title', 'Studio am See')->assertJsonPath('data.gauges.liking', OdysseyPlan::GAUGE_MAX);

        $this->postJson('/api/v1/odyssey/wildcard/task', [], $headers)->assertCreated()->assertJsonStructure(['data' => ['task_id']]);

        $this->deleteJson('/api/v1/odyssey/wildcard', [], $headers)->assertOk()->assertJsonPath('data.title', null);

        $this->putJson('/api/v1/odyssey/nonsense', ['gauges' => []], $headers)->assertStatus(404);
    }

    public function test_snapshots_and_ai_guard(): void
    {
        [$user, $household] = $this->memberWithHousehold();
        $headers = $this->headersFor($user);
        OdysseyPlan::create(['user_id' => $user->id, 'household_id' => $household->id, 'variant' => 'current', 'title' => 'Plan']);

        $id = $this->postJson('/api/v1/odyssey/snapshot', [], $headers)->assertCreated()->json('data.id');
        $this->getJson("/api/v1/odyssey/snapshots/{$id}", $headers)->assertOk()->assertJsonCount(1, 'data.plans');

        // AI is not configured in tests, so the endpoint refuses rather than calling out.
        $this->postJson('/api/v1/odyssey/current/ai', ['mode' => 'questions'], $headers)->assertStatus(422);
    }

    public function test_sharing_grants_read_access(): void
    {
        [$owner, $household] = $this->memberWithHousehold();
        $partner = $this->addMemberTo($household);
        OdysseyPlan::create(['user_id' => $owner->id, 'household_id' => $household->id, 'variant' => 'current', 'title' => 'Teilplan']);

        $ownerHeaders = $this->headersFor($owner);
        $this->putJson('/api/v1/odyssey/shares', ['user_id' => $partner->id], $ownerHeaders)->assertOk()->assertJsonPath('data.my_shares', [$partner->id]);

        $partnerHeaders = $this->headersFor($partner);
        $this->getJson("/api/v1/odyssey/shared/{$owner->id}", $partnerHeaders)->assertOk()->assertJsonPath('data.plans.0.title', 'Teilplan');

        $this->deleteJson("/api/v1/odyssey/shares/{$partner->id}", [], $ownerHeaders)->assertOk();
        $this->getJson("/api/v1/odyssey/shared/{$owner->id}", $partnerHeaders)->assertStatus(403);
    }

    public function test_pdf_export(): void
    {
        [$user] = $this->memberWithHousehold();
        $headers = $this->headersFor($user);

        $response = $this->get('/api/v1/odyssey/pdf', $headers);
        $response->assertOk();
        $this->assertSame('application/pdf', $response->headers->get('Content-Type'));
    }
}
