<?php

namespace App\Support\People;

use App\Models\Contact;
use App\Models\ContactNote;
use App\Models\Item;
use App\Models\MailMessage;
use App\Models\User;
use App\Support\Links;
use App\Support\Mail\MailSorter;
use App\Support\Modules\ModuleAccess;
use Illuminate\Support\Carbon;

/**
 * Everything to know about a person at a glance: what not to forget, what was last, what comes next.
 * Mails only from the member's own mailboxes, notes only the own ones and those that were shared.
 *
 * @phpstan-type Entry array{key: string, kind: string, icon: string, label: string, title: string, text: ?string, at: string, note_id: ?int, mail_id: ?int, url: ?string, direction: ?string, mine: bool, shared: bool, confidential: bool, pinned: bool, on_call: bool, done: bool, remind_on: ?string, by: ?string}
 */
class PersonOverview
{
    private const NOTES = 200;

    private const MAILS = 30;

    /** Sent mails keep their recipients encrypted, so only the latest are looked through. */
    private const SENT_LOOKED_AT = 400;

    public function __construct(private Contact $person, private User $user, private int $householdId, private bool $confidentialOpen) {}

    /**
     * @return array{remember: list<Entry>, timeline: list<Entry>, upcoming: list<array{date: string, icon: string, title: string, url: ?string, type: string, id: ?int}>}
     */
    public function all(): array
    {
        $notes = ContactNote::query()->visibleTo($this->user, $this->householdId)->where('contact_id', $this->person->id)->with('creator')
            ->orderByDesc('happened_at')->orderByDesc('id')->limit(self::NOTES)->get();
        $timeline = [...$notes->reject(fn (ContactNote $note): bool => $note->pinned && $note->done_at === null)->map($this->note(...))->all(), ...$this->mails()];
        usort($timeline, fn (array $a, array $b): int => [$b['at'], $b['key']] <=> [$a['at'], $a['key']]);

        return [
            'remember' => array_values($notes->filter(fn (ContactNote $note): bool => $note->pinned && $note->done_at === null)->map($this->note(...))->all()),
            'timeline' => $timeline,
            'upcoming' => $this->upcoming(),
        ];
    }

    /**
     * @return Entry
     */
    public function note(ContactNote $note): array
    {
        $kind = ContactNote::kinds()[$note->kind] ?? ContactNote::kinds()[ContactNote::NOTE];
        $closed = $note->confidential && ! $this->confidentialOpen;

        return [
            'key' => 'note-'.$note->id, 'kind' => $note->kind, 'icon' => $kind['icon'], 'label' => $kind['label'], 'title' => $closed ? __('Confidential note') : (string) $note->body, 'text' => null,
            'at' => $note->happened_at->toIso8601String(), 'note_id' => $note->id, 'mail_id' => null, 'url' => null, 'direction' => $note->direction,
            'mine' => $note->created_by === $this->user->id, 'shared' => $note->visibility === Item::VISIBILITY_SHARED, 'confidential' => $note->confidential,
            'pinned' => $note->pinned, 'on_call' => $note->on_call, 'done' => $note->done_at !== null, 'remind_on' => $note->remind_on?->toDateString(),
            'by' => $note->created_by === $this->user->id ? null : $note->creator?->name,
        ];
    }

    /**
     * Subject and date of the latest mails from and to the person.
     *
     * @return list<Entry>
     */
    private function mails(): array
    {
        $addresses = array_map(fn (array $email): string => mb_strtolower(trim($email['value'])), $this->person->emails());

        if ($addresses === [] || ! ModuleAccess::allowsUrl($this->user, route('mail.index'))) {
            return [];
        }

        $received = MailMessage::query()->forUser($this->user, $this->householdId)->withoutBody()->where('folder', '!=', 'Sent')
            ->whereIn('sender_hash', array_map(MailSorter::senderHash(...), $addresses))->latest('date')->limit(self::MAILS)->get();
        $sent = MailMessage::query()->forUser($this->user, $this->householdId)->withoutBody()->where('folder', 'Sent')->latest('date')->limit(self::SENT_LOOKED_AT)->get()
            ->filter(function (MailMessage $mail) use ($addresses): bool {
                $to = mb_strtolower((string) $mail->to_addresses);

                // The whole address: "eva@web.de" is not "maeva@web.de".
                return array_filter($addresses, fn (string $address): bool => preg_match('/(?<![\w.+-])'.preg_quote($address, '/').'(?![\w.-])/', $to) === 1) !== [];
            })->take(self::MAILS);

        return array_values($received->toBase()->merge($sent)->filter(fn (MailMessage $mail): bool => $mail->date !== null)->map(fn (MailMessage $mail): array => [
            'key' => 'mail-'.$mail->id, 'kind' => 'mail', 'icon' => $mail->folder === 'Sent' ? '📤' : '✉️', 'label' => $mail->folder === 'Sent' ? __('Mail sent') : __('Mail received'),
            'title' => $mail->subject ?: __('Mail without subject'), 'text' => null, 'at' => $mail->date->toIso8601String(), 'note_id' => null, 'mail_id' => $mail->id,
            'url' => $mail->message_id ? '/mail?ref='.rawurlencode($mail->message_id) : null, 'direction' => $mail->folder === 'Sent' ? 'out' : 'in',
            'mine' => true, 'shared' => false, 'confidential' => false, 'pinned' => false, 'on_call' => false, 'done' => false, 'remind_on' => null, 'by' => null,
        ])->all());
    }

    /**
     * Birthday, anniversary and linked tasks and entries that are still ahead or open.
     *
     * @return list<array{date: string, icon: string, title: string, url: ?string, type: string, id: ?int}>
     */
    private function upcoming(): array
    {
        $rows = [];

        foreach (['birthday' => ['🎂', __('Birthday')], 'anniversary' => ['💍', $this->person->anniversary_label ?: __('Anniversary')]] as $field => [$icon, $title]) {
            if ($this->person->{$field} instanceof Carbon) {
                $rows[] = ['date' => Contact::nextOccurrence($this->person->{$field})->toDateString(), 'icon' => $icon, 'title' => $title, 'url' => null, 'type' => $field, 'id' => null];
            }
        }

        if ($due = $this->person->touchDueOn()) {
            $rows[] = ['date' => $due->toDateString(), 'icon' => '👋', 'title' => __('Get in touch again'), 'url' => null, 'type' => 'touch', 'id' => null];
        }

        $overview = Links::overview('contact', $this->person->id, $this->user, $this->householdId);
        $nodes = collect([...$overview['linked'], ...$overview['linkedFrom']])->where('type', Links::ITEM)->keyBy('id');

        foreach (Item::query()->whereIn('id', $nodes->keys())->where('done', false)->with('collection.properties')->get() as $item) {
            $date = $item->dueDate();

            if ($date !== null && ($item->type === Item::TYPE_TODO || $date >= today()->toDateString())) {
                $node = $nodes[$item->id];
                $rows[] = ['date' => substr($date, 0, 10), 'icon' => $node['icon'], 'title' => $node['title'], 'url' => $node['url'], 'type' => Links::ITEM, 'id' => $item->id];
            }
        }

        usort($rows, fn (array $a, array $b): int => [$a['date'], $a['title']] <=> [$b['date'], $b['title']]);

        return $rows;
    }
}
