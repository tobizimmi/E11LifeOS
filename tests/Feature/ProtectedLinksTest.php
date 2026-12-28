<?php

namespace Tests\Feature;

use App\Models\ApiToken;
use App\Models\BankAccount;
use App\Models\Collection;
use App\Models\CollectionProperty;
use App\Models\Household;
use App\Models\Item;
use App\Models\Link;
use App\Models\Portfolio;
use App\Models\PortfolioPosition;
use App\Models\Transaction;
use App\Models\TrustedDevice;
use App\Models\User;
use App\Support\Addons;
use App\Support\Links;
use App\Support\LinkTargets;
use App\Support\Mentions;
use App\Support\Security\Vault;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Volt\Volt;
use Tests\Concerns\CreatesHouseholdMembers;
use Tests\Concerns\SignsAsDevice;
use Tests\TestCase;

/**
 * Bookings and holdings can be linked, but only their owner sees them, only in the browser and only while
 * the protected areas are open.
 */
class ProtectedLinksTest extends TestCase
{
    use CreatesHouseholdMembers, RefreshDatabase, SignsAsDevice;

    /**
     * @return array{User, Household, Transaction, Item}
     */
    private function memberWithBooking(): array
    {
        [$user, $household] = $this->memberWithHousehold();
        $household->update(['addons' => [...($household->addons ?? []), Addons::FINANCE => true, Addons::PORTFOLIO => true]]);
        $user->forceFill(['vault_enabled_at' => now()])->save();
        $this->actingAs($user->fresh());
        $account = BankAccount::create(['household_id' => $household->id, 'user_id' => $user->id, 'name' => 'Giro']);
        $booking = Transaction::factory()->create(['bank_account_id' => $account->id, 'user_id' => $user->id, 'household_id' => $household->id, 'counterparty' => 'Baumarkt Geheim', 'purpose' => 'Fliesen', 'amount' => -45.9, 'booked_on' => today()]);
        $page = Item::factory()->create(['household_id' => $household->id, 'created_by' => $user->id, 'type' => Item::TYPE_NOTE, 'title' => 'Badumbau', 'visibility' => 'shared']);
        $device = TrustedDevice::create(['user_id' => $user->id, 'name' => 'Mac', 'token' => hash('sha256', 'secret'), 'public_key' => $this->newDeviceKey(), 'approved_at' => now(), 'last_used_at' => now()]);
        $this->withCredentials()->withCookie(Vault::cookieName(), 'secret');
        $this->provenAs($device);

        return [$user->fresh(), $household, $booking, $page];
    }

    public function test_a_booking_is_linked_only_by_its_owner_and_shown_only_while_open(): void
    {
        [$user, $household, $booking, $page] = $this->memberWithBooking();
        Links::addManual(Links::ITEM, $page->id, LinkTargets::TRANSACTION, $booking->id, $household->id, $user->id);
        $this->assertSame(1, Link::count());

        $this->get(route('pages.index', $page))->assertOk()->assertDontSee('Baumarkt Geheim');
        $this->get(route('links.open', ['transaction', $booking->id]))->assertRedirect(route('vault.unlock'));

        $this->withSession(['auth.password_confirmed_at' => now()->getTimestamp()]);
        $shown = $this->get(route('pages.index', $page))->assertOk()->assertSee('Baumarkt Geheim')->assertSee('data-vault-content', false);
        $this->assertStringContainsString('no-store', (string) $shown->headers->get('Cache-Control'));
        $this->get(route('links.open', ['transaction', $booking->id]))->assertRedirect(route('finance.index', ['tab' => 'transactions', 'tx' => $booking->id]));
        $this->get(route('finance.index', ['tab' => 'transactions', 'tx' => $booking->id]))->assertOk()->assertSee('Baumarkt Geheim')->assertSee('Du siehst eine einzelne Buchung');

        // Everybody else in the household sees the page without it.
        $this->actingAs($this->addMemberTo($household));
        $this->get(route('pages.index', $page))->assertOk()->assertSee('Badumbau')->assertDontSee('Baumarkt Geheim');
        $this->assertSame([], Links::nodes([['transaction', $booking->id]], auth()->user(), $household->id));

        $booking->delete();
        $this->assertSame(0, Link::count());
    }

    public function test_protected_records_are_offered_only_when_asked_for(): void
    {
        [$user, $household, $booking] = $this->memberWithBooking();
        // No session to prove the device in this test: without the lock everything is open.
        config(['security.require_vault' => false]);
        $user->forceFill(['vault_enabled_at' => null])->save();
        $this->actingAs($user);
        $holding = PortfolioPosition::create(['portfolio_id' => Portfolio::create(['user_id' => $user->id, 'name' => 'Depot'])->id, 'symbol' => 'SAP.DE', 'name' => 'SAP', 'quantity' => 3, 'avg_buy_price' => 100, 'currency' => 'EUR']);

        // What ends up in a text that others read.
        $this->assertSame([], Links::search('Baumarkt', $user, $household->id));
        $this->assertSame([], Mentions::everything('Baumarkt', $user, $household->id, false));

        $this->assertSame(['transaction:'.$booking->id], array_map(fn (array $node): string => $node['type'].':'.$node['id'], Links::search('45,90', $user, $household->id, only: 'transaction')));
        $this->assertSame('SAP', Links::search('sap', $user, $household->id, only: 'position')[0]['title']);
        $this->assertCount(1, Links::search('Baumarkt', $user, $household->id, protected: true));
        $this->assertArrayHasKey('transaction', LinkTargets::relationTargets($user, $household->id));

        // Neither the partner nor the app gets them.
        $partner = $this->addMemberTo($household);
        $this->assertSame([], Links::search('', $partner, $household->id, only: 'position'));
        $this->withToken(ApiToken::issue($user, 'iPhone'));
        $this->getJson(route('api.v1.links.targets', ['only' => 'transaction']))->assertOk()->assertJsonCount(0, 'data');
        $this->getJson(route('api.v1.links.targets', ['keys' => 'transaction:'.$booking->id.',position:'.$holding->id]))->assertOk()->assertJsonCount(0, 'data');
    }

    public function test_a_column_with_bookings_keeps_what_the_viewer_may_not_see(): void
    {
        [$user, $household, $booking] = $this->memberWithBooking();
        config(['security.require_vault' => false]);
        $user->forceFill(['vault_enabled_at' => null])->save();
        $this->actingAs($user);
        $collection = Collection::factory()->for($household)->create(['name' => 'Ausgaben']);
        $column = CollectionProperty::create(['collection_id' => $collection->id, 'name' => 'Buchung', 'type' => CollectionProperty::TYPE_RELATION, 'position' => 1, 'options' => ['target' => 'transaction']]);
        $entry = Item::factory()->create(['household_id' => $household->id, 'created_by' => $user->id, 'collection_id' => $collection->id, 'type' => Item::TYPE_ENTRY, 'title' => 'Fliesen', 'visibility' => 'shared', 'properties' => [$column->id => ['transaction:'.$booking->id]]]);

        Volt::test('collections.show', ['collection' => $collection->id])->set('viewMode', 'table')->assertSee('Baumarkt Geheim');

        $this->actingAs($this->addMemberTo($household));
        Volt::test('collections.show', ['collection' => $collection->id])->set('viewMode', 'table')->assertSee('Fliesen')->assertDontSee('Baumarkt Geheim')
            ->call('editEntry', $entry->id)->set('form.title', 'Neue Fliesen')->call('saveEntryForm');
        $this->assertSame(['transaction:'.$booking->id], $entry->fresh()->propertyValue($column));
    }
}
