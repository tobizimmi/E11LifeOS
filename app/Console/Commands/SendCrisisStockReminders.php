<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Notifications\LifeReminder;
use App\Support\Navigation;
use App\Support\Pantry;
use App\Support\WebPush;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('pantry:crisis-reminders')]
#[Description('Once a month: which crisis stock has to be used up within the next half year')]
class SendCrisisStockReminders extends Command
{
    public function handle(WebPush $webPush): int
    {
        $sent = 0;

        User::query()->each(function (User $user) use ($webPush, &$sent) {
            rescue(function () use ($user, $webPush, &$sent) {
                $month = today()->format('Y-m');
                $household = $user->currentHousehold();

                // Runs daily, so a day without the server costs nobody the reminder of the month.
                if (! $household || ($user->notification_prefs['crisis_stock'] ?? null) === $month || ! isset(Navigation::modules($user)['pantry'])) {
                    return;
                }

                $due = Pantry::crisisDue($user, $household->id);

                if ($due->isEmpty()) {
                    return;
                }

                $user->forceFill(['notification_prefs' => ['crisis_stock' => $month] + ($user->notification_prefs ?? [])])->save();
                $url = route('pantry.index', ['stock' => Pantry::RESERVE_CRISIS]);

                if ($user->reminder_emails) {
                    $user->notify(new LifeReminder($due->map(fn (array $entry) => ['date' => $entry['best_before']->toDateString(), 'title' => $entry['name'].' ('.__('Crisis stock').')', 'url' => $url, 'kind' => 'pantry', 'remind_days' => 0])->values()->all()));
                }

                $lines = $due->take(5)->map(fn (array $entry) => ($entry['best_before']->lt(today()) ? '⚠️ ' : '').$entry['best_before']->format('d.m.Y').' '.$entry['name']);
                $webPush->send($user, trans_choice('🛟 Crisis stock: use up :count item|🛟 Crisis stock: use up :count items', $due->count()), $lines->implode("\n").($due->count() > 5 ? "\n".__('and :count more', ['count' => $due->count() - 5]) : ''), $url);
                $sent++;
            }, report: true);
        });

        $this->info("Crisis stock reminders: {$sent}");

        return self::SUCCESS;
    }
}
