<?php

namespace App\Support\Portfolio;

use App\Models\PortfolioPosition;
use App\Models\PriceAlert;
use App\Models\User;

/**
 * Price alerts at fixed steps above the buying price ({@see PriceAlert::GAIN_STEPS}).
 */
class GainAlerts
{
    /**
     * @return int how many alerts were added; steps that have one are left alone
     */
    public static function create(User $user, PortfolioPosition $position): int
    {
        if ($position->avg_buy_price <= 0) {
            return 0;
        }

        $existing = PriceAlert::where('user_id', $user->id)->where('symbol', $position->symbol)->whereNotNull('gain_percent')->pluck('gain_percent')->all();
        $steps = array_diff(PriceAlert::GAIN_STEPS, $existing);

        foreach ($steps as $percent) {
            PriceAlert::create([
                'user_id' => $user->id,
                'symbol' => $position->symbol,
                'name' => $position->name ?: $position->symbol,
                'condition' => 'above',
                'target_price' => round($position->avg_buy_price * (1 + $percent / 100), 2),
                'gain_percent' => $percent,
                'currency' => $position->currency ?: 'EUR',
                'active' => true,
            ]);
        }

        return count($steps);
    }
}
