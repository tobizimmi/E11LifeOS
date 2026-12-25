<?php

namespace Tests\Feature;

use App\Models\PushMessage;
use App\Models\User;
use App\Support\NotificationTopics;
use App\Support\WebPush;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\URL;
use Livewire\Volt\Volt;
use Tests\Concerns\CreatesHouseholdMembers;
use Tests\Concerns\DecryptsWebPush;
use Tests\TestCase;

class CalmNotificationsTest extends TestCase
{
    use CreatesHouseholdMembers, DecryptsWebPush, RefreshDatabase;

    /** @var array<string, mixed> */
    private array $keys;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();

        $keys = WebPush::generateKeys();
        config(['services.webpush.public_key' => $keys['publicKey'], 'services.webpush.private_key' => $keys['privateKey'], 'services.webpush.subject' => 'mailto:test@example.com']);
        Http::preventStrayRequests();
        Http::fake(['fcm.googleapis.com/*' => Http::response('', 201)]);

        $this->travelTo('2026-12-09 09:30:00');
        [$this->user] = $this->memberWithHousehold();
        [, $this->keys] = $this->deviceWithKeys($this->user, 'https://fcm.googleapis.com/fcm/send/abc123');
        $this->actingAs($this->user);
    }

    public function test_with_fixed_times_everything_that_can_wait_comes_as_one_push_per_time(): void
    {
        NotificationTopics::saveTimes($this->user, [18, 8, 13]);
        app(WebPush::class)->releaseQuiet();

        app(WebPush::class)->send($this->user, 'Milch fehlt', 'x', url('shopping-list'));
        app(WebPush::class)->send($this->user, 'Neue Rechnung', 'x', url('finance'));
        Http::assertNothingSent();
        $this->assertSame(2, $this->user->notifications()->count());

        $this->travelTo('2026-12-09 12:55:00');
        $this->assertSame(0, app(WebPush::class)->releaseQuiet());

        $this->travelTo('2026-12-09 13:05:00');
        $this->assertSame(1, app(WebPush::class)->releaseQuiet());
        Http::assertSentCount(1);
        $shown = $this->shown();
        $this->assertCount(1, $shown);
        $this->assertStringContainsString("• Milch fehlt\n• Neue Rechnung", $shown[0]['body']);

        // One push per time: what comes later waits for the evening.
        app(WebPush::class)->send($this->user, 'Nachzügler', 'x', url('finance'));
        $this->travelTo('2026-12-09 13:40:00');
        $this->assertSame(0, app(WebPush::class)->releaseQuiet());
        $this->travelTo('2026-12-09 18:00:00');
        $this->assertSame(1, app(WebPush::class)->releaseQuiet());
        $this->assertSame('Nachzügler', $this->shown()[0]['title']);
        $this->assertSame(0, PushMessage::whereNull('delivered_at')->count());
    }

    public function test_urgent_chosen_moments_and_topics_set_to_at_once_do_not_wait(): void
    {
        NotificationTopics::saveTimes($this->user, [8, 13, 18]);
        NotificationTopics::save($this->user, ['tasks' => NotificationTopics::NOW]);

        app(WebPush::class)->send($this->user, 'Tablette', 'x', url('health'), urgent: true);
        app(WebPush::class)->send($this->user, 'Kursziel', 'x', url('portfolio'), onTime: true);
        app(WebPush::class)->send($this->user, 'Aufgabe', 'x', url('tasks'));

        Http::assertSentCount(3);
    }

    public function test_without_fixed_times_a_push_still_comes_at_once(): void
    {
        app(WebPush::class)->send($this->user, 'Milch fehlt', 'x', url('shopping-list'));

        Http::assertSentCount(1);
    }

    public function test_less_of_this_in_the_push_turns_the_topic_down_to_the_list_in_the_app(): void
    {
        app(WebPush::class)->send($this->user, 'Milch fehlt', 'x', url('shopping-list'));
        $link = $this->shown()[0]['actions'][0]['url'];
        auth()->logout();

        $this->postJson(route('push.less', ['user' => $this->user->id, 'topic' => 'finance']))->assertForbidden();
        $this->postJson(str_replace('/shopping?', '/finance?', $link))->assertForbidden();
        $this->postJson(URL::temporarySignedRoute('push.less', now()->addDay(), ['user' => $this->user->id, 'topic' => 'nonsense']))->assertNotFound();
        $this->postJson($link)->assertOk();

        $this->user->refresh();
        $this->assertSame(NotificationTopics::BELL, NotificationTopics::level($this->user, 'shopping'));
        $this->assertSame(NotificationTopics::ALL, NotificationTopics::level($this->user, 'finance'));

        app(WebPush::class)->send($this->user, 'Brot fehlt', 'x', url('shopping-list'));
        Http::assertSentCount(1);
        $this->assertSame(2, $this->user->notifications()->count());
    }

    public function test_the_list_offers_fixed_times_once_and_less_can_be_undone(): void
    {
        app(WebPush::class)->send($this->user, 'Milch fehlt', 'x', url('shopping-list'));
        $id = $this->user->notifications()->firstOrFail()->id;

        Volt::test('notifications.index')
            ->assertSee(__('Yes, three times a day'))
            ->call('less', $id)
            ->call('undoLess', 'shopping', NotificationTopics::ALL)
            ->call('calm')
            ->assertDontSee(__('Yes, three times a day'));

        $this->user->refresh();
        $this->assertSame(NotificationTopics::ALL, NotificationTopics::level($this->user, 'shopping'));
        $this->assertSame([8, 13, 18], NotificationTopics::times($this->user));
    }

    public function test_the_profile_form_keeps_the_topics_when_the_times_change(): void
    {
        Volt::test('profile.calm-notifications-form')
            ->call('setLevel', 'finance', NotificationTopics::NOW)
            ->set('bundled', true)->set('times', ['', '', ''])->call('save')->assertHasErrors('times')
            ->set('times', ['19', '7', ''])->call('save')->assertHasNoErrors();

        $this->user->refresh();
        $this->assertSame([7, 19], NotificationTopics::times($this->user));
        $this->assertSame(NotificationTopics::NOW, NotificationTopics::level($this->user, 'finance'));

        Volt::test('profile.calm-notifications-form')->assertSet('times', ['7', '19', ''])->set('bundled', false)->call('save');
        $this->assertSame([], NotificationTopics::times($this->user->refresh()));
    }

    /**
     * @return list<array<string, mixed>> what the last push showed
     */
    private function shown(): array
    {
        /** @var Request $request */
        $request = Http::recorded()->last()[0];

        return json_decode($this->decryptPush($request->body(), $this->keys), true)['messages'];
    }
}
