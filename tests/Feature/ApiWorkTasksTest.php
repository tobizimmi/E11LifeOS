<?php

namespace Tests\Feature;

use App\Models\Collection;
use App\Models\Space;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\Concerns\CreatesHouseholdMembers;
use Tests\TestCase;

/**
 * The app keeps work tasks out of its normal lists and asks for the password before showing them.
 */
class ApiWorkTasksTest extends TestCase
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
     * @return array{0: array<string, string>, 1: int, 2: int, 3: int, 4: int} headers, household, work space, work task, private task
     */
    private function scenario(): array
    {
        $this->travelTo(Carbon::parse('2026-06-15 09:00:00'));
        [$user, $household] = $this->memberWithHousehold();
        $headers = $this->headersFor($user);

        $space = $this->postJson('/api/v1/spaces', ['name' => 'Firma', 'icon' => '⚽'], $headers)->json('data.id');
        $work = $this->postJson('/api/v1/tasks', ['text' => 'Angebot schreiben', 'due' => '2026-06-15'], $headers)->json('data.id');
        $private = $this->postJson('/api/v1/tasks', ['text' => 'Blumen gießen', 'due' => '2026-06-15'], $headers)->json('data.id');
        $this->putJson("/api/v1/tasks/{$work}/space", ['space' => $space], $headers)->assertOk();
        Space::findOrFail($space)->update(['context' => Space::CONTEXT_WORK]);

        return [$headers, $household->id, $space, $work, $private];
    }

    public function test_normal_answers_leave_work_tasks_out(): void
    {
        [$headers, $household, $space] = $this->scenario();
        $collection = Collection::tasksFor($household)->id;

        foreach (['/api/v1/tasks', '/api/v1/today', '/api/v1/calendar?from=2026-06-15&to=2026-06-16', "/api/v1/collections/{$collection}/items", "/api/v1/spaces/{$space}"] as $url) {
            $body = (string) $this->getJson($url, $headers)->assertOk()->getContent();
            $this->assertStringNotContainsString('Angebot', $body, $url);
        }

        $this->assertStringContainsString('Blumen', (string) $this->getJson('/api/v1/tasks', $headers)->getContent());
        $this->getJson("/api/v1/spaces/{$space}", $headers)->assertJsonPath('data.tasks_locked', true);
        $this->getJson('/api/v1/tasks/options', $headers)->assertJsonPath('data.has_work', true);
        $this->postJson('/api/v1/focus/import-tasks', [], $headers)->assertOk();
        $this->assertDatabaseMissing('focus_entries', ['title' => 'Angebot schreiben']);
    }

    public function test_work_tasks_need_the_password(): void
    {
        [$headers, , , $work, $private] = $this->scenario();

        $this->getJson('/api/v1/tasks?lens=work', $headers)->assertStatus(423)->assertJsonPath('confirmation_required', true);
        $this->postJson('/api/v1/tasks', ['text' => 'Bericht', 'lens' => 'work'], $headers)->assertStatus(423);
        $this->getJson("/api/v1/tasks/{$work}", $headers)->assertStatus(423);
        $this->postJson("/api/v1/tasks/{$work}/toggle", [], $headers)->assertStatus(423);
        $this->putJson("/api/v1/tasks/{$work}", ['title' => 'x'], $headers)->assertStatus(423);
        $this->putJson("/api/v1/tasks/{$work}/space", ['space' => null], $headers)->assertStatus(423);
        $this->deleteJson("/api/v1/tasks/{$work}", [], $headers)->assertStatus(423);
        $this->postJson("/api/v1/tasks/{$private}/toggle", [], $headers)->assertOk();
        $this->assertDatabaseHas('items', ['id' => $work, 'title' => 'Angebot schreiben', 'done' => false]);

        $this->postJson('/api/v1/auth/confirm-password', ['password' => 'password'], $headers)->assertOk();

        $this->getJson('/api/v1/tasks?lens=work', $headers)->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $work);
        $new = $this->postJson('/api/v1/tasks', ['text' => 'Bericht schreiben', 'lens' => 'work'], $headers)->assertCreated()->json('data.id');
        $this->getJson('/api/v1/tasks?lens=work', $headers)->assertJsonCount(2, 'data');
        $this->assertNotContains($new, array_column($this->getJson('/api/v1/tasks', $headers)->json('data'), 'id'));
        $this->getJson('/api/v1/tasks', $headers)->assertOk()->assertJsonMissing(['title' => 'Angebot schreiben']);
        $this->postJson("/api/v1/tasks/{$work}/toggle", [], $headers)->assertOk()->assertJsonPath('data.done', true);

        $this->deleteJson('/api/v1/auth/confirm-password', [], $headers)->assertOk();
        $this->getJson('/api/v1/tasks?lens=work', $headers)->assertStatus(423);
    }
}
