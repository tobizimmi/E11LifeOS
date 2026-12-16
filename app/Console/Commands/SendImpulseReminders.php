<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Support\Birkenbihl;
use App\Support\WebPush;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('impulses:remind')]
#[Description('Send the daily Birkenbihl learning impulse to members who opted in')]
class SendImpulseReminders extends Command
{
    public function handle(WebPush $webPush): int
    {
        $impulse = Birkenbihl::impulseFor(now());
        $sent = 0;

        User::query()->each(function (User $user) use ($webPush, $impulse, &$sent) {
            if (! $user->wantsImpulseReminder()) {
                return;
            }

            $webPush->send(
                $user,
                '💡 '.$impulse['icon'].' '.$impulse['title'],
                $impulse['tip'],
                route('impulses.index'),
            );
            $sent++;
        });

        $this->info("Impulse reminders: {$sent}");

        return self::SUCCESS;
    }
}
