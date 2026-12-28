<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Support\Life\SuccessJournal;
use App\Support\WebPush;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('successes:remind')]
#[Description('Push a reminder for the success journal at the time the member chose, while something is missing')]
class SendSuccessReminders extends Command
{
    public function handle(WebPush $webPush): int
    {
        $sent = 0;
        $time = now()->format('H:i');

        User::query()->each(function (User $user) use ($webPush, $time, &$sent): void {
            rescue(function () use ($user, $webPush, $time, &$sent): void {
                if (! SuccessJournal::isDue($user, $time)) {
                    return;
                }

                // What was written stays out of the message.
                $webPush->send($user, '🏆 '.__('Your success journal'), SuccessJournal::status($user)['line'], route('journal.index').'#erfolge', urgent: true);
                $sent++;
            }, report: true);
        });

        $this->info("Success journal reminders: {$sent}");

        return self::SUCCESS;
    }
}
