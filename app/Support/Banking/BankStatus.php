<?php

namespace App\Support\Banking;

use App\Models\BankConnection;
use App\Models\BankLink;
use App\Models\User;
use Illuminate\Support\Carbon;

/**
 * How each bank connection is doing: when it was fetched last, whether it needs something from the
 * member, and – where the bank grants access for 90 days only – when that runs out.
 *
 * @phpstan-type Row array{key: string, name: string, state: string, text: string, synced_at: ?Carbon, days_left: ?int, url: string, action: ?string}
 */
class BankStatus
{
    public const OK = 'ok';

    /** The access runs out within the next days. */
    public const SOON = 'soon';

    /** Nothing arrives any more until the member does something. */
    public const ACTION = 'action';

    public const ERROR = 'error';

    /** So many days ahead the member is reminded to renew the access. */
    public const REMIND_DAYS = 7;

    /** An automatic connection that has been silent for longer is worth a look. */
    private const SILENT_DAYS = 3;

    /**
     * All connections, the ones that need something first.
     *
     * @return list<Row>
     */
    public static function for(User $user): array
    {
        $rows = [
            ...BankLink::where('user_id', $user->id)->where('status', '!=', BankLink::STATUS_CREATED)->orderBy('institution_name')->get()->map(self::link(...))->all(),
            ...BankConnection::where('user_id', $user->id)->orderBy('bank_name')->get()->map(self::connection(...))->all(),
        ];
        $order = [self::ACTION => 0, self::ERROR => 1, self::SOON => 2, self::OK => 3];
        usort($rows, fn (array $a, array $b): int => $order[$a['state']] <=> $order[$b['state']]);

        return $rows;
    }

    /**
     * Whole days until the access runs out; 0 on the last day, null when unknown or over.
     */
    public static function daysLeft(BankLink $link): ?int
    {
        return $link->consent_expires_at?->isFuture() ? (int) today()->diffInDays($link->consent_expires_at->copy()->startOfDay()) : null;
    }

    /**
     * @return Row
     */
    private static function link(BankLink $link): array
    {
        $days = self::daysLeft($link);
        $renew = route('portfolio.banking.link.connect', ['provider' => $link->provider, 'institution' => $link->institution_id]);
        $row = ['key' => 'bank:'.$link->id, 'name' => (string) $link->institution_name, 'synced_at' => $link->last_synced_at, 'days_left' => $days, 'url' => route('portfolio.banking'), 'action' => null];

        return match (true) {
            $link->isExpired() => ['state' => self::ACTION, 'text' => __('Access has run out. Please connect again.'), 'url' => $renew, 'action' => __('Connect again')] + $row,
            $link->status === BankLink::STATUS_ERROR => ['state' => self::ACTION, 'text' => $link->sync_message ?: __('The bank did not confirm the connection.'), 'url' => $renew, 'action' => __('Connect again')] + $row,
            $days !== null && $days <= self::REMIND_DAYS => ['state' => self::SOON, 'text' => self::runsOut($days), 'url' => $renew, 'action' => __('Renew now')] + $row,
            $link->sync_status === 'error' => ['state' => self::ERROR, 'text' => (string) $link->sync_message, 'action' => __('Have a look')] + $row,
            self::isSilent($link->auto_sync, $link->last_synced_at) => ['state' => self::ERROR, 'text' => __('Nothing fetched for days.'), 'action' => __('Have a look')] + $row,
            default => ['state' => self::OK, 'text' => $days !== null ? __('Access until :date', ['date' => $link->consent_expires_at?->format('d.m.Y')]) : __('Works')] + $row,
        };
    }

    /**
     * @return Row
     */
    private static function connection(BankConnection $connection): array
    {
        $row = ['key' => 'banktan:'.$connection->id, 'name' => (string) $connection->bank_name, 'synced_at' => $connection->last_synced_at, 'days_left' => null, 'url' => route('portfolio.banking'), 'action' => null];

        return match (true) {
            $connection->sync_status === 'tan_required' => ['state' => self::ACTION, 'text' => __('The bank asks for a TAN.'), 'action' => __('Confirm')] + $row,
            $connection->sync_status === 'error' => ['state' => self::ERROR, 'text' => (string) $connection->sync_message, 'action' => __('Have a look')] + $row,
            self::isSilent($connection->auto_sync, $connection->last_synced_at) => ['state' => self::ERROR, 'text' => __('Nothing fetched for days.'), 'action' => __('Have a look')] + $row,
            default => ['state' => self::OK, 'text' => __('Works')] + $row,
        };
    }

    public static function runsOut(int $days): string
    {
        return $days === 0 ? __('Access runs out today.') : trans_choice('Access runs out in :count day.|Access runs out in :count days.', $days);
    }

    private static function isSilent(bool $automatic, ?Carbon $last): bool
    {
        return $automatic && $last !== null && $last->lt(now()->subDays(self::SILENT_DAYS));
    }
}
