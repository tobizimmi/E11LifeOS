<?php

namespace App\Console\Commands;

use App\Support\Finance\Insurances;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('insurances:roll-dates')]
#[Description('Move passed renewal dates of insurances on by a year and tick off cancelled ones that have ended')]
class RollInsuranceDates extends Command
{
    public function handle(): int
    {
        $this->info('Insurances updated: '.Insurances::rollForward());

        return self::SUCCESS;
    }
}
