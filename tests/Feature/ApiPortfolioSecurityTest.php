<?php

namespace Tests\Feature;

use App\Models\InvestmentThesis;
use App\Models\Item;
use App\Models\NewsArticle;
use App\Models\Portfolio;
use App\Models\PortfolioPosition;
use App\Models\Security;
use App\Models\SecurityNote;
use App\Models\SecurityPrice;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\Concerns\CreatesHouseholdMembers;
use Tests\TestCase;

/**
 * The page of one security in the app: figures, points system, thesis and notes.
 */
class ApiPortfolioSecurityTest extends TestCase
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

    public function test_a_security_with_position_thesis_notes_and_own_points(): void
    {
        [$user, $household] = $this->memberWithHousehold();
        $household->setAddon('portfolio', true);
        $partner = $this->addMemberTo($household);
        Http::fake(['*' => Http::response([], 500)]);
        Security::create(['symbol' => 'SAP.DE', 'name' => 'SAP', 'last_price' => 100, 'previous_close' => 80, 'currency' => 'EUR', 'asset_type' => 'stock', 'quoted_at' => now(), 'fundamentals' => ['pe_ratio' => 11, 'dividend_yield' => 0.05]]);

        foreach (range(0, 30) as $day) {
            SecurityPrice::create(['symbol' => 'SAP.DE', 'date' => now()->subDays($day)->toDateString(), 'close' => 100 - $day]);
        }

        $portfolio = Portfolio::create(['user_id' => $user->id, 'name' => 'Depot']);
        PortfolioPosition::create(['portfolio_id' => $portfolio->id, 'symbol' => 'SAP.DE', 'name' => 'SAP', 'quantity' => 2, 'avg_buy_price' => 80, 'currency' => 'EUR', 'asset_type' => 'stock']);
        NewsArticle::create(['symbol' => 'SAP.DE', 'title' => 'SAP investiert in neue KI', 'url' => 'https://n.example/1', 'url_hash' => sha1('1'), 'source' => 'Example', 'published_at' => now()]);
        $headers = $this->headersFor($user);
        $url = '/api/v1/securities/SAP.DE';

        $this->getJson($url.'?range=3m', $headers)->assertOk()
            ->assertJsonPath('data.name', 'SAP')->assertJsonPath('data.positions.0.gain', 40)->assertJsonPath('data.figures.pe_ratio', 11)
            ->assertJsonPath('data.plans.0.title', 'SAP investiert in neue KI')->assertJsonPath('data.thesis', null)
            ->assertJsonStructure(['data' => ['chart' => [['date', 'value', 'average']], 'score' => ['rows', 'percent', 'verdict_label'], 'checks_score' => ['green', 'rated']]]);
        $this->getJson($url.'?range=9y', $headers)->assertUnprocessable();

        $this->putJson($url.'/thesis', ['thesis' => 'Starke Kundenbindung', 'stock_type' => 'stalwart', 'buy_below' => 110, 'review_on' => now()->subDay()->toDateString()], $headers)->assertOk();
        $this->putJson($url.'/thesis', ['stock_type' => 'quatsch'], $headers)->assertUnprocessable();
        $this->postJson($url.'/notes', ['body' => 'Marge im Blick behalten'], $headers)->assertCreated();
        $this->putJson($url.'/rating', ['factor' => 'reputation', 'points' => 3], $headers)->assertOk();
        $this->putJson($url.'/rating', ['factor' => 'reputation', 'points' => 4], $headers)->assertUnprocessable();
        $data = $this->getJson($url, $headers)->assertOk()
            ->assertJsonPath('data.thesis.due', true)->assertJsonPath('data.thesis.below_limit', true)->assertJsonPath('data.notes.0.body', 'Marge im Blick behalten')->json('data');
        $row = fn (array $data): array => collect($data['score']['rows'])->firstWhere('key', 'reputation');
        $this->assertSame(3, $row($data)['points']);
        $this->putJson($url.'/rating', ['factor' => 'reputation', 'points' => null], $headers)->assertOk();
        $this->assertNull($row($this->getJson($url, $headers)->json('data'))['points']);

        $this->postJson($url.'/task', [], $headers)->assertCreated();
        $this->assertSame(Item::VISIBILITY_PRIVATE, Item::where('type', Item::TYPE_TODO)->sole()->visibility);
        $this->putJson('/api/v1/securities/UNBEKANNT/thesis', ['thesis' => 'x'], $headers)->assertNotFound();

        // Thesis, notes and positions are personal, also within the household.
        $note = SecurityNote::sole();
        $theirs = $this->headersFor($partner);
        $this->getJson($url, $theirs)->assertOk()->assertJsonPath('data.thesis', null)->assertJsonPath('data.notes', [])->assertJsonPath('data.positions', []);
        $this->deleteJson("/api/v1/securities/notes/{$note->id}", [], $theirs)->assertNotFound();
        $this->deleteJson($url.'/thesis', [], $theirs)->assertNotFound();

        $headers = $this->headersFor($user);
        $this->deleteJson("/api/v1/securities/notes/{$note->id}", [], $headers)->assertOk();
        $this->deleteJson($url.'/thesis', [], $headers)->assertOk();
        $this->assertSame([0, 0], [SecurityNote::count(), InvestmentThesis::count()]);
    }
}
