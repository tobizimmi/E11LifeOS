<?php

namespace App\Console\Commands;

use App\Support\SmartHome\DeviceHealth;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('smart-home:devices')]
#[Description('Look for devices that no longer answer and batteries that are nearly empty (every hour)')]
class CheckSmartHomeDevices extends Command
{
    public function handle(DeviceHealth $health): int
    {
        $health->check();

        return self::SUCCESS;
    }
}
