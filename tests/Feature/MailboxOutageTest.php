<?php

namespace Tests\Feature;

use App\Support\ErrorReporter;
use App\Support\Mail\Mailbox;
use App\Support\Mail\MailboxUnreachable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use RuntimeException;
use Tests\TestCase;

class MailboxOutageTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['cache.stores.monitoring' => ['driver' => 'array']]);
        Cache::forgetDriver('monitoring');
        $this->travelTo(Carbon::parse('2026-12-31 08:00'));
    }

    /**
     * Tries the mail server every two minutes without success; returns how many errors the list has then.
     */
    private function unreachableFor(int $minutes, string $host = 'imap.example.com'): int
    {
        for ($minute = 0; $minute < $minutes; $minute += 2) {
            ErrorReporter::handle(new MailboxUnreachable($host, 'Connection timed out'));
            $this->travel(2)->minutes();
        }

        return $this->errorCount();
    }

    private function errorCount(): int
    {
        return count(Cache::store('monitoring')->get(ErrorReporter::CACHE_KEY, []));
    }

    public function test_a_short_outage_of_a_mail_server_is_no_error(): void
    {
        $this->assertSame(0, $this->unreachableFor(20));
        // It answered in between: a new outage starts from the beginning, and each server counts on its own.
        $this->travel(20)->minutes();
        $this->assertSame(0, $this->unreachableFor(20));
        $this->assertSame(0, $this->unreachableFor(20, 'imap.example.org'));
    }

    public function test_a_long_outage_is_reported_once_an_hour(): void
    {
        $this->assertSame(1, $this->unreachableFor(60));
        $this->assertSame(2, $this->unreachableFor(60));
    }

    public function test_a_server_that_cannot_right_now_is_an_outage_and_a_wrong_password_is_not(): void
    {
        $busy = Mailbox::refusal('NO [UNAVAILABLE] Account is temporarily unavailable.', 'Mailbox login failed', 'imap.example.com');
        $this->assertInstanceOf(MailboxUnreachable::class, $busy);
        $this->assertSame('Mailbox login failed: NO [UNAVAILABLE] Account is temporarily unavailable.', $busy->getMessage());
        ErrorReporter::handle($busy);
        $this->assertSame(0, $this->errorCount());

        $wrong = Mailbox::refusal('NO [AUTHENTICATIONFAILED] Invalid credentials', 'Mailbox login failed', 'imap.example.com');
        $this->assertNotInstanceOf(MailboxUnreachable::class, $wrong);
        ErrorReporter::handle($wrong);
        $this->assertSame(1, $this->errorCount());
    }

    public function test_other_mail_errors_are_reported_at_once(): void
    {
        ErrorReporter::handle(new RuntimeException('Mailbox login failed'));
        $this->assertSame(1, $this->errorCount());
    }
}
