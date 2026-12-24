<?php

namespace App\Console\Commands;

use App\Enums\NotificationCategory;
use App\Models\MailAccount;
use App\Models\MailMove;
use App\Models\User;
use App\Support\Mail\MailTidy;
use App\Support\WebPush;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Throwable;

#[Signature('mail:tidy {--report : Tell members what was archived in the last week}')]
#[Description('Archives newsletters, receipts and notices whose time in the inbox is over (only where the member switched it on)')]
class TidyMail extends Command
{
    public function handle(MailTidy $tidy, WebPush $push): int
    {
        if ($this->option('report')) {
            $this->report($push);

            return self::SUCCESS;
        }

        foreach (MailAccount::query()->where('active', true)->where('tidy_mode', MailTidy::AUTO)->get() as $account) {
            try {
                $this->info("Account #{$account->id}: ".$tidy->tidy($account).' archived.');
            } catch (Throwable $exception) {
                report($exception);
                $this->warn("Account #{$account->id}: ".$exception->getMessage());
            }
        }

        MailMove::query()->where('created_at', '<', now()->subDays(MailMove::KEEP_DAYS))->delete();

        return self::SUCCESS;
    }

    private function report(WebPush $push): void
    {
        $counts = MailMove::query()->where('automatic', true)->whereNull('undone_at')->where('created_at', '>=', now()->subWeek())
            ->selectRaw('mail_account_id, count(*) as moved')->groupBy('mail_account_id')->toBase()->pluck('moved', 'mail_account_id');

        MailAccount::query()->whereKey($counts->keys())->with('user')->get()->groupBy('user_id')->each(function ($accounts) use ($counts, $push): void {
            $user = $accounts->first()?->user;
            $moved = (int) $accounts->sum(fn (MailAccount $account): int => (int) $counts[$account->id]);

            if ($user instanceof User && $moved > 0) {
                $push->send($user, '🗄 '.trans_choice(':count mail archived this week|:count mails archived this week', $moved), __('Have a look and bring back what you still need.'), route('mail.index', ['tidy' => 'moves']), category: NotificationCategory::General->value);
            }
        });
    }
}
