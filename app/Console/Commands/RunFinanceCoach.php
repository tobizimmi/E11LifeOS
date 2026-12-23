<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Support\Finance\FinanceCategories;
use App\Support\Finance\FinanceCoach;
use App\Support\Finance\TaxSuggestions;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Auth;

#[Signature('finance:coach')]
#[Description('Mark tax bookings of known payees and put new warnings of the finance manager into the bell')]
class RunFinanceCoach extends Command
{
    public function handle(): int
    {
        $marked = 0;
        $told = 0;

        User::query()->whereHas('households')->each(function (User $user) use (&$marked, &$told): void {
            // Own categories of the household are looked up by the signed-in member.
            Auth::setUser($user);
            FinanceCategories::flush();

            rescue(function () use ($user, &$marked, &$told): void {
                $marked += TaxSuggestions::markKnown($user);
                $told += FinanceCoach::notify($user);
            }, report: true);
        });

        Auth::forgetUser();
        FinanceCategories::flush();
        $this->info("Tax bookings marked: {$marked}, hints sent: {$told}");

        return self::SUCCESS;
    }
}
