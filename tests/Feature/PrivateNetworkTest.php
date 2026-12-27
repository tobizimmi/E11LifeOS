<?php

namespace Tests\Feature;

use App\Models\Automation;
use App\Models\CalendarSubscription;
use App\Models\MailAccount;
use App\Models\NetworkDrive;
use App\Models\PaperlessInstance;
use App\Models\SmartHomeConnection;
use App\Support\Automation\AutomationEngine;
use App\Support\IcsCalendar;
use App\Support\Mail\Mailbox;
use App\Support\Mail\MailSender;
use App\Support\Paperless\PaperlessClient;
use App\Support\Security\PrivateNetwork;
use App\Support\Security\UrlGuard;
use App\Support\SmartHome\WebSocketClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Livewire\Volt\Volt;
use Tests\Concerns\CreatesHouseholdMembers;
use Tests\TestCase;
use Throwable;

/**
 * The VPN leads into the operator's home network: only households with an administrator may use it.
 */
class PrivateNetworkTest extends TestCase
{
    use CreatesHouseholdMembers, RefreshDatabase;

    private const WIREGUARD = "[Interface]\nPrivateKey = cGFzc3dvcmRwYXNzd29yZHBhc3N3b3JkcGFzc3dvcmQ=\nAddress = 10.8.0.2/32\n\n[Peer]\nPublicKey = cHVibGljcHVibGljcHVibGljcHVibGljcHVibGljcHU=\nAllowedIPs = 192.168.1.0/24\nEndpoint = vpn.example.com:51820\n";

    private const HOME = 'http://192.168.1.10:8000';

    protected function setUp(): void
    {
        parent::setUp();

        Http::preventStrayRequests();
        config(['security.private_network' => 'admins', 'vpn.enabled' => true, 'vpn.wireguard_config' => self::WIREGUARD, 'vpn.socks_port' => 25555]);
        UrlGuard::resolveUsing(fn (string $host): array => str_ends_with($host, '.example.com') ? ['93.184.216.34'] : ($host === 'rebind.example.org' ? ['192.168.1.10'] : []));
    }

    protected function tearDown(): void
    {
        UrlGuard::resolveUsing(null);

        parent::tearDown();
    }

    public function test_only_a_household_with_an_administrator_goes_through_the_vpn(): void
    {
        [$admin, $home] = $this->memberWithHousehold();
        $admin->forceFill(['is_admin' => true])->save();
        [, $foreign] = $this->memberWithHousehold();

        $this->assertSame(['proxy' => 'socks5h://127.0.0.1:25555'], PrivateNetwork::httpOptions(self::HOME, $home->id));
        $this->assertSame('127.0.0.1', PrivateNetwork::address('127.0.0.1', $home->id));

        // Others connect to exactly the address that was checked.
        $this->assertSame(['curl' => [CURLOPT_RESOLVE => ['cloud.example.com:443:93.184.216.34']]], PrivateNetwork::httpOptions('https://cloud.example.com/dav', $foreign->id));

        foreach ([self::HOME, 'http://127.0.0.1:3306', 'http://rebind.example.org', 'http://unknown.invalid', 'http://100.64.0.1'] as $url) {
            foreach ([$foreign->id, null] as $household) {
                try {
                    PrivateNetwork::httpOptions($url, $household);
                    $this->fail($url.' must be refused.');
                } catch (ConnectionException) {
                    $this->assertNotNull(PrivateNetwork::refusal($url, $household));
                }
            }
        }
    }

    public function test_a_foreign_household_reaches_the_home_network_through_none_of_the_connections(): void
    {
        [$user, $household] = $this->memberWithHousehold();
        Http::fake();

        // Saved before the rule existed: every connection refuses at the moment it is opened.
        $drive = NetworkDrive::factory()->for($user)->create(['url' => self::HOME]);
        $paperless = PaperlessInstance::create(['household_id' => $household->id, 'user_id' => $user->id, 'name' => 'P', 'url' => self::HOME, 'token' => 'x', 'shared' => false]);
        $home = SmartHomeConnection::create(['household_id' => $household->id, 'type' => SmartHomeConnection::HOME_ASSISTANT, 'name' => 'HA', 'url' => self::HOME, 'token' => 'x']);
        $account = MailAccount::factory()->create(['user_id' => $user->id, 'household_id' => $household->id, 'imap_host' => '127.0.0.1', 'smtp_host' => '127.0.0.1']);
        $calendar = CalendarSubscription::create(['user_id' => $user->id, 'household_id' => $household->id, 'name' => 'C', 'url' => self::HOME.'/a.ics', 'visibility' => 'private']);

        $attempts = [
            'drive' => fn () => $drive->client()->list(),
            'paperless' => fn () => PaperlessClient::for($paperless, $user)->count(),
            'smart home' => fn () => $home->homeAssistant()->states(),
            'live connection' => fn () => WebSocketClient::connect(self::HOME, $household->id),
            'mailbox' => fn () => app(Mailbox::class)->open($account->imapConfig()),
            'sending' => fn () => app(MailSender::class)->send($account, 'a@example.com', 'x', 'x'),
        ];

        foreach ($attempts as $name => $attempt) {
            try {
                $attempt();
                $this->fail($name.' must be refused.');
            } catch (Throwable $exception) {
                $this->assertStringContainsString('Haushalt eines Administrators', $exception->getMessage().$exception->getPrevious()?->getMessage(), $name);
            }
        }

        IcsCalendar::fetch($calendar);
        $this->assertStringContainsString('Haushalt eines Administrators', (string) $calendar->fresh()->error);

        $automation = Automation::factory()->create(['household_id' => $household->id, 'user_id' => $user->id, 'actions' => [['type' => 'webhook', 'url' => self::HOME, 'body' => '']]]);
        $this->assertNotSame('done', app(AutomationEngine::class)->run($automation, 'Test', manual: true)->status);

        Http::assertNothingSent();
    }

    public function test_the_forms_explain_why_the_address_is_refused(): void
    {
        [$user] = $this->memberWithHousehold();
        $this->actingAs($user);

        Volt::test('drives.index')->set('showForm', true)->set('form.name', 'NAS')->set('form.url', self::HOME)->call('save')->assertHasErrors('form.url')->assertSee('Haushalt eines Administrators');
        $this->assertDatabaseCount('network_drives', 0);

        $user->forceFill(['is_admin' => true])->save();
        app()->forgetInstance('request-memo');
        Http::fake(['192.168.1.10:8000/*' => Http::response('<d:multistatus xmlns:d="DAV:"/>', 207)]);
        Volt::test('drives.index')->set('showForm', true)->set('form.name', 'NAS')->set('form.url', self::HOME)->call('save')->assertHasNoErrors();
        $this->assertDatabaseCount('network_drives', 1);
    }

    public function test_the_mail_certificate_is_checked_against_the_name_of_the_server(): void
    {
        [$user, $household] = $this->memberWithHousehold();
        $account = MailAccount::factory()->create(['user_id' => $user->id, 'household_id' => $household->id]);
        $transport = (fn () => $this->transport($account))->call(app(MailSender::class));
        $stream = $transport->getStream();

        $this->assertSame('93.184.216.34', $stream->getHost());
        $this->assertSame(['peer_name' => 'smtp.example.com'], $stream->getStreamOptions()['ssl']);
    }
}
