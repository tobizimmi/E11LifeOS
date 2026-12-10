<?php

namespace App\Console\Commands;

use App\Models\OdysseyPlan;
use App\Models\OdysseySnapshot;
use App\Models\User;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('odyssey:snapshot')]
#[Description('Keep a yearly snapshot of each member\'s Odyssey plans, so they can look back later (runs daily; only writes when the last snapshot is over a year old)')]
class SnapshotOdysseyPlans extends Command
{
    public function handle(): int
    {
        $userIds = OdysseyPlan::query()->distinct()->pluck('user_id')->filter()->all();
        $taken = 0;

        foreach (User::whereKey($userIds)->get() as $user) {
            $latest = OdysseySnapshot::where('user_id', $user->id)->orderByDesc('captured_on')->orderByDesc('id')->first();

            if ($latest !== null && $latest->captured_on->gt(now()->subYear())) {
                continue;
            }

            $plans = OdysseyPlan::where('user_id', $user->id)->get();

            if ($plans->every(fn (OdysseyPlan $plan) => ! $plan->isStarted())) {
                continue;
            }

            OdysseySnapshot::create([
                'user_id' => $user->id,
                'household_id' => $user->currentHousehold()?->id,
                'captured_on' => now()->toDateString(),
                'reason' => OdysseySnapshot::REASON_AUTO,
                'payload' => $plans->map(fn (OdysseyPlan $plan) => $plan->toSnapshotArray())->values()->all(),
            ]);

            $taken++;
        }

        $this->info("Odyssey snapshots taken: {$taken}");

        return self::SUCCESS;
    }
}
