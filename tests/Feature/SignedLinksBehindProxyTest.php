<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Auth\Notifications\VerifyEmail;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\URL;
use Tests\TestCase;

/**
 * The proxy maps https://example.com/E11LifeOS onto an internal server that knows nothing of that
 * path, but links in mails and notifications are signed with it.
 */
class SignedLinksBehindProxyTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.url' => 'https://example.com/E11LifeOS']);
        $this->app->detectEnvironment(fn (): string => 'staging');
        URL::forceRootUrl('https://example.com/E11LifeOS');
        URL::forceScheme('https');
    }

    /**
     * The address as the internal server sees it.
     */
    private function inside(string $link): string
    {
        return str_replace('https://example.com/E11LifeOS/', 'http://127.0.0.1:3020/', $link);
    }

    public function test_the_link_to_confirm_the_e_mail_address_works(): void
    {
        $user = User::factory()->unverified()->create();
        $link = (new VerifyEmail)->toMail($user)->actionUrl;

        $this->actingAs($user)->get($this->inside($link))->assertRedirect();
        $this->assertTrue($user->fresh()?->hasVerifiedEmail());
    }

    public function test_buttons_of_a_notification_work_but_not_when_changed(): void
    {
        $user = User::factory()->create();
        $link = URL::temporarySignedRoute('push.less', now()->addWeek(), ['user' => $user->id, 'topic' => 'tasks']);

        $this->post($this->inside($link))->assertSuccessful();
        $this->post($this->inside(str_replace('/tasks', '/mail', $link)))->assertForbidden();
        $this->travel(8)->days();
        $this->post($this->inside($link))->assertForbidden();
    }
}
