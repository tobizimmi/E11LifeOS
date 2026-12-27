<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Support\Today\WeekReview;
use App\Support\WebPush;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('week:remind')]
#[Description('Invite members to look back on the week and plan the next one (Sunday evening)')]
class SendWeekReviewReminders extends Command
{
    public function handle(WebPush $webPush): int
    {
        $sent = 0;

        User::query()->each(function (User $user) use ($webPush, &$sent): void {
            if (rescue(fn (): bool => WeekReview::remind($user, $webPush), false)) {
                $sent++;
            }
        });

        $this->info("Week reviews: {$sent}");

        return self::SUCCESS;
    }
}
