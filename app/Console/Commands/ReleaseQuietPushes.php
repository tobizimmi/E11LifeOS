<?php

namespace App\Console\Commands;

use App\Support\ApnsClient;
use App\Support\WebPush;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('push:release-quiet')]
#[Description('Delivers the waiting pushes as a bundle: at the fixed times of a member or once the quiet hours are over')]
class ReleaseQuietPushes extends Command
{
    public function handle(WebPush $webPush): int
    {
        if (! WebPush::isConfigured() && ! ApnsClient::isConfigured()) {
            return self::SUCCESS;
        }

        $this->info('Released: '.$webPush->releaseQuiet());

        return self::SUCCESS;
    }
}
