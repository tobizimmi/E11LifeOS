<?php

namespace App\Console\Commands;

use App\Models\RealEstate;
use App\Models\RealEstateTimeEntry;
use App\Models\User;
use App\Support\WebPush;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('real-estate:time-reminders')]
#[Description('Tell the owner about helpers who forgot to clock out (daily) and hours waiting to be checked (on Mondays)')]
class SendHelperTimeReminders extends Command
{
    public function handle(WebPush $webPush): int
    {
        $sent = 0;
        $open = RealEstateTimeEntry::where('status', RealEstateTimeEntry::PENDING)->with('helper')->get();

        foreach (RealEstate::whereKey($open->pluck('real_estate_id')->unique()->all())->get() as $realEstate) {
            $owner = User::find($realEstate->created_by);

            // Someone who has left the household no longer sees the property.
            if (! $owner || $owner->currentHousehold()?->id !== $realEstate->household_id) {
                continue;
            }

            $entries = $open->where('real_estate_id', $realEstate->id);
            $forgotten = $entries->filter(fn (RealEstateTimeEntry $entry) => $entry->isRunning() && $entry->isLong());
            $waiting = $entries->reject(fn (RealEstateTimeEntry $entry) => $entry->isRunning())->count();
            $lines = array_filter([
                $forgotten->isNotEmpty() ? __('Forgot to clock out: :names', ['names' => $forgotten->map(fn (RealEstateTimeEntry $entry) => $entry->helper?->name)->filter()->unique()->implode(', ')]) : null,
                $waiting > 0 && today()->isMonday() ? trans_choice(':count entry is waiting for you.|:count entries are waiting for you.', $waiting) : null,
            ]);

            if ($lines === []) {
                continue;
            }

            $webPush->send($owner, __('Helper hours: :property', ['property' => $realEstate->name]), implode("\n", $lines), route('real-estate.show', ['realEstate' => $realEstate->id, 'tab' => 'time']));
            $sent++;
        }

        $this->info("Helper time reminders: {$sent}");

        return self::SUCCESS;
    }
}
