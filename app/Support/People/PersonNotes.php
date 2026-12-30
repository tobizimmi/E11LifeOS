<?php

namespace App\Support\People;

use App\Models\Contact;
use App\Models\ContactNote;
use App\Models\GiftIdea;
use App\Models\Item;
use App\Models\User;
use App\Support\Links;
use App\Support\QuickCapture;
use App\Support\Security\Vault;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;

/**
 * Writing notes about a person, the same for browser and app.
 */
class PersonNotes
{
    /**
     * @return array<string, list<mixed>>
     */
    public static function rules(bool $new = true): array
    {
        return [
            'kind' => [$new ? 'required' : 'sometimes', Rule::in(ContactNote::KINDS)],
            'direction' => ['sometimes', 'nullable', Rule::in(['in', 'out', 'missed'])],
            'body' => ['sometimes', 'nullable', 'string', 'max:10000'],
            'happened_at' => ['sometimes', 'nullable', 'date', 'before_or_equal:'.now()->addDay()->toDateTimeString()],
            'pinned' => ['sometimes', 'boolean'],
            'confidential' => ['sometimes', 'boolean'],
            'shared' => ['sometimes', 'boolean'],
            'remind_on' => ['sometimes', 'nullable', 'date'],
            'done' => ['sometimes', 'boolean'],
        ];
    }

    /**
     * @param  array<string, mixed>  $data  checked with {@see rules()}
     */
    public static function save(Contact $person, User $user, array $data, ?ContactNote $note = null): ContactNote
    {
        if ($note?->confidential) {
            Vault::demand($user);
        }

        $attributes = array_intersect_key($data, array_flip(['kind', 'direction', 'pinned', 'confidential', 'remind_on']));

        if (array_key_exists('body', $data)) {
            $attributes['body'] = trim((string) $data['body']) ?: null;
        }

        if (filled($data['happened_at'] ?? null)) {
            $attributes['happened_at'] = Carbon::parse($data['happened_at'])->setTimezone(config('app.timezone'));
        }

        if (array_key_exists('shared', $data)) {
            $attributes['visibility'] = $data['shared'] ? Item::VISIBILITY_SHARED : Item::VISIBILITY_PRIVATE;
        }

        if (array_key_exists('done', $data)) {
            $attributes['done_at'] = $data['done'] ? ($note->done_at ?? now()) : null;
        } elseif ($note?->done_at && ($data['pinned'] ?? false) && ! $note->pinned) {
            // Whoever puts it under "do not forget" again means that it is not done.
            $attributes['done_at'] = null;
        }

        $note ??= new ContactNote(['household_id' => $person->household_id, 'contact_id' => $person->id, 'created_by' => $user->id, 'visibility' => Item::VISIBILITY_PRIVATE, 'happened_at' => now()]);
        $note->fill($attributes);

        if ($note->confidential) {
            $note->visibility = Item::VISIBILITY_PRIVATE;
        }

        abort_if($note->body === null && $note->kind === ContactNote::NOTE, 422, __('Please write something.'));
        $note->save();

        if (in_array($note->kind, ContactNote::CONTACT_KINDS, true) && $note->direction !== 'missed' && ($person->last_contact_on === null || $note->happened_at->gt($person->last_contact_on->copy()->endOfDay()))) {
            $person->update(['last_contact_on' => $note->happened_at->toDateString()]);
        }

        return $note;
    }

    /**
     * How many points under "do not forget" the member still has open, by person.
     *
     * @return array<int, int>
     */
    public static function openPoints(User $user, int $householdId): array
    {
        return ContactNote::query()->visibleTo($user, $householdId)->where('pinned', true)->whereNull('done_at')->toBase()
            ->selectRaw('contact_id, count(*) as points')->groupBy('contact_id')->pluck('points', 'contact_id')->map(fn (mixed $points): int => (int) $points)->all();
    }

    /**
     * Only whoever wrote a note changes or deletes it.
     */
    public static function own(User $user, int $householdId, int $id): ContactNote
    {
        $note = ContactNote::query()->visibleTo($user, $householdId)->with('contact')->findOrFail($id);
        abort_unless($note->created_by === $user->id, 403);

        return $note;
    }

    public static function open(User $user): bool
    {
        return Vault::allows($user, ContactNote::AREA);
    }

    /**
     * A private task from the note, linked to the person.
     */
    public static function toTask(ContactNote $note, User $user, string $title, ?string $due): Item
    {
        $task = QuickCapture::task($user, $note->household_id, $title, $due, private: true) ?? abort(422, __('Please write something.'));
        Links::addManual('contact', $note->contact_id, Links::ITEM, $task->id, $note->household_id, $user->id);

        return $task;
    }

    public static function toGift(ContactNote $note, User $user, string $title): GiftIdea
    {
        return $note->contact->giftIdeas()->create(['title' => mb_substr(trim($title), 0, 255), 'created_by' => $user->id, 'status' => 'idea']);
    }
}
