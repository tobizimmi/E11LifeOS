<?php

namespace Tests\Feature;

use App\Models\ApiToken;
use App\Models\Collection;
use App\Models\Household;
use App\Models\Item;
use App\Models\NetWorthItem;
use App\Models\TrustedDevice;
use App\Models\User;
use App\Support\CollectionTemplates;
use App\Support\Search\EntrySearch;
use App\Support\Search\SearchTerm;
use App\Support\Security\ApiConfirmation;
use App\Support\Security\Vault;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Tests\Concerns\CreatesHouseholdMembers;
use Tests\Concerns\SignsAsDevice;
use Tests\TestCase;

/**
 * Contracts and other chosen collections are part of the protected areas; money, portfolio and health
 * stand only in private pages and only while the areas are open.
 */
class ProtectedCollectionsTest extends TestCase
{
    use CreatesHouseholdMembers, RefreshDatabase, SignsAsDevice;

    /**
     * @return array{User, Household, Collection, Item}
     */
    private function memberWithContracts(): array
    {
        [$user, $household] = $this->memberWithHousehold();
        $user->forceFill(['vault_enabled_at' => now()])->save();
        $this->actingAs($user);
        $contracts = Collection::factory()->for($household)->create(['name' => 'Verträge']);
        CollectionTemplates::apply($contracts, 'contracts');
        $contract = Item::factory()->create(['household_id' => $household->id, 'created_by' => $user->id, 'collection_id' => $contracts->id, 'type' => Item::TYPE_ENTRY, 'title' => 'Telekomvertrag']);
        $device = TrustedDevice::create(['user_id' => $user->id, 'name' => 'Mac', 'token' => hash('sha256', 'secret'), 'public_key' => $this->newDeviceKey(), 'approved_at' => now(), 'last_used_at' => now()]);
        $this->withCredentials()->withCookie(Vault::cookieName(), 'secret');
        $this->provenAs($device);

        return [$user, $household, $contracts->fresh(), $contract];
    }

    private function unlock(): void
    {
        $this->withSession(['auth.password_confirmed_at' => now()->getTimestamp()]);
    }

    private function note(User $user, Household $household, string $body, string $visibility = Item::VISIBILITY_PRIVATE): Item
    {
        return Item::factory()->create(['household_id' => $household->id, 'created_by' => $user->id, 'type' => Item::TYPE_NOTE, 'title' => 'Notizseite', 'visibility' => $visibility, 'content' => ['body' => $body]]);
    }

    public function test_contracts_open_only_after_unlocking(): void
    {
        [$user, $household, $contracts, $contract] = $this->memberWithContracts();
        $books = Collection::factory()->for($household)->create(['name' => 'Bücher']);
        Item::factory()->create(['household_id' => $household->id, 'created_by' => $user->id, 'collection_id' => $books->id, 'type' => Item::TYPE_ENTRY, 'title' => 'Momo']);
        $this->assertTrue($contracts->protected);

        $this->get(route('collections.show', $contracts))->assertRedirect(route('vault.unlock'));
        $this->get(route('items.show', $contract))->assertRedirect(route('vault.unlock'));
        $this->get(route('collections.show', $books))->assertOk()->assertSee('Momo');
        $this->get(route('collections.index'))->assertOk()->assertSee('Verträge')->assertDontSee('Telekomvertrag');

        $page = $this->note($user, $household, ":::embed {type=\"collection\" collection=\"{$contracts->id}\"} :::", Item::VISIBILITY_SHARED);
        $this->get(route('pages.index', $page))->assertOk()->assertDontSee('Telekomvertrag')->assertSee('Entsperren');

        $this->unlock();
        $this->get(route('collections.show', $contracts))->assertOk()->assertSee('Telekomvertrag');
        $this->get(route('items.show', $contract))->assertRedirect();
    }

    public function test_the_livewire_component_and_other_places_do_not_show_closed_contracts(): void
    {
        [$user, $household, $contracts] = $this->memberWithContracts();
        $found = null;
        Route::middleware('web')->get('/_probe', function () use ($user, $household, &$found) {
            $found = [
                Item::query()->forHousehold($household->id)->visibleTo($user)->pluck('title')->all(),
                collect((new EntrySearch($user, $household->id, SearchTerm::parse('Telekomvertrag')))->all(5))->flatten(1)->all(),
            ];
        });
        $this->get('/_probe');
        $this->assertSame([[], []], $found);

        $this->unlock();
        $this->get('/_probe');
        $this->assertSame(['Telekomvertrag'], $found[0]);

        // Outside of a request (reminders, deadlines) nothing is missing.
        $this->assertTrue(Item::query()->visibleTo($user)->where('collection_id', $contracts->id)->exists());

        // The open page stops answering when the time is up.
        preg_match_all('/wire:snapshot="([^"]+)"/', (string) $this->get(route('collections.show', $contracts))->assertOk()->getContent(), $snapshots);
        $snapshot = collect($snapshots[1])->map(fn (string $text): string => html_entity_decode($text))->first(fn (string $text): bool => data_get(json_decode($text, true), 'memo.name') === 'collections.show');
        $call = ['components' => [['snapshot' => $snapshot, 'updates' => [], 'calls' => []]], '_token' => csrf_token()];
        $this->withHeaders(['X-Livewire' => 'true'])->postJson(app('livewire')->getUpdateUri(), $call)->assertOk();
        $this->withSession(['auth.password_confirmed_at' => 0]);
        $this->withHeaders(['X-Livewire' => 'true'])->postJson(app('livewire')->getUpdateUri(), $call)->assertStatus(423);
    }

    public function test_messages_about_contracts_leave_the_app_without_their_text(): void
    {
        [$user, , $contracts, $contract] = $this->memberWithContracts();

        $this->assertTrue(Vault::withholds($user, route('collections.show', ['collection' => $contracts->id, 'entry' => $contract->id])));
        $this->assertTrue(Vault::withholds($user, route('items.show', $contract)));
        $this->assertFalse(Vault::withholds($user, route('collections.index')));
    }

    public function test_the_app_gets_the_entries_only_after_unlocking(): void
    {
        [$user, , $contracts, $contract] = $this->memberWithContracts();
        [$token, $plain] = $this->appToken($user);
        $this->app['auth']->forgetGuards();
        $app = $this->withToken($plain);

        $app->getJson(route('api.v1.collections.index'))->assertOk()->assertJsonMissing(['name' => 'Verträge']);
        $app->getJson(route('api.v1.collections.index', ['locked' => 1]))->assertOk()->assertJsonFragment(['name' => 'Verträge', 'locked' => true, 'item_count' => 0]);
        $app->getJson(route('api.v1.collections.items', $contracts))->assertStatus(423);
        $app->putJson(route('api.v1.items.update', $contract), ['title' => 'Neu'])->assertStatus(423);
        $app->putJson(route('api.v1.collections.update', $contracts), ['protected' => false])->assertStatus(423);

        ApiConfirmation::confirm($token);
        $app->getJson(route('api.v1.collections.items', $contracts))->assertOk()->assertJsonFragment(['title' => 'Telekomvertrag']);
        $app->putJson(route('api.v1.collections.update', $contracts), ['protected' => false])->assertOk()->assertJsonPath('data.protected', false);
    }

    public function test_money_stands_only_in_private_pages_and_only_while_open(): void
    {
        [$user, $household] = $this->memberWithContracts();
        NetWorthItem::create(['user_id' => $user->id, 'name' => 'Goldmünzen', 'value' => 4321, 'kind' => 'asset']);
        $body = ':::embed {type="protected" show="net_worth"} :::';
        $private = $this->note($user, $household, $body);
        $shared = $this->note($user, $household, $body, Item::VISIBILITY_SHARED);

        $this->get(route('pages.index', $private))->assertOk()->assertDontSee('4.321')->assertSee('Entsperren');
        $this->unlock();
        $open = $this->get(route('pages.index', $private))->assertOk()->assertSee('4.321,00 €');
        $this->assertStringContainsString('no-store', (string) $open->headers->get('Cache-Control'));
        $this->get(route('pages.index', $shared))->assertOk()->assertDontSee('4.321')->assertSee('nur in privaten Seiten');

        $private->forceFill(['public_token' => str_repeat('a', 40)])->save();
        $this->get(route('pages.index', $private))->assertOk()->assertDontSee('4.321');
    }

    public function test_the_app_reads_a_protected_block_of_a_private_page(): void
    {
        [$user, $household] = $this->memberWithContracts();
        NetWorthItem::create(['user_id' => $user->id, 'name' => 'Goldmünzen', 'value' => 4321, 'kind' => 'asset']);
        $private = $this->note($user, $household, 'x');
        $shared = $this->note($user, $household, 'x', Item::VISIBILITY_SHARED);
        [$token, $plain] = $this->appToken($user);
        $this->app['auth']->forgetGuards();
        $app = $this->withToken($plain);

        $app->getJson(route('api.v1.finance.page-block', [$private, 'net_worth']))->assertStatus(423);
        $app->getJson(route('api.v1.health.page-block', $private))->assertStatus(423);
        ApiConfirmation::confirm($token);
        $app->getJson(route('api.v1.finance.page-block', [$private, 'net_worth']))->assertOk()->assertJsonPath('data.value', '4.321,00 €');
        $app->getJson(route('api.v1.finance.page-block', [$private, 'geheim']))->assertNotFound();
        $app->getJson(route('api.v1.health.page-block', $private))->assertOk();
        $app->getJson(route('api.v1.finance.page-block', [$shared, 'net_worth']))->assertForbidden();
    }

    /**
     * @return array{ApiToken, string}
     */
    private function appToken(User $user): array
    {
        $plain = ApiToken::issue($user, 'iPhone');
        $token = ApiToken::where('user_id', $user->id)->sole();
        $token->forceFill(['trusted_at' => now()])->save();

        return [$token, $plain];
    }
}
