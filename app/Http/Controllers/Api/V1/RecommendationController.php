<?php

namespace App\Http\Controllers\Api\V1;

use App\Models\Portfolio;
use App\Models\PortfolioPosition;
use App\Models\PortfolioRecommendation;
use App\Models\PortfolioSetting;
use App\Models\WatchlistItem;
use App\Support\Portfolio\RecommendationEngine;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class RecommendationController extends ApiController
{
    public function index(Request $request): JsonResponse
    {
        $limit = min(200, max(1, (int) $request->query('limit', 50)));
        $query = PortfolioRecommendation::where('user_id', $this->user()->id);
        $settings = PortfolioSetting::for($this->user());
        $watched = WatchlistItem::where('user_id', $this->user()->id)->pluck('symbol')->all();
        $held = PortfolioPosition::whereIn('portfolio_id', Portfolio::where('user_id', $this->user()->id)->select('id'))->pluck('symbol')->all();

        return $this->ok([
            'recommendations' => (clone $query)->orderByDesc('score')->limit($limit)->get()->map(fn (PortfolioRecommendation $recommendation) => [
                'symbol' => $recommendation->symbol,
                'name' => $recommendation->name,
                'price' => $recommendation->price,
                'currency' => $recommendation->currency,
                'drop_pct' => $recommendation->drop_percent,
                'rsi' => $recommendation->rsi,
                'stability_score' => $recommendation->stability,
                'score' => $recommendation->score,
                'rating' => $recommendation->rating,
                'reasons' => $recommendation->reasons ?? [],
                'sector' => $recommendation->data['sector'] ?? null,
                'computed_at' => $recommendation->computed_at?->toIso8601String(),
                'watched' => in_array($recommendation->symbol, $watched, true),
                'held' => in_array($recommendation->symbol, $held, true),
            ]),
            'meta' => [
                'total_found' => $query->count(),
                'from_cache' => true,
                'cache_empty' => ! $query->exists(),
                'strategy' => $settings->strategy ?? 'moderate',
                'drop_threshold' => $settings->drop_threshold ?? 10,
            ],
        ]);
    }

    /**
     * Works the candidates out again with the prices known now.
     */
    public function refresh(): JsonResponse
    {
        return $this->ok(['count' => RecommendationEngine::refreshFor($this->user())]);
    }

    /**
     * How the drop strategy would have gone in the last two years.
     */
    public function backtest(Request $request): JsonResponse
    {
        $data = $request->validate(['threshold' => ['required', 'numeric', 'min:1', 'max:80'], 'drop_days' => ['required', 'integer', 'min:10', 'max:250'], 'hold_days' => ['required', 'integer', 'min:5', 'max:250']]);

        return $this->ok(RecommendationEngine::backtestFor($this->user(), (float) $data['threshold'], (int) $data['drop_days'], (int) $data['hold_days']));
    }
}
