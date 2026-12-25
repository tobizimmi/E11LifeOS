<?php

namespace App\Console\Commands;

use App\Support\RealEstate\RentHistory;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('real-estate:apply-rents')]
#[Description('Take over rent changes that start today')]
class ApplyRentChanges extends Command
{
    public function handle(): int
    {
        $this->info('Rents taken over: '.RentHistory::applyDue());

        return self::SUCCESS;
    }
}
