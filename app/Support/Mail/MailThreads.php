<?php

namespace App\Support\Mail;

use App\Enums\MailCategory;
use App\Enums\MailMark;
use App\Models\MailMessage;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * The mail list of one account or of several at once (shared inbox), used by the web app and the
 * mobile app. The caller passes only account ids that belong to the member.
 */
class MailThreads
{
    /** Newest mails looked at per list. */
    private const MAX = 500;

    /** Pseudo folder: mails of any account that are put aside for later. */
    public const SNOOZED = 'snoozed';

    /** What a list row needs; the (large, encrypted) mail bodies stay in the database. */
    public const COLUMNS = ['id', 'mail_account_id', 'folder', 'uid', 'thread_key', 'from_address', 'from_name', 'subject', 'date', 'is_read', 'is_flagged', 'has_attachments', 'processed_as', 'category', 'category_reason', 'mark', 'task_id', 'snoozed_until', 'woken_at'];

    /**
     * One row per conversation, newest first. A search spans every folder of the accounts. The inbox
     * can be limited to one group or mark; mails put aside for later only show up under "snoozed".
     *
     * @param  list<int>  $accountIds
     * @return array{rows: Collection<int, array{message: MailMessage, count: int, unread: int}>, more: bool}
     */
    public static function list(array $accountIds, string $folder, string $search = '', ?int $limit = null, ?MailCategory $category = null, ?MailMark $mark = null): array
    {
        $search = trim(mb_strtolower($search));
        $query = MailMessage::query()->whereIn('mail_account_id', $accountIds);

        if ($search === '') {
            if ($folder === self::SNOOZED) {
                $query->where('snoozed_until', '>', now())->reorder('snoozed_until');
            } else {
                $query->where('folder', $folder)->when($folder === 'INBOX', fn (Builder $inbox) => $inbox->awake())
                    ->when($folder === 'INBOX', fn (Builder $inbox) => match (true) {
                        $mark !== null => $inbox->where('mark', $mark->value),
                        $category !== null => $inbox->inCategory($category),
                        default => $inbox->where(fn (Builder $all) => $all->whereNull('mark')->orWhere('mark', '!=', MailMark::Unimportant->value)),
                    })
                    ->orderByRaw('case when woken_at is null then 1 else 0 end');
            }
        }

        $messages = $query->select(self::COLUMNS)->with('task:id,done')->orderByDesc('date')->orderByDesc('uid')->limit(self::MAX)->get();

        if ($search !== '') {
            // Subject and sender are encrypted at rest, so filtering happens after decryption.
            $messages = $messages->filter(fn (MailMessage $message): bool => str_contains(mb_strtolower((string) $message->subject.' '.$message->from_address.' '.$message->from_name), $search));
        }

        // The same mail in two accounts stays two rows: each belongs to its own mailbox.
        $rows = $messages->toBase()
            ->groupBy(fn (MailMessage $message): string => $message->mail_account_id.':'.($message->thread_key ?: 'id:'.$message->id))
            ->map(fn (Collection $group): array => ['message' => $group->firstOrFail(), 'count' => $group->count(), 'unread' => $group->where('is_read', false)->count()])
            ->sortByDesc(fn (array $row): int => ($row['message']->woken_at ?? $row['message']->date)?->getTimestamp() ?? 0)
            ->values();

        return ['rows' => $limit !== null ? $rows->take($limit) : $rows, 'more' => $limit !== null && $rows->count() > $limit];
    }

    /**
     * The mails together with the others of their conversations in the same folder, as one row of the
     * list stands for all of them.
     *
     * @param  Collection<int, MailMessage>  $messages
     * @return Collection<int, MailMessage>
     */
    public static function conversations(Collection $messages): Collection
    {
        $threads = $messages->filter(fn (MailMessage $message): bool => filled($message->thread_key));

        if ($threads->isEmpty()) {
            return $messages;
        }

        $key = fn (MailMessage $message): string => $message->mail_account_id.':'.$message->folder.':'.$message->thread_key;
        $wanted = $threads->map($key)->flip();
        $others = MailMessage::query()->whereIn('mail_account_id', $threads->pluck('mail_account_id')->unique())->whereIn('thread_key', $threads->pluck('thread_key')->unique())
            ->whereKeyNot($messages->pluck('id'))->withoutBody()->limit(500)->get()->toBase()->filter(fn (MailMessage $message): bool => $wanted->has($key($message)));

        return $messages->concat($others)->values();
    }

    /**
     * How many conversations wait in each group of the inbox.
     *
     * @param  list<int>  $accountIds
     * @return array<string, array{total: int, unread: int}>
     */
    public static function groups(array $accountIds): array
    {
        $groups = array_fill_keys(array_map(fn (MailCategory $category): string => $category->value, MailCategory::cases()), ['total' => 0, 'unread' => 0]);

        MailMessage::query()->whereIn('mail_account_id', $accountIds)->where('folder', 'INBOX')->whereNull('mark')->awake()->toBase()
            ->selectRaw("coalesce(category, 'personal') as mail_group, count(*) as total, sum(case when is_read then 0 else 1 end) as unread")
            ->groupBy('mail_group')->get()
            ->each(function (object $row) use (&$groups): void {
                $groups[(string) $row->mail_group] = ['total' => (int) $row->total, 'unread' => (int) $row->unread];
            });

        return $groups;
    }

    /**
     * How many conversations wait under each mark.
     *
     * @param  list<int>  $accountIds
     * @return array<string, int>
     */
    public static function marks(array $accountIds): array
    {
        $counts = MailMessage::query()->whereIn('mail_account_id', $accountIds)->where('folder', 'INBOX')->whereNotNull('mark')->awake()->toBase()
            ->selectRaw('mark, mail_account_id, count(distinct coalesce(thread_key, id)) as total')->groupBy('mark', 'mail_account_id')->get()->groupBy('mark')->map->sum('total');

        return collect(MailMark::cases())->mapWithKeys(fn (MailMark $mark): array => [$mark->value => (int) ($counts[$mark->value] ?? 0)])->all();
    }

    /**
     * @param  list<int>  $accountIds
     */
    public static function snoozedCount(array $accountIds): int
    {
        return MailMessage::query()->whereIn('mail_account_id', $accountIds)->where('snoozed_until', '>', now())->count();
    }

    /**
     * Short text previews of the given mails, by mail id.
     *
     * @param  list<int>  $ids
     * @return array<int, string>
     */
    public static function previews(array $ids): array
    {
        return MailMessage::query()->whereKey($ids)->get(['id', 'body_text'])
            ->mapWithKeys(fn (MailMessage $message): array => [$message->id => $message->preview()])->all();
    }

    /**
     * The folders with synced mail per account (inbox, sent and archive first) and their unread mails.
     *
     * @param  list<int>  $accountIds
     * @return array<int, list<array{name: string, unread: int}>>
     */
    public static function folders(array $accountIds): array
    {
        $counts = MailMessage::query()->whereIn('mail_account_id', $accountIds)->toBase()
            ->selectRaw('mail_account_id, folder, sum(case when is_read then 0 else 1 end) as unread')
            ->groupBy('mail_account_id', 'folder')->get()->groupBy('mail_account_id');
        $folders = [];

        foreach ($accountIds as $id) {
            $list = ($counts[$id] ?? collect())->map(fn (object $row): array => ['name' => (string) $row->folder, 'unread' => (int) $row->unread])->values();

            if (! $list->contains('name', 'INBOX')) {
                $list->push(['name' => 'INBOX', 'unread' => 0]);
            }

            $folders[$id] = array_values($list->sortBy([
                fn (array $a, array $b): int => self::rank($a['name']) <=> self::rank($b['name']),
                fn (array $a, array $b): int => strnatcasecmp($a['name'], $b['name']),
            ])->all());
        }

        return $folders;
    }

    private static function rank(string $folder): int
    {
        $position = array_search($folder, MailSync::FOLDERS, true);

        return $position === false ? 99 : (int) $position;
    }
}
