<?php

namespace App\Support\Mail;

use App\Models\MailMessage;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Collection;

/**
 * Everything one can unsubscribe from, grouped by sender. The caller passes only account ids that
 * belong to the member.
 */
class MailNewsletters
{
    /**
     * The busiest senders of the last six months first.
     *
     * @param  list<int>  $accountIds
     * @return Collection<int, array{hash: string, sender: string, count: int, unread: int, inbox: int, url: ?string, last: ?string}>
     */
    public static function senders(array $accountIds): Collection
    {
        $senders = MailMessage::query()->whereIn('mail_account_id', $accountIds)->whereNotNull('unsubscribe')->whereNotNull('sender_hash')
            ->where('date', '>=', now()->subDays(180))->toBase()
            ->selectRaw("sender_hash, count(*) as mails, sum(case when is_read then 0 else 1 end) as unread, sum(case when folder = 'INBOX' then 1 else 0 end) as in_inbox, max(id) as latest_id")
            ->groupBy('sender_hash')->orderByDesc('mails')->limit(60)->get();
        $latest = MailMessage::query()->whereKey($senders->pluck('latest_id'))->get(['id', 'from_address', 'from_name', 'unsubscribe', 'date'])->keyBy('id');

        return $senders->map(function (object $row) use ($latest): array {
            $message = $latest->get($row->latest_id);

            return ['hash' => (string) $row->sender_hash, 'sender' => $message?->fromLabel() ?? '', 'count' => (int) $row->mails, 'unread' => (int) $row->unread, 'inbox' => (int) $row->in_inbox, 'url' => $message?->unsubscribeUrl(), 'last' => $message?->date?->isoFormat('D. MMM')];
        });
    }

    /**
     * What is still in the inbox from a sender; starred mails stay.
     *
     * @return EloquentCollection<int, MailMessage>
     */
    public static function inInbox(int $accountId, string $hash): EloquentCollection
    {
        return MailMessage::query()->where('mail_account_id', $accountId)->where('folder', 'INBOX')->where('sender_hash', $hash)->where('is_flagged', false)->withoutBody()->limit(200)->get();
    }
}
