<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Support\Shopping\ShoppingReminder;
use App\Support\WebPush;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('shopping:remind')]
#[Description('Ask members with a full shopping list nobody has planned when to go (runs hourly via the scheduler)')]
class SendShoppingReminders extends Command
{
    public function handle(WebPush $webPush): int
    {
        $sent = 0;

        User::query()->each(function (User $user) use ($webPush, &$sent): void {
            if (rescue(fn (): bool => ShoppingReminder::remind($user, $webPush), false)) {
                $sent++;
            }
        });

        $this->info("Shopping reminders: {$sent}");

        return self::SUCCESS;
    }
}
