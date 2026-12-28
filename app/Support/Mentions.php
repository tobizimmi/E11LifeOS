<?php

namespace App\Support;

use App\Models\Household;
use App\Models\MailMessage;
use App\Models\User;
use App\Support\Modules\ModuleAccess;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * @-mentions of household members in wiki pages. A mention is stored as "@[id:Name]" in the
 * page Markdown and rendered as a chip by NoteMarkdown::mentions(); the id keeps it stable.
 */
class Mentions
{
    /**
     * Members of the household whose name matches the query, for the editor's "@" autocomplete.
     *
     * @return array<int, array{id: int, name: string}>
     */
    public static function search(string $query, int $householdId, int $limit = 6): array
    {
        $household = Household::find($householdId);

        if ($household === null) {
            return [];
        }

        return $household->users()
            ->when($query !== '', fn ($builder) => $builder->where('name', 'like', '%'.$query.'%'))
            ->orderBy('name')
            ->limit($limit)
            ->get(['users.id', 'users.name'])
            ->map(fn (Model $user): array => ['id' => (int) $user->getKey(), 'name' => (string) $user->getAttribute('name')])
            ->all();
    }

    /**
     * What "@" finds: a day to be reminded on, members, everything that can be linked, and own mails.
     *
     * @return list<array<string, mixed>>
     */
    public static function everything(string $query, User $viewer, int $householdId, bool $canRemind): array
    {
        $found = array_map(fn (array $member): array => ['member' => true] + $member, self::search($query, $householdId, 4));

        if ($query === '') {
            return $found;
        }

        $day = $canRemind ? TaskInput::parse($query) : null;

        if ($day !== null && $day['due'] !== null && $day['title'] === '') {
            $found = [['remind' => $day['due'], 'title' => __('Remind me: :date', ['date' => Carbon::parse($day['due'])->translatedFormat('l, j. F Y')]), 'icon' => '⏰'], ...$found];
        }

        foreach (Links::search($query, $viewer, $householdId, limit: 8) as $node) {
            $found[] = ['title' => $node['title'], 'icon' => $node['icon'], 'kind' => $node['kind'], 'url' => $node['url'], 'page' => $node['page']];
        }

        return [...$found, ...self::mails($query, $viewer, $householdId)];
    }

    /**
     * Subjects are stored encrypted, so the newest mails are compared after reading. The link names the
     * mail itself and therefore works after it was moved; nobody else can open it.
     *
     * @return list<array{title: string, icon: string, kind: string, url: string, page: bool}>
     */
    private static function mails(string $query, User $viewer, int $householdId): array
    {
        if (mb_strlen($query) < 3 || ! ModuleAccess::allowsUrl($viewer, route('mail.index'))) {
            return [];
        }

        return array_values(MailMessage::query()->forUser($viewer, $householdId)->whereNotNull('message_id')->latest('date')->limit(200)->get(['id', 'mail_account_id', 'message_id', 'subject', 'from_name', 'date'])
            ->filter(fn (MailMessage $mail): bool => mb_stripos($mail->subject.' '.$mail->from_name, $query) !== false)->unique('message_id')->take(3)
            ->map(fn (MailMessage $mail): array => ['title' => Str::limit((string) $mail->subject, 60) ?: __('(no subject)'), 'icon' => '✉️', 'kind' => __('Mail'), 'url' => route('mail.index', ['ref' => $mail->message_id]), 'page' => false])->all());
    }

    /**
     * Ids of members mentioned in a page body (@[id:Name]).
     *
     * @return array<int, int>
     */
    public static function idsInText(string $text): array
    {
        if (preg_match_all('/@\[(\d+):[^\]]+\]/', $text, $matches) === false) {
            return [];
        }

        return array_values(array_unique(array_map('intval', $matches[1])));
    }
}
