<?php

namespace App\Http\Controllers\Api\V1;

use App\Models\InvestmentThesis;
use App\Models\NewsArticle;
use App\Models\Portfolio;
use App\Models\PortfolioPosition;
use App\Models\PortfolioRecommendation;
use App\Models\PortfolioSetting;
use App\Models\PortfolioTransaction;
use App\Models\Security;
use App\Models\SecurityNote;
use App\Models\StockRating;
use App\Models\WatchlistItem;
use App\Support\Portfolio\KeyFigureCheck;
use App\Support\Portfolio\MarketData;
use App\Support\Portfolio\PortfolioLink;
use App\Support\Portfolio\StockInsights;
use App\Support\Portfolio\StockScore;
use App\Support\Portfolio\TechnicalAnalysis;
use App\Support\Portfolio\Valuation;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Validation\Rule;

/**
 * One security for the app, as on the web page: price, own position, key figures, points system,
 * investment thesis, notes and news.
 */
class PortfolioSecurityController extends ApiController
{
    private const CHART_POINTS = 260;

    public function show(Request $request, string $symbol, MarketData $market, Valuation $valuation): JsonResponse
    {
        $range = $request->validate(['range' => ['nullable', 'in:1m,3m,1y,5y,max']])['range'] ?? '1y';
        $user = $this->user();
        $symbol = $this->symbol($symbol);
        $security = $market->quote($symbol) ?? abort(404);
        $portfolios = Portfolio::where('user_id', $user->id)->pluck('name', 'id');
        $portfolioIds = $portfolios->keys();
        $rows = $valuation->rows(PortfolioPosition::whereIn('portfolio_id', $portfolioIds)->where('symbol', $symbol)->with('portfolio')->get());
        $figures = $security->fundamentals ?? [];
        $thesis = $this->findThesis($symbol);
        $news = NewsArticle::where('symbol', $symbol)->orderByDesc('published_at')->limit(40)->get();
        $recommendation = PortfolioRecommendation::where('user_id', $user->id)->where('symbol', $symbol)->first();
        [$chart, $technical] = $this->chart($market, $symbol, $range);
        $checks = KeyFigureCheck::assess($figures);
        $isShare = ! str_starts_with($symbol, '^') && ! str_contains($symbol, '=');

        return $this->ok([
            'symbol' => $symbol,
            'name' => $security->name,
            'type' => $security->asset_type,
            'type_label' => __(ucfirst((string) $security->asset_type)),
            'isin' => $security->isin,
            'wkn' => $security->wkn,
            'exchange' => $security->exchange,
            'currency' => $security->currency,
            'price' => $this->number($security->last_price),
            'price_eur' => $security->last_price ? $market->toEuro($security->last_price, $security->currency) : null,
            'change_percent' => $security->changePercent(),
            'previous_close' => $this->number($security->previous_close),
            'high_52w' => $this->number($security->week_52_high),
            'low_52w' => $this->number($security->week_52_low),
            'sector' => $security->sector,
            'country' => $security->country,
            'watched' => WatchlistItem::where('user_id', $user->id)->where('symbol', $symbol)->exists(),
            'range' => $range,
            'chart' => $chart,
            'positions' => array_map(fn (array $row): array => [
                'id' => $row['position']->id,
                'portfolio_id' => $row['position']->portfolio_id,
                'portfolio' => $portfolios[$row['position']->portfolio_id],
                'quantity' => (float) $row['position']->quantity,
                'avg_buy_price' => (float) $row['position']->avg_buy_price,
                'value' => (float) $row['value'],
                'gain' => (float) $row['gain'],
                'gain_percent' => $row['gain_percent'],
            ], $rows),
            'recommendation' => $recommendation ? ['score' => round((float) $recommendation->score), 'reasons' => $recommendation->reasons ?? []] : null,
            'figures' => $isShare && $figures !== [] ? $this->figures($security, $figures) : null,
            'loadable' => $isShare,
            'checks' => $isShare ? $checks : [],
            'checks_score' => $isShare && $checks !== [] ? KeyFigureCheck::score($checks) : null,
            'consensus' => StockInsights::consensus($figures, $this->number($security->last_price)),
            'insider' => StockInsights::insiderBarometer($figures),
            'financials' => StockInsights::financials($figures),
            'plans' => $this->articles(StockInsights::plans($news)->take(5)),
            'report_url' => $isShare && $security->asset_type !== 'etf' ? StockInsights::reportUrl($security) : null,
            'technical' => $technical ? ['trend' => $technical['trend'], 'signals' => $technical['signals']] : null,
            'score' => $isShare && $security->asset_type === 'stock' ? $this->score($security, $technical) : null,
            'thesis' => $thesis ? $this->thesisData($thesis, $this->number($security->last_price)) : null,
            'stock_types' => collect(InvestmentThesis::stockTypes())->map(fn (string $label, string $key): array => ['key' => $key, 'label' => $label])->values()->all(),
            'notes' => SecurityNote::where('user_id', $user->id)->where('symbol', $symbol)->latest()->get()->map(fn (SecurityNote $note): array => ['id' => $note->id, 'body' => $note->body, 'created_at' => $this->moment($note->created_at)])->all(),
            'transactions' => PortfolioTransaction::whereIn('portfolio_id', $portfolioIds)->where('symbol', $symbol)->orderByDesc('executed_on')->limit(50)->get()->map(fn (PortfolioTransaction $transaction): array => [
                'id' => $transaction->id,
                'type' => $transaction->type,
                'date' => Carbon::parse($transaction->executed_on)->toDateString(),
                'portfolio' => $portfolios[$transaction->portfolio_id],
                'quantity' => (float) $transaction->quantity,
                'price' => (float) $transaction->price,
                'currency' => $transaction->currency,
            ])->all(),
            'news' => $this->articles($news->take(8)),
        ]);
    }

    /**
     * "Why I own this" with buy and sell rules; empty fields are cleared.
     */
    public function saveThesis(Request $request, string $symbol): JsonResponse
    {
        $data = $request->validate([
            'stock_type' => ['nullable', Rule::in(array_keys(InvestmentThesis::stockTypes()))],
            'thesis' => ['nullable', 'string', 'max:3000'],
            'moat' => ['nullable', 'string', 'max:2000'],
            'risks' => ['nullable', 'string', 'max:2000'],
            'sell_if' => ['nullable', 'string', 'max:2000'],
            'buy_below' => ['nullable', 'numeric', 'min:0'],
            'review_on' => ['nullable', 'date'],
        ]);
        $text = fn (string $key): ?string => trim((string) ($data[$key] ?? '')) ?: null;

        InvestmentThesis::updateOrCreate(['user_id' => $this->user()->id, 'symbol' => $this->known($symbol)->symbol], $this->onlySent($request, [
            'stock_type' => $data['stock_type'] ?? null,
            'thesis' => $text('thesis'),
            'moat' => $text('moat'),
            'risks' => $text('risks'),
            'sell_if' => $text('sell_if'),
            'buy_below' => isset($data['buy_below']) ? (float) $data['buy_below'] : null,
            'review_on' => $data['review_on'] ?? null,
        ]));

        return $this->ok();
    }

    public function destroyThesis(string $symbol): JsonResponse
    {
        return $this->deleted($this->findThesis($this->symbol($symbol)) ?? abort(404));
    }

    public function addNote(Request $request, string $symbol): JsonResponse
    {
        $data = $request->validate(['body' => ['required', 'string', 'max:3000']]);
        $note = SecurityNote::create(['user_id' => $this->user()->id, 'symbol' => $this->known($symbol)->symbol, 'body' => trim($data['body'])]);

        return $this->ok(['id' => $note->id], 201);
    }

    public function destroyNote(int $note): JsonResponse
    {
        return $this->deleted(SecurityNote::where('user_id', $this->user()->id)->findOrFail($note));
    }

    /**
     * Own points (0–3) for a factor of the points system; null goes back to the automatic ones.
     */
    public function rate(Request $request, string $symbol): JsonResponse
    {
        $data = $request->validate([
            'factor' => ['required', Rule::in(array_keys(StockScore::factors()))],
            'points' => ['present', 'nullable', 'integer', 'between:0,3'],
        ]);
        $rating = StockRating::firstOrNew(['user_id' => $this->user()->id, 'symbol' => $this->known($symbol)->symbol]);
        $points = $rating->points ?? [];

        if ($data['points'] === null) {
            unset($points[$data['factor']]);
        } else {
            $points[$data['factor']] = (int) $data['points'];
        }

        $rating->fill(['points' => $points])->save();

        return $this->ok();
    }

    /**
     * Loads the key figures again; `loaded` is false when there are none for this security.
     */
    public function refresh(string $symbol, MarketData $market): JsonResponse
    {
        return $this->ok(['loaded' => (bool) $market->fundamentals($this->known($symbol), refresh: true)]);
    }

    /**
     * A private task about the security.
     */
    public function createTask(Request $request, string $symbol): JsonResponse
    {
        $data = $request->validate(['title' => ['nullable', 'string', 'max:200']]);
        $household = $this->user()->currentHousehold() ?? abort(404, __('You are not a member of a household yet.'));
        $task = PortfolioLink::createTask($this->user(), $household->id, $this->known($symbol)->symbol, trim((string) ($data['title'] ?? ''))) ?? abort(422, __('The task could not be created.'));

        return $this->ok(['id' => $task->id, 'title' => $task->title], 201);
    }

    /**
     * Closing prices of the range with the 200-day line, thinned out for the phone, and the chart
     * analysis (always over at least the last 14 months).
     *
     * @return array{0: list<array{date: string, value: float, average: ?float}>, 1: ?array<string, mixed>}
     */
    private function chart(MarketData $market, string $symbol, string $range): array
    {
        $from = match ($range) {
            '1m' => now()->subMonth(),
            '3m' => now()->subMonths(3),
            '5y' => now()->subYears(5),
            'max' => now()->subYears(30),
            default => now()->subYear(),
        };
        $prices = $market->history($symbol, $from->lt(now()->subMonths(14)) ? $from : now()->subMonths(14))->values();
        $closes = $prices->map(fn ($price): float => (float) $price->close)->all();
        $average = TechnicalAnalysis::smaSeries($closes, 200);
        $points = $prices->map(fn ($price, int $index): array => ['date' => Carbon::parse($price->date)->toDateString(), 'value' => (float) $price->close, 'average' => $average[$index] ?? null])
            ->filter(fn (array $point): bool => $point['date'] >= $from->toDateString())->values();
        $step = max(1, (int) ceil($points->count() / self::CHART_POINTS));
        $last = $points->count() - 1;

        return [$points->filter(fn (array $point, int $index): bool => $index % $step === 0 || $index === $last)->values()->all(), TechnicalAnalysis::analyse($closes)];
    }

    /**
     * @param  ?array<string, mixed>  $technical
     * @return array<string, mixed>
     */
    private function score(Security $security, ?array $technical): array
    {
        $user = $this->user();
        $ratings = StockRating::where('user_id', $user->id)->where('symbol', $security->symbol)->first()->points ?? [];
        $score = StockScore::rate($security->fundamentals ?? [], $technical, StockScore::context($security, StockScore::sectorShares($user), $ratings, PortfolioSetting::for($user)->score_weights));

        return $score + ['verdict_label' => StockScore::verdicts()[$score['verdict']]['label'], 'weight_labels' => StockScore::weightLabels()];
    }

    /**
     * @param  array<string, mixed>  $figures
     * @return array<string, mixed>
     */
    private function figures(Security $security, array $figures): array
    {
        $keys = ['pe_ratio', 'forward_pe', 'dividend_yield', 'debt_to_equity', 'revenue_growth', 'operating_margins', 'ebit', 'ebitda', 'price_to_cashflow', 'ev_to_ebitda', 'free_cashflow_yield', 'analyst_target', 'next_earnings', 'industry', 'description'];

        return ['market_cap' => $this->number($security->market_cap)] + array_map(fn (string $key): mixed => $figures[$key] ?? null, array_combine($keys, $keys));
    }

    /**
     * @return array<string, mixed>
     */
    private function thesisData(InvestmentThesis $thesis, ?float $price): array
    {
        return [
            'stock_type' => $thesis->stock_type,
            'thesis' => $thesis->thesis,
            'moat' => $thesis->moat,
            'risks' => $thesis->risks,
            'sell_if' => $thesis->sell_if,
            'buy_below' => $thesis->buy_below,
            'review_on' => $thesis->review_on?->toDateString(),
            'due' => $thesis->isDueForReview(),
            'below_limit' => $thesis->buy_below && $price && $price <= $thesis->buy_below,
        ];
    }

    /**
     * @param  Collection<int, NewsArticle>  $articles
     * @return list<array<string, mixed>>
     */
    private function articles(Collection $articles): array
    {
        return $articles->map(fn (NewsArticle $article): array => ['id' => $article->id, 'title' => $article->title, 'url' => $article->url, 'source' => $article->source, 'published_at' => $this->moment($article->published_at)])->values()->all();
    }

    private function number(mixed $value): ?float
    {
        return $value !== null ? (float) $value : null;
    }

    private function symbol(string $symbol): string
    {
        return strtoupper($symbol);
    }

    private function known(string $symbol): Security
    {
        return Security::where('symbol', $this->symbol($symbol))->firstOrFail();
    }

    private function findThesis(string $symbol): ?InvestmentThesis
    {
        return InvestmentThesis::where('user_id', $this->user()->id)->where('symbol', $symbol)->first();
    }
}
