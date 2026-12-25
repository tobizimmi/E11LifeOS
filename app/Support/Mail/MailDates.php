<?php

namespace App\Support\Mail;

use App\Enums\MailCategory;
use App\Models\Collection;
use App\Models\HouseholdMember;
use App\Models\Item;
use App\Models\MailMessage;
use App\Models\User;
use App\Support\Life\HouseholdAreas;
use App\Support\QuickCapture;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * Appointments and deadlines written in a mail ("Der Elternabend ist am 14.1. um 19 Uhr, Rückmeldung
 * bis 9.1."), found without AI, so no text leaves the server; what the
 * member asked the AI about ({@see MailAdvisor}) joins them. They are suggestions: only a tap puts
 * one into the calendar.
 *
 * @phpstan-type Found array{key: string, title: string, date: string, time: ?string, minutes: ?int, deadline: bool, taken: bool}
 */
class MailDates
{
    private const MOST = 5;

    private const MONTHS = ['januar' => 1, 'jan' => 1, 'februar' => 2, 'feb' => 2, 'märz' => 3, 'mär' => 3, 'april' => 4, 'apr' => 4, 'mai' => 5, 'juni' => 6, 'jun' => 6, 'juli' => 7, 'jul' => 7, 'august' => 8, 'aug' => 8, 'september' => 9, 'sept' => 9, 'sep' => 9, 'oktober' => 10, 'okt' => 10, 'november' => 11, 'nov' => 11, 'dezember' => 12, 'dez' => 12];

    /** Words that name an appointment better than the subject does; compounds count ("Schulsportfest"). */
    private const OCCASIONS = 'elternabend|elternsprechtag|sprechtag|sprechstunde|klassenfahrt|klassenfest|kennenlernnachmittag|ausflug|wandertag|sportfest|sommerfest|winterfest|schulfest|kitafest|weihnachtsfeier|martinsumzug|laternenumzug|laternenfest|einschulung|schließtag|studientag|projektwoche|projekttag|praktikum|konzert|aufführung|theater|probe|training|turnier|spiel|versammlung|besprechung|besichtigung|geburtstag|feier|hochzeit|untersuchung|impfung|kontrolle|termin';

    private const DEADLINE = '(?:bis|spätestens|frist|abgabe|rückmeldung|anmeldeschluss|fällig|zahlbar)';

    /**
     * What a mail that still needs a decision names, the earliest first. Newsletters are full of
     * dates that concern nobody and are left out.
     *
     * @return list<Found>
     */
    public static function in(MailMessage $message, int $householdId): array
    {
        if ($message->folder === 'Sent') {
            return [];
        }

        $sent = ($message->date ?? now())->copy()->startOfDay();
        $found = [];

        foreach ($message->category === MailCategory::Newsletter ? [] : self::sentences(self::words($message)) as $sentence) {
            foreach (self::datesIn($sentence, $sent) as $date) {
                $key = $date['date'].'|'.($date['time'] ?? '');
                $title = self::title($sentence, $date, (string) $message->subject);
                $row = ['key' => substr(sha1($key.$title), 0, 12), 'title' => $title, 'date' => $date['date'], 'time' => $date['time'], 'minutes' => $date['minutes'], 'deadline' => $date['deadline'], 'taken' => false];

                // "am Mittwoch, 14.1. … am 14.1. um 19 Uhr": the same day once, the version with a time wins.
                $same = collect($found)->search(fn (array $other): bool => $other['date'] === $row['date'] && ($other['time'] === $row['time'] || $other['time'] === null || $row['time'] === null));

                if ($same === false) {
                    $found[] = $row;
                } elseif ($found[$same]['time'] === null && $row['time'] !== null) {
                    $found[$same] = $row;
                }
            }
        }

        // What the member had the AI look up in this mail; the same day is not listed twice.
        foreach (MailAdvisor::known($message)['dates'] ?? [] as $date) {
            if (! collect($found)->contains(fn (array $other): bool => $other['date'] === $date['date'] && ($date['time'] === null || $other['time'] === null || $other['time'] === $date['time']))) {
                $found[] = ['key' => substr(sha1('ai|'.$date['date'].'|'.$date['time'].$date['title']), 0, 12), 'minutes' => null, 'taken' => false] + $date;
            }
        }

        usort($found, fn (array $a, array $b): int => [$a['date'], $a['time'] ?? ''] <=> [$b['date'], $b['time'] ?? '']);
        $found = array_slice($found, 0, self::MOST);

        return array_map(fn (array $row): array => ['taken' => self::taken($householdId, $message, $row)] + $row, $found);
    }

    /**
     * Puts a found date into the household's calendar, given to whoever looks after such things.
     *
     * @param  Found  $row
     */
    public static function take(User $user, int $householdId, MailMessage $message, array $row, bool $private = false): ?Item
    {
        $task = QuickCapture::task($user, $householdId, $row['title'], $row['date'], private: $private);

        if (! $task) {
            return null;
        }

        $collection = Collection::tasksFor($householdId)->load('properties');
        $task->setRelation('collection', $collection);

        if ($due = $collection->systemProperty('due')) {
            $task->setPropertyValue($due, $row['date']);
        }

        $assignee = $collection->systemProperty('assignee');
        $area = $private || ! $assignee || $task->propertyValue($assignee) ? null : HouseholdAreas::match($householdId, $row['title'].' '.$message->subject.' '.$message->fromLabel());

        if ($assignee && $area && HouseholdMember::where('household_id', $householdId)->where('user_id', $area->user_id)->exists()) {
            $task->setPropertyValue($assignee, $area->user_id);
        }

        $task->due_time = $row['time'];
        $task->estimate_minutes = $row['minutes'];
        $task->content = ['body' => $message->message_id ? '[📧 '.__('Open mail').']('.route('mail.index', ['ref' => $message->message_id]).')' : ''] + ($task->content ?? []);
        $task->save();

        return $task;
    }

    /**
     * Whether the date is in the calendar already (same day, same title).
     *
     * @param  Found  $row
     */
    private static function taken(int $householdId, MailMessage $message, array $row): bool
    {
        return Item::query()->forHousehold($householdId)->ofType(Item::TYPE_TODO)->where('title', $row['title'])->where('created_at', '>=', $message->date ?? now()->subYear())
            ->with('collection.properties')->limit(20)->get()->contains(fn (Item $item): bool => $item->dueDate() === $row['date']);
    }

    /**
     * The mail's own words: no quoted earlier mails and no signature.
     */
    public static function words(MailMessage $message): string
    {
        $text = trim((string) $message->body_text);

        if ($text === '') {
            $text = html_entity_decode(strip_tags((string) preg_replace(['#<(style|script|head)\b.*?</\1>#is', '#<(br|/p|/div|/li|/tr|/h\d)\b[^>]*>#i'], ['', "\n"], (string) $message->body_html)), ENT_QUOTES | ENT_HTML5);
        }

        $text = (string) preg_split('/^(?:-- ?$|_{5,}|-{3,}\s*(?:Urspr|Original|Weitergeleitet)|(?:Am|On) .{5,120}(?:schrieb|wrote).*$)/mu', mb_substr($text, 0, 20000), 2)[0];

        return $message->subject."\n".preg_replace('/^>.*$/m', '', $text);
    }

    /**
     * @return list<string>
     */
    private static function sentences(string $text): array
    {
        // A full stop ends a sentence only before a capital letter: "am 14. Januar", "z. B. um" go on.
        $parts = preg_split('/\R\s*\R|\R(?=\s*[-•*–])|(?<=[!?])\s+|(?<=\pL{3}\.|\))\s+(?=\p{Lu})/u', $text) ?: [];

        return array_values(array_filter(array_map(fn (string $part): string => trim((string) preg_replace('/\s+/u', ' ', $part)), $parts), fn (string $part): bool => $part !== ''));
    }

    /**
     * @return list<array{date: string, time: ?string, minutes: ?int, deadline: bool, until: ?string}>
     */
    private static function datesIn(string $sentence, Carbon $sent): array
    {
        $months = implode('|', array_keys(self::MONTHS));
        $pattern = '/(?<![\d.,:\/-])(?:(?<y>20\d\d)-(?<m>\d\d)-(?<d>\d\d)|(?<day>\d{1,2})\.(?:\s?(?:-|–|bis)\s?\d{1,2}\.)?\s?(?:(?<month>\d{1,2})\.(?!\d(?!\d)|\d{3}(?!\d))\s?(?<year>20\d\d|\d\d(?!\s?(?:Uhr|:|\d)))?|(?<name>'.$months.')\b\.?\s?(?<year2>20\d\d)?))/iu';

        if (! preg_match_all($pattern, $sentence, $matches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE | PREG_UNMATCHED_AS_NULL)) {
            return [];
        }

        $found = [];

        foreach ($matches as $index => $match) {
            $value = fn (string $group): ?string => $match[$group][0] ?? null;
            $year = $value('y') ?? $value('year') ?? $value('year2');
            $year = $year === null ? null : (int) (strlen($year) === 2 ? '20'.$year : $year);
            $date = self::date($year, (int) ($value('m') ?? $value('month') ?? self::MONTHS[mb_strtolower((string) $value('name'))] ?? 0), (int) ($value('d') ?? $value('day')), $sent);

            if (! $date || $date->lt(today()) || $date->gt(today()->addMonths(18))) {
                continue;
            }

            $end = $match[0][1] + strlen((string) $match[0][0]);
            $next = $matches[$index + 1][0][1] ?? strlen($sentence);
            $before = substr($sentence, $index > 0 ? $matches[$index - 1][0][1] + strlen((string) $matches[$index - 1][0][0]) : 0, $match[0][1] - ($index > 0 ? $matches[$index - 1][0][1] + strlen((string) $matches[$index - 1][0][0]) : 0));

            // "vom 12.5. bis 14.5.": the second date is the end of the first, not a deadline.
            if ($found !== [] && $index > 0 && preg_match('/^\s*(?:bis(?:\s+(?:zum|\pL+,))?|-|–)\s*$/iu', mb_scrub($before))) {
                $found[array_key_last($found)]['until'] = $date->format('j.n.');

                continue;
            }

            [$time, $minutes] = self::time(mb_strcut($sentence, $end, min(70, $next - $end)));
            $found[] = [
                'date' => $date->toDateString(), 'time' => $time, 'minutes' => $minutes, 'until' => null,
                'deadline' => (bool) preg_match('/(?<!\pL)'.self::DEADLINE.'\b[^.!?]{0,30}$/iu', mb_scrub($before)),
            ];
        }

        return $found;
    }

    private static function date(?int $year, int $month, int $day, Carbon $sent): ?Carbon
    {
        $guess = $year ?? $sent->year;

        if (! checkdate(max(0, $month), $day, $guess)) {
            return null;
        }

        $date = Carbon::create($guess, $month, $day)?->startOfDay();

        // Without a year the next such day after the mail is meant.
        return $year === null && $date?->lt($sent) ? (checkdate($month, $day, $guess + 1) ? Carbon::create($guess + 1, $month, $day)?->startOfDay() : null) : $date;
    }

    /**
     * Time and duration right after a date: "um 19 Uhr", "19:30", "von 9 bis 11.30 Uhr".
     *
     * @return array{0: ?string, 1: ?int}
     */
    private static function time(string $after): array
    {
        $clock = '([01]?\d|2[0-3])(?:[:.]([0-5]\d))?';
        $after = mb_scrub($after);

        if (preg_match('/(?<!\d)'.$clock.'\s?(?:Uhr\s?)?(?:-|–|bis)\s?'.$clock.'\s?(?:Uhr|h\b)/iu', $after, $match)) {
            [$from, $until] = [(int) $match[1] * 60 + (int) ($match[2] ?: 0), (int) $match[3] * 60 + (int) ($match[4] ?? 0)];

            return [sprintf('%02d:%02d', intdiv($from, 60), $from % 60), $until > $from ? $until - $from : null];
        }

        if (preg_match('/(?<!\d)'.$clock.'\s?(?:Uhr|h\b)/iu', $after, $match) || preg_match('/(?<![\d.])([01]?\d|2[0-3]):([0-5]\d)(?!\d)/', $after, $match)) {
            return [sprintf('%02d:%02d', $match[1], $match[2] ?? 0), null];
        }

        return [null, null];
    }

    /**
     * The occasion if the sentence names one, for a deadline what is asked for, otherwise the subject.
     *
     * @param  array{deadline: bool, until: ?string}  $date
     */
    private static function title(string $sentence, array $date, string $subject): string
    {
        $subject = trim((string) preg_replace('/^(?:\s*(?:re|aw|fwd?|wg)\s*:\s*)+/iu', '', $subject)) ?: __('Mail without subject');
        $occasion = preg_match('/(?<!\pL)(\pL*(?:'.self::OCCASIONS.')(?:s|en|e)?)(?!\pL)/iu', $sentence, $match) ? $match[1] : null;

        if ($date['deadline']) {
            return Str::limit(__('Deadline: :subject', ['subject' => $occasion !== null && mb_strtolower($occasion) !== 'termin' && ! str_contains(mb_strtolower($subject), mb_strtolower($occasion)) ? $occasion.' ('.$subject.')' : $subject]), 120);
        }

        return Str::limit($occasion !== null && mb_strtolower($occasion) !== 'termin' ? Str::ucfirst($occasion) : $subject, 120).($date['until'] !== null ? ' ('.__('until :date', ['date' => $date['until']]).')' : '');
    }
}
