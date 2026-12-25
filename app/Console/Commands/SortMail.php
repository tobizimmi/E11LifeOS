<?php

namespace App\Console\Commands;

use App\Support\Mail\MailSnooze;
use App\Support\Mail\MailSorter;
use App\Support\Mail\MailWaits;
use App\Support\WebPush;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('mail:sort')]
#[Description('Sorts mails that have no group yet and brings back snoozed mails and checks who has not answered')]
class SortMail extends Command
{
    public function handle(MailSorter $sorter, WebPush $push): int
    {
        // What the member waits for comes first; sorting old mails can take a while.
        $back = MailSnooze::wake($push);
        $waits = MailWaits::check($push);
        $this->info("{$sorter->sortPending()} sorted, {$back} back from snooze, {$waits['answered']} answered, {$waits['reminded']} reminded.");

        return self::SUCCESS;
    }
}
